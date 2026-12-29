<?php

namespace App\Services\AgentWork;

use App\Models\AgentToolGrant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/** Clarity allows ten exports per project per day, including token checks. */
final class ClarityExport
{
    private const FRESH_SECONDS = 6 * 3600;

    private const HISTORY_SECONDS = 24 * 3600;

    public const DEFERRED = 'Import deferred · Microsoft Clarity export limit';

    /** Submitted credentials always require a live check. Prime the first reports before dispatch. */
    public function validate(#[\SensitiveParameter] string $token, int $business, int $owner, bool $expanded): void
    {
        $this->snapshot($token, $business, $owner, $expanded, validate: true);
    }

    /** ToolReport verifies the current owner, assignment and grant before every read. */
    public function read(AgentToolGrant $grant): array
    {
        $credentials = $grant->credentials;
        $expanded = ($credentials['insights'] ?? false) === true;
        $data = $this->snapshot($credentials['token'], $grant->customer_id, $grant->user_id, $expanded);
        if (isset($data['retry_at'])) {
            return $data;
        }

        // A standard grant can use only the session count, even after a downgrade.
        $report = $expanded ? $data['report'] : [
            'metrics' => [['label' => 'Clarity sessions (72h)', 'value' => (string) $data['sessions']]],
            'findings' => [],
        ];
        $report['collected_at'] = $data['collected_at'];

        return $report;
    }

    private function snapshot(#[\SensitiveParameter] string $token, int $business, int $owner, bool $expanded, bool $validate = false): array
    {
        // Recipient edits replace grant IDs. Bind the data to the same business, owner and
        // credential across those edits. Neither the token nor provider rows enter Redis.
        $key = 'agent-clarity:v2:'.hash_hmac('sha256', "$business:$owner:$token", config('app.key'));
        try {
            return Cache::lock($key.':reading', 15)->block(10, fn () => $this->resolve($key, $token, $expanded, $validate));
        } catch (LockTimeoutException) {
            throw new WorkUnavailable('clarity', 'Another agent is reading Clarity. Try again in a few minutes.');
        }
    }

    /** Check both the snapshot and the cooldown under the same lock across queue workers. */
    private function resolve(string $key, #[\SensitiveParameter] string $token, bool $expanded, bool $validate): array
    {
        if (! $validate && is_string($cached = Cache::get($key))) {
            $data = Crypt::decrypt($cached);
            if (! $expanded || isset($data['report'])) {
                Log::info('Clarity export reused');

                return $data;
            }
        }
        if ($retry = Cache::get($key.':retry')) {
            Log::info('Clarity export cooldown reused');

            return $this->limited($key, $retry, $validate);
        }

        $now = CarbonImmutable::now('UTC');
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(4)->timeout(8)
                ->get('https://www.clarity.ms/export-data/api/v1/project-live-insights', ['numOfDays' => 3]);
        } catch (ConnectionException) {
            throw new WorkUnavailable('clarity', 'Clarity did not respond. Retry later.');
        }
        if ($response->status() === 429) {
            $delay = self::retryDelay($response->header('Retry-After'));
            $retry = CarbonImmutable::now('UTC')->addSeconds($delay)->toIso8601ZuluString();
            Cache::put($key.':retry', $retry, $delay);
            Log::info('Clarity export rate limited', ['retry_at' => $retry]);

            return $this->limited($key, $retry, $validate);
        }
        if (! $response->ok() || ! is_array($response->json())) {
            if (in_array($response->status(), [401, 403], true)) {
                Cache::forget($key);
                Cache::forget($key.':history');
            }
            throw new WorkUnavailable('clarity', 'No Clarity traffic summary was available. Check the project token and export quota.');
        }

        $dashboard = new ClarityDashboard($response->json());
        $data = ['collected_at' => $now->toIso8601ZuluString(), 'sessions' => $dashboard->sessions];
        Cache::put($key.':history', Crypt::encrypt($data), $now->addSeconds(self::HISTORY_SECONDS));
        if ($expanded) {
            $data['report'] = $dashboard->report();
        }
        Cache::put($key, Crypt::encrypt($data), $now->addSeconds(self::FRESH_SECONDS));
        Log::info('Clarity export collected');

        return $data;
    }

    private function limited(string $key, string $retry, bool $validate): array
    {
        if ($validate) {
            throw new WorkUnavailable('clarity', "Clarity reached its export limit. Try connecting again after {$retry}.");
        }

        // Never feed historical values into current friction, creative or outcome calculations.
        $history = '';
        if (is_string($cached = Cache::get($key.':history'))) {
            $data = Crypt::decrypt($cached);
            $history = " The previous 72-hour summary collected at {$data['collected_at']} recorded {$data['sessions']} sessions. This count is historical.";
        }

        return ['retry_at' => $retry, 'metrics' => [], 'findings' => [[
            'title' => self::DEFERRED, 'severity' => 'warning',
            'detail' => 'Clarity reached its export limit. No current Clarity measurements are available.'.$history,
            'recommendation' => "The next run after {$retry} can check Clarity again. No reconnection is needed.",
        ]]];
    }

    private static function retryDelay(string $header): int
    {
        $header = trim($header);
        if (ctype_digit($header)) {
            return max(60, min(604800, (int) $header));
        }
        $date = \DateTimeImmutable::createFromFormat(DATE_RFC7231, $header);
        $seconds = $date ? $date->getTimestamp() - now()->timestamp : 0;

        return $seconds > 0 ? max(60, min(604800, $seconds)) : self::FRESH_SECONDS;
    }
}
