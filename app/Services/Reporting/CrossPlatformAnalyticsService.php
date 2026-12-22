<?php

namespace App\Services\Reporting;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\FacebookAdsPerformanceData;
use App\Models\GoogleAdsPerformanceData;
use App\Models\LinkedInAdsPerformanceData;
use App\Models\MicrosoftAdsPerformanceData;
use Illuminate\Validation\ValidationException;

/**
 * Cross-Platform Analytics Service.
 *
 * Aggregates performance data from Google, Facebook, Microsoft, and LinkedIn
 * into unified metrics for the Advanced Analytics Dashboard.
 */
class CrossPlatformAnalyticsService
{
    private const PERFORMANCE_MODELS = [
        'google' => GoogleAdsPerformanceData::class,
        'facebook' => FacebookAdsPerformanceData::class,
        'microsoft' => MicrosoftAdsPerformanceData::class,
        'linkedin' => LinkedInAdsPerformanceData::class,
    ];

    /**
     * Summaries already computed on this instance, keyed by customer and window.
     *
     * getPlatformComparison() and getFunnelAnalysis() are both derived views of
     * getSummary(), and the dashboard renders both — so one page load ran the
     * four platform aggregates twice over. Memoised on the instance rather than
     * cached: the caller holds it for one request, and stale ad spend in an
     * admin's face is worse than the four queries.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $summaries = [];

    /**
     * Get unified summary across all platforms for a customer.
     */
    public function getSummary(Customer $customer, int $days = 30): array
    {
        return $this->summaries[$customer->getKey().':'.$days] ??= $this->computeSummary($customer, $days);
    }

    /**
     * @return array<string, mixed>
     */
    private function computeSummary(Customer $customer, int $days): array
    {
        $startDate = now()->subDays($days)->toDateString();
        $campaignIds = Campaign::where('customer_id', $customer->id)->pluck('id');

        $google = $this->getPlatformMetrics('google', $campaignIds, $startDate);
        $facebook = $this->getPlatformMetrics('facebook', $campaignIds, $startDate);
        $microsoft = $this->getPlatformMetrics('microsoft', $campaignIds, $startDate);
        $linkedin = $this->getPlatformMetrics('linkedin', $campaignIds, $startDate);

        $platforms = compact('google', 'facebook', 'microsoft', 'linkedin');

        $totals = [
            'impressions' => 0,
            'clicks' => 0,
            'cost' => 0,
            'conversions' => 0,
            'conversion_value' => 0,
        ];

        foreach ($platforms as $p) {
            $totals['impressions'] += $p['impressions'];
            $totals['clicks'] += $p['clicks'];
            $totals['cost'] += $p['cost'];
            $totals['conversions'] += $p['conversions'];
            $totals['conversion_value'] += $p['conversion_value'];
        }

        $totals['ctr'] = $totals['impressions'] > 0 ? round($totals['clicks'] / $totals['impressions'] * 100, 2) : 0;
        $totals['cpc'] = $totals['clicks'] > 0 ? round($totals['cost'] / $totals['clicks'], 2) : 0;
        $totals['cpa'] = $totals['conversions'] > 0 ? round($totals['cost'] / $totals['conversions'], 2) : 0;
        $totals['roas'] = $totals['cost'] > 0 ? round($totals['conversion_value'] / $totals['cost'], 2) : 0;

        return [
            'totals' => $totals,
            'platforms' => $platforms,
            'days' => $days,
            'period' => [
                'start' => $startDate,
                'end' => now()->toDateString(),
            ],
        ];
    }

