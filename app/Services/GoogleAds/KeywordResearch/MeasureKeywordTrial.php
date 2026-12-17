<?php

namespace App\Services\GoogleAds\KeywordResearch;

use App\Models\Campaign;
use App\Services\GoogleAds\BaseGoogleAdsService;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Enums\AdNetworkTypeEnum\AdNetworkType;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;

/** Read-only attribution for a verified batch of newly created Search criteria. */
class MeasureKeywordTrial extends BaseGoogleAdsService
{
    /** $until is the current time in the Google account's verified reporting timezone. */
    public function measure(Campaign $campaign, array $resources, CarbonImmutable $from, CarbonImmutable $until): array
    {
        // keyword_view supports calendar dates, not hours. These resources did
        // not exist before the trial, so the creation date belongs to the test.
        $from = $from->setTimezone($until->getTimezone());
        $result = ['status' => 'unavailable', 'source' => 'keyword_view', 'granularity' => 'account_date',
            'coverage' => 'to_date_including_partial_day', 'reporting_lag_possible' => true,
            'from' => $from->toIso8601String(), 'until' => $until->toIso8601String(),
            'time_zone' => $until->timezoneName, 'checked_at' => now()->toIso8601String(),
            'note' => 'Google Search totals include the partial current day. Reporting can lag and totals can change.',
            'impressions' => null, 'clicks' => null, 'cost_micros' => null, 'by_resource' => []];
        try {
            $customerId = $this->customer?->cleanGoogleCustomerId();
            $campaignResource = $campaign->googleAdsResourceName();
            if (! $customerId || ! ctype_digit($customerId) || ! $this->customer->id
                || $campaign->customer_id !== $this->customer->id || $campaign->customer?->cleanGoogleCustomerId() !== $customerId
                || ! $campaign->googleCampaignNumericId()
                || $campaignResource !== "customers/{$customerId}/campaigns/{$campaign->googleCampaignNumericId()}") {
                return [...$result, 'reason' => 'campaign_scope_unverified'];
            }
            $repair = $campaign->search_delivery_state['repair'] ?? [];
            $now = CarbonImmutable::now($until->getTimezone());
            if ($from->gte($until) || $until->gt($now) || $until->lt($now->subMinute()) || ! $until->isSameDay($now)
                || ($repair['purpose'] ?? null) !== 'bounded_expansion' || ! empty($repair['errors']) || ! empty($repair['rollback'])
                || empty($repair['started_at']) || ! $from->equalTo(CarbonImmutable::parse($repair['started_at']))
                || empty($repair['baseline_keyword_resources']) || ! $resources || count($resources) > 3
                || count($resources) !== count($repair['added_keywords'] ?? [])
                || $resources !== array_column($repair['added_keywords'] ?? [], 'resource')) {
                return [...$result, 'reason' => 'trial_unverified'];
            }

            $totals = ['impressions' => 0, 'clicks' => 0, 'cost_micros' => 0];
            $byResource = [];
            foreach ($resources as $resource) {
                if (! is_string($resource) || ! preg_match("#^customers/{$customerId}/adGroupCriteria/[1-9][0-9]*~[1-9][0-9]*$#D", $resource)
                    || isset($byResource[$resource]) || in_array($resource, $repair['baseline_keyword_resources'], true)) {
                    return [...$result, 'reason' => 'trial_resource_unverified'];
                }
                $byResource[$resource] = $totals;
            }
            $criteria = implode("', '", $resources);
            $query = "SELECT campaign.resource_name, customer.time_zone, ad_group_criterion.resource_name,
                             segments.date, segments.ad_network_type, metrics.impressions, metrics.clicks, metrics.cost_micros
                      FROM keyword_view WHERE campaign.resource_name = '{$campaignResource}'
                      AND ad_group_criterion.resource_name IN ('{$criteria}')
                      AND segments.ad_network_type = SEARCH
                      AND segments.date BETWEEN '{$from->toDateString()}' AND '{$until->toDateString()}'";
            $seen = [];
            foreach ($this->rows($customerId, $query) as $row) {
                $resource = $row->getAdGroupCriterion()?->getResourceName();
                $segments = $row->getSegments();
                $date = $segments?->getDate();
                $metrics = $row->getMetrics();
                if ($row->getCampaign()?->getResourceName() !== $campaignResource
                    || $row->getCustomer()?->getTimeZone() !== $until->timezoneName || ! isset($byResource[$resource])
                    || $segments?->getAdNetworkType() !== AdNetworkType::SEARCH
                    || ! $date || ! CarbonImmutable::hasFormat($date, 'Y-m-d') || isset($seen[$resource][$date])
                    || $date < $from->toDateString() || $date > $until->toDateString()
                    || ! $metrics?->hasImpressions() || ! $metrics->hasClicks() || ! $metrics->hasCostMicros()) {
                    return [...$result, 'reason' => 'trial_rows_unverified'];
                }
                $seen[$resource][$date] = true;
                foreach (['impressions' => $metrics->getImpressions(), 'clicks' => $metrics->getClicks(),
                    'cost_micros' => $metrics->getCostMicros()] as $field => $value) {
                    $amount = filter_var($value, FILTER_VALIDATE_INT);
                    if ($amount === false || $amount < 0 || $amount > PHP_INT_MAX - $totals[$field]) {
                        return [...$result, 'reason' => 'trial_metrics_unverified'];
                    }
                    $totals[$field] += $amount;
                    $byResource[$resource][$field] += $amount;
                }
            }

            // Google omits dates with no activity. Only a fully consumed query
            // may establish zero reported impressions for a verified criterion.
            return [...$result, ...$totals, 'status' => 'measured', 'by_resource' => $byResource];
        } catch (\Throwable $e) {
            report($e);

            return [...$result, 'reason' => 'trial_measurement_unavailable'];
        }
    }

    /** @return iterable<GoogleAdsRow> */
    protected function rows(string $customerId, string $query): iterable
    {
        $this->ensureClient();

        return $this->searchQuery($customerId, $query)->iterateAllElements();
    }
}
