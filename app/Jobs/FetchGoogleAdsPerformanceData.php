<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Models\GoogleAdsPerformanceData;
use App\Models\Recommendation;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\CircuitBreaker\CircuitBreakerService;
use App\Services\GoogleAds\CommonServices\ReadDailyCampaignPerformance;
use App\Services\GoogleAds\RecommendationGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FetchGoogleAdsPerformanceData implements ShouldQueue
{
    /**
     * A soft-deleted customer/campaign mid-queue means the work is moot —
     * discard quietly instead of filling failed_jobs with ModelNotFound.
     */
    public $deleteWhenMissingModels = true;

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 5;

    public $backoff = [10, 20, 30, 40, 50];

    protected Campaign $campaign;

    protected ?string $resourceId = null;

    public ?string $spendDate = null;

    public function __construct(Campaign $campaign, ?string $spendDate = null, ?string $resourceId = null)
    {
        $this->campaign = $campaign;
        $this->resourceId = $resourceId;
        $this->spendDate = $spendDate;
    }

    public function handle(): void
    {
        ['resources' => $resources, 'entries' => $entries, 'errors' => $problems] = GoogleCampaignResources::inspect($this->campaign);
        if ($problems !== []) {
            throw new \RuntimeException(implode(' ', $problems));
        }
        // Preserve per-resource queue isolation for routine imports. A
        // settlement backfill requests a whole day and publishes it atomically.
        if ($this->resourceId !== null) {
            $resources = array_values(array_filter($resources, fn ($resource) => $entries[$resource]['resource_id'] === $this->resourceId));
        } elseif ($this->spendDate === null && count($resources) > 1) {
            foreach ($resources as $resource) {
                static::dispatch($this->campaign->withoutRelations(), null, $entries[$resource]['resource_id']);
            }

            return;
        }
        if ($resources === []) {
            return;
        }

        $lock = Cache::lock('fetch-google-performance-'.$this->campaign->id.'-'.($this->resourceId ?? 'day'), 600);
        $breaker = new CircuitBreakerService('GoogleAdsAPI');
        if (! $breaker->isAvailable() || ! $lock->get()) {
            Log::warning("Google performance fetch deferred for campaign {$this->campaign->id}.");

            return;
        }

        try {
            $customer = $this->campaign->customer;
            $account = $customer->cleanGoogleCustomerId();
            $reader = app(ReadDailyCampaignPerformance::class, ['customer' => $customer]);
            $today = now($customer->timezone ?: config('app.timezone'))->toImmutable()->startOfDay();
            $through = $this->spendDate ? $today->setDateFrom($this->spendDate) : $today;
            $hasData = $this->campaign->googleAdsPerformanceData()->where('google_campaign_id', $entries[$resources[0]]['resource_id'])->exists();
            $daysBack = $this->spendDate ? 0 : ($hasData ? 7 : 30);
            $from = $through->subDays($daysBack);
            $placements = [];
            foreach ($reader->rows($account, $resources, $daysBack, $through->toDateString()) as $row) {
                $resource = "customers/{$account}/campaigns/".$row->getCampaign()->getId();
                $currency = $row->getCustomer()?->getCurrencyCode();
                if (! in_array($resource, $resources, true) || (string) $row->getCustomer()?->getId() !== $account
                    || ! preg_match('/^[A-Z]{3}$/D', (string) $currency)) {
                    throw new \RuntimeException('Daily Google delivery did not identify the requested account, campaign and currency.');
                }
                $date = $row->getSegments()->getDate();
                if ($date < $from->toDateString() || $date > $through->toDateString() || isset($placements[$resource][$date])) {
                    throw new \RuntimeException('Unexpected or duplicate Google performance date.');
                }
                $metrics = $row->getMetrics();
                $placements[$resource][$date] = [
                    'currency' => $currency,
                    'impressions' => $metrics->getImpressions(),
                    'clicks' => $metrics->getClicks(),
                    'interactions' => $metrics->getInteractions(),
                    'cost_micros' => (int) $metrics->getCostMicros(),
                    'conversions' => $metrics->getConversions(),
                    'conversion_value' => $metrics->getConversionsValue(),
                    'view_through_conversions' => $metrics->getViewThroughConversions(),
                    'all_conversions' => $metrics->getAllConversions(),
                    'search_impression_share' => $metrics->hasSearchImpressionShare() ? $metrics->getSearchImpressionShare() : null,
                    'search_top_impression_share' => $metrics->hasSearchTopImpressionShare() ? $metrics->getSearchTopImpressionShare() : null,
                ];
            }
            $breaker->recordSuccess();

            // A completed, fully paginated report can omit zero-activity days.
            // Never publish a partial page or today's provisional spend as final.
            $existing = $this->campaign->googleAdsPerformanceData()
                ->whereBetween('date', [$from->toDateString(), $through->toDateString()])
                ->where(fn ($query) => $query->where('google_account_id', $account)->orWhereNull('google_account_id'))
                ->get(['google_campaign_id', 'date', 'currency'])
                ->keyBy(fn ($record) => $record->google_campaign_id.'|'.$record->date->toDateString());
            $reports = [];
            $totals = [];
            $reportedAt = now();
            for ($day = $from; $day <= $through; $day = $day->addDay()) {
                $date = $day->toDateString();
                foreach ($resources as $resource) {
                    $entry = $entries[$resource];
                    $metrics = $placements[$resource][$date] ?? null;
                    $prior = $existing->get($entry['resource_id'].'|'.$date);
                    if ($metrics !== null || ($day < $today && $prior)) {
                        $totals[] = $this->summarize($date, $metrics ?? []) + [
                            'google_campaign_id' => $entry['resource_id'], 'google_account_id' => $account,
                            'strategy_id' => $entry['strategy_id'], 'currency' => $metrics['currency'] ?? $prior?->currency,
                        ];
                    }
                    if ($day < $today) {
                        $reports[] = [
                            'campaign_id' => $this->campaign->id, 'spend_date' => $date,
                            'resource_name' => $resource, 'cost_micros' => $metrics['cost_micros'] ?? 0,
                            'impressions' => $metrics['impressions'] ?? 0, 'reported_at' => $reportedAt,
                        ];
                    }
                }
            }
            DB::transaction(function () use ($reports, $totals) {
                if ($reports !== []) {
                    DB::table('google_campaign_spend_reports')->upsert($reports,
                        ['campaign_id', 'spend_date', 'resource_name'], ['cost_micros', 'impressions', 'reported_at']);
                }
                if ($totals !== []) {
                    GoogleAdsPerformanceData::upsert($totals, ['campaign_id', 'google_campaign_id', 'date']);
                }
            });

            if ($this->spendDate !== null) {
                return;
            }

            // A recommendation for one Google campaign must use only that
            // placement's performance and budget, never its siblings' spend.
            $this->recommend($placements, $entries);
        } catch (\Throwable $e) {
            $breaker->recordFailure();
            Log::error("Error in Google performance fetch for campaign {$this->campaign->id}: ".$e->getMessage());
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function summarize(string $date, array $metrics): array
    {
        $impressions = $metrics['impressions'] ?? 0;
        $clicks = $metrics['clicks'] ?? 0;
        $conversions = $metrics['conversions'] ?? 0;
        $micros = $metrics['cost_micros'] ?? 0;
        $cost = bcdiv((string) $micros, '1000000', 6);

        return [
            'campaign_id' => $this->campaign->id,
            'date' => $date,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'cost' => $cost,
            'conversions' => $conversions,
            'conversion_value' => ($metrics['conversion_value'] ?? 0),
            'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0,
            'cpc' => $clicks > 0 ? round($micros / $clicks / 1_000_000, 2) : 0,
            'cpa' => $conversions > 0 ? round($micros / $conversions / 1_000_000, 2) : 0,
            'search_impression_share' => $metrics['search_impression_share'] ?? null,
            'search_top_impression_share' => $metrics['search_top_impression_share'] ?? null,
            'view_through_conversions' => ($metrics['view_through_conversions'] ?? 0),
            'all_conversions' => ($metrics['all_conversions'] ?? 0),
            'interaction_rate' => $impressions > 0 ? ($metrics['interactions'] ?? 0) / $impressions : null,
        ];
    }

    private function recommend(array $placements, array $entries): void
    {
        foreach ($placements as $resource => $rows) {
            $entry = $entries[$resource];
            $strategy = $entry['strategy_id'] ? $this->campaign->strategies()->find($entry['strategy_id']) : null;
            if (! $strategy) {
                continue;
            }
            $data = [];
            foreach ($rows as $date => $metrics) {
                $data[] = $this->summarize($date, $metrics);
            }
            $config = ['campaignId' => $resource, 'dailyBudget' => $strategy->daily_budget ?? $this->campaign->daily_budget];
            foreach (app(RecommendationGenerationService::class)($data, $config) as $rec) {
                Recommendation::create([
                    'campaign_id' => $this->campaign->id,
                    'type' => $rec['type'] ?? 'UNKNOWN',
                    'target_entity' => array_merge($this->recommendationTarget($rec, $resource), [
                        'external_campaign_id' => $entry['resource_id'], 'strategy_id' => $entry['strategy_id'], 'account_id' => $entry['account_id'],
                    ]),
                    'parameters' => $this->recommendationParameters($rec),
                    'rationale' => $rec['rationale'] ?? '',
                    'status' => 'pending',
                ]);
            }
        }
    }

    /**
     * What a recommendation acts on.
     *
     * RecommendationGenerationService emits target_campaign_id or keyword_text
     * depending on the type, and the LLM path emits whatever the model returned.
     * This job read 'target_entity' and 'parameters' — keys none of those shapes
     * produce — so every fetch threw "Undefined array key", released, and burned
     * all five retries. Fourteen failed jobs in a day, and no recommendation was
     * ever stored from this path.
     *
     * @param  array<string, mixed>  $rec
     * @return array<string, mixed>
     */
    private function recommendationTarget(array $rec, ?string $resource = null): array
    {
        foreach (['target_entity', 'target_campaign_id', 'keyword_text', 'target'] as $key) {
            if (! empty($rec[$key])) {
                return is_array($rec[$key]) ? $rec[$key] : [$key => $rec[$key]];
            }
        }

        return ['campaign_id' => $resource ?? $this->campaign->google_ads_campaign_id];
    }

    /**
     * The action payload, which is everything that is not narrative.
     *
     * Keeping the unrecognised keys matters more than naming them: a shape this
     * job does not know about is still worth storing, and dropping it silently
     * is how the original assumption survived.
     *
     * @param  array<string, mixed>  $rec
     * @return array<string, mixed>
     */
    private function recommendationParameters(array $rec): array
    {
        if (! empty($rec['parameters']) && is_array($rec['parameters'])) {
            return $rec['parameters'];
        }

        return collect($rec)
            ->except(['type', 'rationale', 'target_entity', 'parameters'])
            ->all();
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('FetchGoogleAdsPerformanceData failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
