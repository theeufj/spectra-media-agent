<?php

namespace App\Services\GoogleAds\CommonServices;

use App\Contracts\Ads\CampaignPerformanceSource;
use App\Models\Campaign;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\GoogleAds\BaseGoogleAdsService;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsException;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;

class GetCampaignPerformance extends BaseGoogleAdsService implements CampaignPerformanceSource
{
    /**
     * Get performance metrics for a campaign.
     *
     * @param  string  $dateRange  'LAST_30_DAYS', 'YESTERDAY', 'LAST_7_DAYS', etc.
     */
    public function __invoke(string $customerId, string $campaignResourceName, string $dateRange = 'LAST_30_DAYS'): ?array
    {
        return $this->metrics($customerId, "campaign.resource_name = '$campaignResourceName' AND segments.date DURING $dateRange");
    }

    /** Reports cover the entire local campaign. Placement-specific optimizers use __invoke. */
    public function forCampaign(Campaign $campaign, string $from, string $to): ?array
    {
        $resources = GoogleCampaignResources::forCampaign($campaign);
        if ($resources === []) {
            return null;
        }
        if (! $this->customer || $campaign->customer_id !== $this->customer->id
            || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to)) {
            throw new \InvalidArgumentException('Invalid campaign account or report dates.');
        }
        $ids = array_map(static fn (string $resource) => basename($resource), $resources);

        return $this->metrics($this->customer->cleanGoogleCustomerId(),
            'campaign.id IN ('.implode(',', $ids).") AND segments.date BETWEEN '{$from}' AND '{$to}'");
    }

    private function metrics(string $customerId, string $filter): ?array
    {
        $this->ensureClient();

        $query = 'SELECT '.
                 'metrics.impressions, '.
                 'metrics.clicks, '.
                 'metrics.cost_micros, '.
                 'metrics.conversions, '.
                 'metrics.conversions_value, '.
                 'metrics.ctr, '.
                 'metrics.average_cpc, '.
                 'metrics.cost_per_conversion '.
                 'FROM campaign '.
                 "WHERE {$filter}";

        try {
            $response = $this->searchQuery($customerId, $query);

            // Aggregating metrics if multiple rows returned (though for campaign level without other segments, should be one row)
            $metrics = [
                'impressions' => 0,
                'clicks' => 0,
                'cost_micros' => 0,
                'conversions' => 0.0,
                'conversion_value' => 0.0,
                'ctr' => 0.0,
                'average_cpc' => 0.0,
                'cost_per_conversion' => 0.0,
            ];

            $count = 0;
            foreach ($response->getIterator() as $googleAdsRow) {
                /** @var GoogleAdsRow $googleAdsRow */
                $rowMetrics = $googleAdsRow->getMetrics();

                $metrics['impressions'] += $rowMetrics->getImpressions();
                $metrics['clicks'] += $rowMetrics->getClicks();
                $metrics['cost_micros'] += $rowMetrics->getCostMicros();
                $metrics['conversions'] += $rowMetrics->getConversions();
                $metrics['conversion_value'] += $rowMetrics->getConversionsValue();

                // CTR, CPC, CPA are calculated fields or averages, but API returns them for the row.
                // If we have multiple rows (e.g. if we segmented by date), we'd need to recalculate.
                // For this query, we expect one row.
                $metrics['ctr'] = $rowMetrics->getCtr();
                $metrics['average_cpc'] = $rowMetrics->getAverageCpc();
                $metrics['cost_per_conversion'] = $rowMetrics->getCostPerConversion();

                $count++;
            }

            if ($count === 0) {
                return null;
            }

            if ($count > 1) {
                $metrics['ctr'] = $metrics['impressions'] > 0 ? $metrics['clicks'] / $metrics['impressions'] : 0.0;
                $metrics['average_cpc'] = $metrics['clicks'] > 0 ? $metrics['cost_micros'] / $metrics['clicks'] : 0.0;
                $metrics['cost_per_conversion'] = $metrics['conversions'] > 0 ? $metrics['cost_micros'] / $metrics['conversions'] : 0.0;
            }

            return $metrics;

        } catch (GoogleAdsException $e) {
            $this->logError('Failed to get campaign performance: '.$e->getMessage());

            return null;
        }
    }
}