    /**
     * Get daily time-series data across all platforms.
     */
    public function getDailyTimeSeries(Customer $customer, int $days = 30): array
    {
        $startDate = now()->subDays($days)->toDateString();
        $campaignIds = Campaign::where('customer_id', $customer->id)->pluck('id');

        $series = [];

        // Google
        $google = GoogleAdsPerformanceData::whereIn('campaign_id', $campaignIds)
            ->where('date', '>=', $startDate)
            ->selectRaw('date, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(cost) as cost, SUM(conversions) as conversions, SUM(conversion_value) as conversion_value')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // Facebook
        $facebook = FacebookAdsPerformanceData::whereIn('campaign_id', $campaignIds)
            ->where('date', '>=', $startDate)
            ->selectRaw('date, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(cost) as cost, SUM(conversions) as conversions, SUM(conversion_value) as conversion_value')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // Microsoft
        $microsoft = MicrosoftAdsPerformanceData::whereIn('campaign_id', $campaignIds)
            ->where('date', '>=', $startDate)
            ->selectRaw('date, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(cost) as cost, SUM(conversions) as conversions, SUM(conversion_value) as conversion_value')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // LinkedIn
        $linkedin = LinkedInAdsPerformanceData::whereIn('campaign_id', $campaignIds)
            ->where('date', '>=', $startDate)
            ->selectRaw('date, SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(cost) as cost, SUM(conversions) as conversions, SUM(conversion_value) as conversion_value')
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // Merge into unified time series
        $allDates = collect()
            ->merge($google->keys())
            ->merge($facebook->keys())
            ->merge($microsoft->keys())
            ->merge($linkedin->keys())
            ->unique()
            ->sort()
            ->values();

        foreach ($allDates as $date) {
            $g = $google->get($date);
            $f = $facebook->get($date);
            $m = $microsoft->get($date);
            $l = $linkedin->get($date);

            $series[] = [
                'date' => $date,
                'google' => $this->extractMetrics($g),
                'facebook' => $this->extractMetrics($f),
                'microsoft' => $this->extractMetrics($m),
                'linkedin' => $this->extractMetrics($l),
                'total' => [
                    'impressions' => ($g->impressions ?? 0) + ($f->impressions ?? 0) + ($m->impressions ?? 0) + ($l->impressions ?? 0),
                    'clicks' => ($g->clicks ?? 0) + ($f->clicks ?? 0) + ($m->clicks ?? 0) + ($l->clicks ?? 0),
                    'cost' => round(($g->cost ?? 0) + ($f->cost ?? 0) + ($m->cost ?? 0) + ($l->cost ?? 0), 2),
                    'conversions' => ($g->conversions ?? 0) + ($f->conversions ?? 0) + ($m->conversions ?? 0) + ($l->conversions ?? 0),
                ],
            ];
        }

        return $series;
    }

    /**
     * Get platform comparison metrics for a pie/bar chart.
     */
    public function getPlatformComparison(Customer $customer, int $days = 30): array
    {
        $summary = $this->getSummary($customer, $days);
        $platforms = $summary['platforms'];
        $totals = $summary['totals'];

        $comparison = [];
        foreach ($platforms as $name => $metrics) {
            $comparison[] = [
                'platform' => ucfirst($name),
                'impressions' => $metrics['impressions'],
                'clicks' => $metrics['clicks'],
                'cost' => $metrics['cost'],
                'conversions' => $metrics['conversions'],
                'roas' => $metrics['roas'],
                'spend_share' => $totals['cost'] > 0 ? round($metrics['cost'] / $totals['cost'] * 100, 1) : 0,
                'conversion_share' => $totals['conversions'] > 0 ? round($metrics['conversions'] / $totals['conversions'] * 100, 1) : 0,
            ];
        }

        return $comparison;
    }

    /**
     * Get funnel analysis: impressions → clicks → conversions with drop-off rates.
     */
    public function getFunnelAnalysis(Customer $customer, int $days = 30): array
    {
        $summary = $this->getSummary($customer, $days);
        $t = $summary['totals'];

        return [
            'stages' => [
                ['name' => 'Impressions', 'value' => $t['impressions'], 'rate' => 100],
                ['name' => 'Clicks', 'value' => $t['clicks'], 'rate' => $t['impressions'] > 0 ? round($t['clicks'] / $t['impressions'] * 100, 2) : 0],
                ['name' => 'Conversions', 'value' => $t['conversions'], 'rate' => $t['clicks'] > 0 ? round($t['conversions'] / $t['clicks'] * 100, 2) : 0],
            ],
            'overall_conversion_rate' => $t['impressions'] > 0 ? round($t['conversions'] / $t['impressions'] * 100, 4) : 0,
            'cost_per_funnel_stage' => [
                'cpm' => $t['impressions'] > 0 ? round($t['cost'] / $t['impressions'] * 1000, 2) : 0,
                'cpc' => $t['cpc'],
                'cpa' => $t['cpa'],
            ],
        ];
    }

