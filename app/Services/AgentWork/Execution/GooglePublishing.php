<?php

namespace App\Services\AgentWork\Execution;

use App\Services\AgentWork\GoogleReportingAccess;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Owner consent and destination discovery for one business profile. No publishing during enrolment. */
class GooglePublishing
{
    private const CHANNEL = 'google_business_profile';

    private const SCOPE = 'https://www.googleapis.com/auth/business.manage';

    private const ACCOUNTS = 'https://mybusinessaccountmanagement.googleapis.com/v1/accounts';

    private const LOCATIONS = 'https://mybusinessbusinessinformation.googleapis.com/v1/';

    public function ready(): bool
    {
        try {
            $this->client();

            return true;
        } catch (ExecutionBlocked) {
            return false;
        }
    }

    private function client(): array
    {
        $id = config('services.agent_google_business.client_id');
        $secret = config('services.agent_google_business.client_secret');
        foreach ([$id, $secret] as $value) {
            if (! is_string($value) || ! preg_match('/^[!-~]+$/D', $value)) {
                throw new ExecutionBlocked('Configure a dedicated Google Business Profile publishing client.');
            }
        }
        foreach (['agent_google_login', 'agent_google', 'agent_ads.google_ads', 'google', 'youtube'] as $other) {
            $otherId = (string) config("services.{$other}.client_id");
            if ($id === $otherId || $secret === config("services.{$other}.client_secret")) {
                throw new ExecutionBlocked('Use a separate Google client for Business Profile publishing.');
            }
        }

        return ['client_id' => $id, 'client_secret' => $secret];
    }

