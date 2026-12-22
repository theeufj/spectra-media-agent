<?php

namespace App\Services\AgentWork;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class ToolInsights
{
    public function clarity(#[\SensitiveParameter] string $token): int
    {
        try {
            $response = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(4)->timeout(8)
                ->get('https://www.clarity.ms/export-data/api/v1/project-live-insights', ['numOfDays' => 3]);
            if ($response->ok() && is_array($response->json())) {
                $traffic = collect($response->json())->firstWhere('metricName', 'Traffic');
                $count = $traffic['information'][0]['totalSessionCount'] ?? null;
                if (is_int($count) && $count >= 0 || is_string($count) && ctype_digit($count)) {
                    return (int) $count;
                }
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
            if ($response->ok() && is_int($response->json('total')) && $response->json('total') >= 0) {
                return $response->json('total');
            }
        } catch (ConnectionException) {
            // Do not record the underlying request.
        }
        throw new WorkUnavailable('hubspot', 'Could not read won deals. Check that your HubSpot token has deals read access.');
    }
}
