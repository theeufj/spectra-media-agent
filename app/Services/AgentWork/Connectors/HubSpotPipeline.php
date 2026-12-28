<?php

namespace App\Services\AgentWork\Connectors;

use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Search totals only. Do not collect deal names, owners, notes, email addresses or contact records. */
final class HubSpotPipeline
{
    public function read(#[\SensitiveParameter] string $token, string $timezone): array
    {
        $open = ['propertyName' => 'hs_is_closed', 'operator' => 'EQ', 'value' => 'false'];
        $missing = ['propertyName' => 'notes_next_activity_date', 'operator' => 'NOT_HAS_PROPERTY'];
        $older = ['propertyName' => 'createdate', 'operator' => 'LT',
            'value' => (string) CarbonImmutable::today($timezone)->subWeek()->getTimestampMs()];
        $unassigned = ['propertyName' => 'hubspot_owner_id', 'operator' => 'NOT_HAS_PROPERTY'];
        $counts = [];
        $client = Http::acceptJson()->withToken($token)->withoutRedirecting()->connectTimeout(3)->timeout(5);
        foreach (['open' => [$open], 'missing' => [$open, $missing], 'aged' => [$open, $missing, $older],
            'unassigned' => [$open, $unassigned]] as $key => $filters) {
            try {
                $response = $client->post('https://api.hubapi.com/crm/v3/objects/deals/search', [
                    'filterGroups' => [['filters' => $filters]], 'properties' => ['dealstage'], 'limit' => 1,
                ]);
            } catch (ConnectionException) {
                throw $this->unavailable();
            }
            $total = $response->json('total');
            if (! $response->ok() || ! is_int($total) || $total < 0 || $response->json('error')) {
                throw $this->unavailable();
            }
            $counts[$key] = $total;
        }

        if ($counts['aged'] > $counts['missing'] || max($counts['missing'], $counts['unassigned']) > $counts['open']) {
            throw new WorkUnavailable('hubspot_changed', 'The deal counts changed during this check. Refresh before prioritising follow-up.');
        }

        return $counts;
    }

    private function unavailable(): WorkUnavailable
    {
        return new WorkUnavailable('hubspot_pipeline', 'HubSpot could not confirm the open pipeline. Check deal read access and retry.');
    }
}