    public function authorizeUrl(string $redirect, string $state, array $channels, #[\SensitiveParameter] string $verifier): string
    {
        $this->checkRequest($channels, $verifier);
        if (blank($state)) {
            throw new ExecutionBlocked('Restart the Google Business Profile connection.');
        }

        return GoogleReportingAccess::url($this->client()['client_id'], $redirect, [self::SCOPE], $state, $verifier);
    }

    private function checkRequest(array $channels, #[\SensitiveParameter] string $verifier): void
    {
        if ($channels !== [self::CHANNEL] || ! preg_match('/^[a-zA-Z0-9._~-]{43,128}$/D', $verifier)) {
            throw new ExecutionBlocked('Restart the Google Business Profile connection.');
        }
    }

    /** The binding must stay server-side. Only the label and channel are safe for the picker. */
    public function choices(string $redirect, #[\SensitiveParameter] string $code, array $channels, #[\SensitiveParameter] string $verifier): array
    {
        $this->checkRequest($channels, $verifier);
        if (blank($code)) {
            throw new ExecutionBlocked('Google did not authorise Business Profile publishing.');
        }
        [$api, $refresh] = $this->exchange([
            'grant_type' => 'authorization_code', 'redirect_uri' => $redirect,
            'code' => $code, 'code_verifier' => $verifier,
        ]);
        $choices = [];
        $deadline = microtime(true) + 15;
        $accounts = $this->pages($api, self::ACCOUNTS, 'accounts', [
            'pageSize' => 20, 'fields' => 'accounts(name,accountName,role),nextPageToken',
        ], $deadline);
        foreach ($accounts as $account) {
            if (! self::canManage($account) || ! is_string($account['name'] ?? null)
                || ! preg_match('~^accounts/([1-9][0-9]{0,24})$~D', $account['name'], $owner)) {
                continue;
            }
            $locations = $this->pages($api, self::LOCATIONS.$account['name'].'/locations', 'locations', [
                'pageSize' => 100, 'readMask' => 'name,title,openInfo,metadata',
            ], $deadline);
            foreach ($locations as $profile) {
                if (! self::eligible($profile) || ! is_string($profile['name'] ?? null)
                    || ! preg_match('~^locations/([1-9][0-9]{0,24})$~D', $profile['name'], $location)) {
                    continue;
                }
                $choices[$owner[1].'/'.$location[1]] = [
                    'channel' => self::CHANNEL,
                    'label' => $this->label($profile['title']).' #'.$location[1].' · '.$this->label($account['accountName'] ?? 'Account').' #'.$owner[1],
                    'binding' => ['account_id' => $owner[1], 'location_id' => $location[1], 'refresh_token' => $refresh],
                ];
            }
        }
        if (! $choices) {
            throw new ExecutionBlocked('No open, verified locations found. Sign in with a Google Business Profile owner or manager account.');
        }

        return array_values($choices);
    }

    private function label(mixed $text): string
    {
        $value = is_string($text) ? preg_replace('/[\p{C}\p{Z}<>]+/u', ' ', $text) : '';

        return mb_substr(trim((string) $value), 0, 65);
    }

    public static function canManage(array $account): bool
    {
        return in_array($account['role'] ?? null, ['PRIMARY_OWNER', 'OWNER', 'MANAGER'], true);
    }

    public static function eligible(array $profile): bool
    {
        return is_string($profile['title'] ?? null) && trim($profile['title']) !== ''
            && ($profile['metadata']['hasVoiceOfMerchant'] ?? null) === true && empty($profile['metadata']['duplicateLocation'])
            && ($profile['openInfo']['status'] ?? null) === 'OPEN';
    }

    /** Only follow opaque tokens at the original Google endpoint, within the callback time budget. */
    private function pages(#[\SensitiveParameter] PendingRequest $api, string $url, string $key, array $query, float $deadline): \Generator
    {
        $seen = [];
        do {
            if (microtime(true) > $deadline || count($seen) >= 10) {
                throw new ExecutionBlocked('There are too many Google profiles to load at once. Contact SiteToSpend to connect a specific location.');
            }
            try {
                $response = $api->get($url, $query);
                $data = $response->json();
            } catch (Throwable) {
                throw new ExecutionBlocked('Google Business Profile could not be reached. Please try again.');
            }
            $rows = $data[$key] ?? [];
            $next = $data['nextPageToken'] ?? '';
            if (! $response->ok() || ! is_array($data) || isset($data['error']) || ! is_array($rows) || ! array_is_list($rows)
                || ! is_string($next) || strlen($next) > 4096 || isset($seen[$next])) {
                throw new ExecutionBlocked('Could not load Google Business Profiles. Check account permissions and Business Profile API access.');
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }
            $seen[$next] = true;
            $query['pageToken'] = $next;
        } while ($next !== '');
    }

    public function refresh(#[\SensitiveParameter] array $binding): PendingRequest
    {
        return $this->exchange(['refresh_token' => $binding['refresh_token'] ?? null, 'grant_type' => 'refresh_token'])[0];
    }

    /** @return array{PendingRequest, string} */
    private function exchange(#[\SensitiveParameter] array $parameters): array
    {
        $client = $this->client();
        $refreshing = $parameters['grant_type'] === 'refresh_token';
        if ($refreshing && ! $this->validToken($parameters['refresh_token'])) {
            throw new ExecutionBlocked('Reconnect Google Business Profile for scheduled publishing.');
        }
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post('https://oauth2.googleapis.com/token', $client + $parameters);
            $token = $response->json();
        } catch (Throwable) {
            throw new ExecutionBlocked('Google could not confirm publishing access. Try again later.');
        }
        $access = $token['access_token'] ?? null;
        $refresh = $refreshing ? $parameters['refresh_token'] : ($token['refresh_token'] ?? null);
        if (! $response->ok() || isset($token['error']) || ($token['token_type'] ?? null) !== 'Bearer'
            || ($token['scope'] ?? null) !== self::SCOPE || ! $this->validToken($access) || ! $this->validToken($refresh)) {
            throw new ExecutionBlocked('Reconnect Google with just the Business Profile management permission and ongoing access.');
        }

        return [Http::withToken($access)->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5), $refresh];
    }

    private function validToken(#[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && preg_match('/^[!-~]{1,4096}$/D', $token) === 1;
    }
}