    /**
     * A close needs one account before the dashboard combines channels and
     * substitutes zeros. Include a day only if every expected campaign reported.
     *
     * @param  list<string>  $campaignUuids
     * @return array<string, array{spend_cents: int, clicks: int, conversions: float}>
     */
    public function completePlatformDays(Customer $customer, string $platform, array $campaignUuids, string $from, string $to): array
    {
        $model = self::PERFORMANCE_MODELS[$platform] ?? null;
        if (! $model) {
            throw ValidationException::withMessages(['platform' => 'Choose google, facebook, microsoft or linkedin.']);
        }
        $ids = Campaign::forCustomer($customer)->whereIn('uuid', $campaignUuids)->pluck('id');
        if ($ids->isEmpty() || $ids->count() !== count($campaignUuids)) {
            throw ValidationException::withMessages(['campaign' => 'Every campaign must belong to the selected business.']);
        }

        // Read raw dates and integer cents directly, bypassing the models'
        // date and float casts. A campaign can have multiple placements.
        return $model::whereIn('campaign_id', $ids)
            ->whereBetween('date', [$from, $to])
            ->selectRaw('date, (SUM(cost) * 100)::bigint AS spend_cents, SUM(clicks) AS clicks, ROUND(SUM(conversions::numeric), 6) AS conversions')
            ->groupBy('date')
            ->havingRaw('COUNT(DISTINCT campaign_id) = ?', [$ids->count()])
            ->toBase()->get()
            ->mapWithKeys(fn ($row) => [$row->date => [
                'spend_cents' => (int) $row->spend_cents,
                'clicks' => (int) $row->clicks,
                'conversions' => (float) $row->conversions,
            ]])->all();
    }

    protected function getPlatformMetrics(string $platform, $campaignIds, string $startDate): array
    {
        $model = self::PERFORMANCE_MODELS[$platform] ?? null;

        if (! $model) {
            return $this->emptyMetrics();
        }

        // Summed in the database, not in PHP: this hydrated every performance
        // row for every campaign on the platform — four platforms' worth of a
        // month of daily rows — only to add five columns up.
        $data = $model::whereIn('campaign_id', $campaignIds)
            ->where('date', '>=', $startDate)
            ->selectRaw('SUM(impressions) as impressions, SUM(clicks) as clicks, SUM(cost) as cost, SUM(conversions) as conversions, SUM(conversion_value) as conversion_value')
            ->first();

        if (! $data) {
            return $this->emptyMetrics();
        }

        $impressions = (int) $data->impressions;
        $clicks = (int) $data->clicks;
        $cost = round((float) $data->cost, 2);
        $conversions = (float) $data->conversions;
        $conversionValue = round((float) $data->conversion_value, 2);

        return [
            'impressions' => $impressions,
            'clicks' => $clicks,
            'cost' => $cost,
            'conversions' => $conversions,
            'conversion_value' => $conversionValue,
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0,
            'cpc' => $clicks > 0 ? round($cost / $clicks, 2) : 0,
            'cpa' => $conversions > 0 ? round($cost / $conversions, 2) : 0,
            'roas' => $cost > 0 ? round($conversionValue / $cost, 2) : 0,
        ];
    }

    protected function emptyMetrics(): array
    {
        return [
            'impressions' => 0, 'clicks' => 0, 'cost' => 0,
            'conversions' => 0, 'conversion_value' => 0,
            'ctr' => 0, 'cpc' => 0, 'cpa' => 0, 'roas' => 0,
        ];
    }

    protected function extractMetrics($row): array
    {
        if (! $row) {
            return $this->emptyMetrics();
        }

        return [
            'impressions' => $row->impressions ?? 0,
            'clicks' => $row->clicks ?? 0,
            'cost' => round($row->cost ?? 0, 2),
            'conversions' => $row->conversions ?? 0,
            'conversion_value' => round($row->conversion_value ?? 0, 2),
        ];
    }
}
