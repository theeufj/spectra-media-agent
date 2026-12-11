<?php

namespace App\Services\GoogleAds\CommonServices;

use App\Services\GoogleAds\BaseGoogleAdsService;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;

class ReadDailyCampaignPerformance extends BaseGoogleAdsService
{
    /**
     * All placements in one request. The caller publishes the daily totals only
     * once every page has been read, so a partial response cannot replace a day.
     *
     * @param  list<string>  $resources
     * @return iterable<GoogleAdsRow>
     */
    public function rows(string $account, array $resources, int $daysBack, ?string $through = null): iterable
    {
        $this->ensureClient();
        $ids = $this->ids($account, $resources);
        $timezone = $this->customer?->timezone ?: config('app.timezone');
        $today = $through === null ? now($timezone) : \Carbon\CarbonImmutable::parse($through, $timezone);
        $dateFrom = $today->copy()->subDays($daysBack)->toDateString();
        $dateTo = $today->toDateString();
        $query = 'SELECT customer.id, customer.currency_code, campaign.id, metrics.impressions, metrics.clicks, metrics.interactions, '
            .'metrics.cost_micros, metrics.conversions, metrics.conversions_value, '
            .'metrics.search_impression_share, metrics.search_top_impression_share, '
            .'metrics.view_through_conversions, metrics.all_conversions, segments.date FROM campaign '
            ."WHERE campaign.id IN ({$ids}) AND segments.date BETWEEN '{$dateFrom}' AND '{$dateTo}'";

        return $this->searchQuery($account, $query)->iterateAllElements();
    }

    /**
     * Independent reconciliation query. Avoid segmenting by date or relying
     * on the local reporting table used for daily settlement.
     *
     * @param  list<string>  $resources
     */
    public function windowMicros(string $account, array $resources, string $start, string $end): int
    {
        $this->ensureClient();
        $ids = $this->ids($account, $resources);
        $from = \Carbon\CarbonImmutable::parse($start)->toDateString();
        $to = \Carbon\CarbonImmutable::parse($end)->toDateString();
        $query = "SELECT campaign.id, metrics.cost_micros FROM campaign WHERE campaign.id IN ({$ids}) "
            ."AND segments.date BETWEEN '{$from}' AND '{$to}'";
        $costs = [];
        foreach ($this->searchQuery($account, $query)->iterateAllElements() as $row) {
            $resource = "customers/{$account}/campaigns/".$row->getCampaign()->getId();
            if (! in_array($resource, $resources, true) || isset($costs[$resource])) {
                throw new \RuntimeException('Unexpected Google campaign in spend reconciliation.');
            }
            $costs[$resource] = (int) $row->getMetrics()->getCostMicros();
        }

        return array_sum($costs);
    }

    /** @param list<string> $resources */
    private function ids(string $account, array $resources): string
    {
        $ids = [];
        foreach ($resources as $resource) {
            if (! preg_match('#^customers/'.preg_quote($account, '#').'/campaigns/([1-9][0-9]*)$#D', $resource, $matches)) {
                throw new \InvalidArgumentException('Google campaign does not belong to this ad account.');
            }
            $ids[] = $matches[1];
        }

        return implode(',', $ids);
    }
}
