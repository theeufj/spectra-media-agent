<?php

namespace App\Services\AgentWork;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class ToolInsights
{
    public function clarity(#[\SensitiveParameter] string $token): int
    {
        // Validation always checks the supplied token, including a reconnect.
        return $this->dashboard($token)->sessions;
    }

    /** Only the aggregate projection is shared between runs for the same grant.
     * Callers check active assignment access first. Reconnecting creates a new grant ID.
     */
    public function clarityReport(#[\SensitiveParameter] string $token, ?int $grantId = null): array
    {
        if ($grantId === null) {
            return $this->dashboard($token)->report();
        }

        // Clarity allows ten exports per project per day. Several agents can
        // start together after the owner grants access or requests a refresh.
        $key = 'agent-clarity:72h:'.$grantId;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            return Cache::lock($key.':reading', 15)->block(10, fn () => Cache::remember(
                $key, 1800, fn () => $this->dashboard($token)->report(),
            ));
        } catch (LockTimeoutException) {
            throw new WorkUnavailable('clarity', 'Another agent is reading Clarity. Try again in a few minutes.');
        }
    }

    private function dashboard(#[\SensitiveParameter] string $token): ClarityDashboard
    {
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(4)->timeout(8)
                ->get('https://www.clarity.ms/export-data/api/v1/project-live-insights', ['numOfDays' => 3]);
            if ($response->ok() && is_array($response->json())) {
                return new ClarityDashboard($response->json());
            }
        } catch (ConnectionException) {
            // The service error below contains no provider response or credentials.
        }
        throw new WorkUnavailable('clarity', 'No Clarity traffic summary was available. Check the project token and export quota.');
    }

    /** HubSpot search is a read operation. Ask only for the count and a single result. */
    public function hubspot(#[\SensitiveParameter] string $token, string $timezone): int
    {
        $today = CarbonImmutable::today($timezone);
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(4)->timeout(8)
                ->post('https://api.hubapi.com/crm/v3/objects/deals/search', [
                    'limit' => 1, 'properties' => ['dealstage'],
                    'filterGroups' => [['filters' => [
                        ['propertyName' => 'hs_is_closed_won', 'operator' => 'EQ', 'value' => 'true'],
                        ['propertyName' => 'closedate', 'operator' => 'GTE', 'value' => (string) $today->subWeek()->getTimestampMs()],
                        ['propertyName' => 'closedate', 'operator' => 'LT', 'value' => (string) $today->getTimestampMs()],
                    ]]],
                ]);
            if ($response->ok() && ! $response->json('error') && is_int($response->json('total')) && $response->json('total') >= 0) {
                return $response->json('total');
            }
        } catch (ConnectionException) {
            // Do not record the underlying request.
        }
        throw new WorkUnavailable('hubspot', 'Could not read won deals. Check that your HubSpot token has deals read access.');
    }
}
