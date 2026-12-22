<?php

namespace App\Jobs;

use App\Jobs\Concerns\RecordsAgentRun;
use App\Models\Customer;
use App\Services\Agents\CompetitorIntelligenceAgent;
use App\Support\WorkStatus;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * RunCompetitorIntelligence Job
 *
 * Runs the full competitive intelligence pipeline for a customer:
 * 1. Discover competitors via Google Search
 * 2. Scrape and analyze competitor websites
 * 3. Fetch Auction Insights from Google Ads
 * 4. Generate counter-strategies
 */
class RunCompetitorIntelligence implements ShouldQueue
{
    /**
     * A soft-deleted customer/campaign mid-queue means the work is moot —
     * discard quietly instead of filling failed_jobs with ModelNotFound.
     */
    public $deleteWhenMissingModels = true;

    use Dispatchable, InteractsWithQueue, Queueable, RecordsAgentRun, SerializesModels;

    protected Customer $customer;

    public ?int $customerId = null;

    protected bool $fullRefresh;

    /**
     * The number of times the job may be attempted.
     */
    public $tries = 2;

    /**
     * The number of seconds the job can run before timing out.
     */
    public $timeout = 600; // 10 minutes

    /**
     * Create a new job instance.
     *
     * @param  Customer  $customer  The customer to analyze
     * @param  bool  $fullRefresh  Whether to re-analyze all competitors
     */
    public function __construct(Customer $customer, bool $fullRefresh = false, protected ?string $workRunId = null)
    {
        $this->customer = $customer;
        $this->customerId = $customer->id;
        $this->fullRefresh = $fullRefresh;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->customer->hasAdvertising()) {
            WorkStatus::update($this->customer->id, 'competitors', $this->workRunId, 'failed', 'Competitor analysis is unavailable for this workspace.');

            return;
        }

        $started = $this->startRun();
        $scope = 'Customer '.$this->customer->id;
        WorkStatus::update($this->customer->id, 'competitors', $this->workRunId, 'running', 'Discovering and analysing competitors.');
        Log::info('RunCompetitorIntelligence: Starting job', [
            'customer_id' => $this->customer->id,
            'full_refresh' => $this->fullRefresh,
        ]);

        try {
            $results = app(CompetitorIntelligenceAgent::class)->runFullAnalysis($this->customer);
            if (($results['counter_strategy']['status'] ?? null) === 'success') {
                ReviewCompetitiveCampaigns::dispatch($this->customer->id, true);
            }

            WorkStatus::update($this->customer->id, 'competitors', $this->workRunId, empty($results['errors']) ? 'completed' : 'failed', empty($results['errors']) ? 'Competitor analysis is ready.' : 'Some analysis steps failed. Available results are below; retry to complete the analysis.');

            // Update customer with last analysis timestamp
            if (empty($results['errors'])) {
                $this->customer->update(['competitor_analysis_at' => now()]);
            }

            // Log results
            Log::info('RunCompetitorIntelligence: Job complete', [
                'customer_id' => $this->customer->id,
                'competitors_discovered' => $results['discovery']['competitors_saved'] ?? 0,
                'competitors_analyzed' => $results['analysis']['analyzed'] ?? 0,
                'has_counter_strategy' => isset($results['counter_strategy']['strategy']),
                'errors' => $results['errors'],
            ]);

            // Notify user if significant findings
            if ($this->hasSignificantFindings($results)) {
                $this->notifyUser($results);
            }

            $saved = $results['discovery']['competitors_saved'] ?? 0;
            $analysed = $results['analysis']['analyzed'] ?? 0;
            $strategy = $results['counter_strategy']['status'] ?? 'skipped';
            $warnings = $results['discovery']['warnings'] ?? [];
            $failed = [];
            foreach (['discovery', 'analysis', 'auction_insights'] as $stage) {
                if (isset($results[$stage]['error']) || ! empty($results[$stage]['errors'])
                    || ($stage !== 'auction_insights' && ! isset($results[$stage]))) {
                    $failed[] = $stage;
                }
            }
            if ($strategy === 'error') {
                $failed[] = 'counter_strategy';
            }
            $reason = $results['errors'] ? (($failed[0] ?? 'competitor_research').'_failed') : ($warnings[0] ?? null);
            $this->finishRun($started, actions: $saved + $analysed + (int) ($strategy === 'success'),
                errors: count($results['errors']), warnings: count($warnings), scope: $scope,
                note: $reason, details: [
                    'customer_id' => $this->customer->id, 'reason' => $reason,
                    'source' => $results['discovery']['discovery_methods'] ?? [],
                    'issue_code' => $warnings, 'stage' => $failed,
                    'result' => [
                        ['operation' => 'competitors_saved', 'count' => $saved],
                        ['operation' => 'competitors_analysed', 'count' => $analysed],
                        ['operation' => 'counter_strategy', 'status' => $strategy],
                    ],
                ]);
        } catch (\Throwable $e) {
            $this->finishRun($started, errors: 1, scope: $scope, note: 'competitor_research_failed',
                details: ['customer_id' => $this->customer->id, 'reason' => 'competitor_research_failed', 'exception' => get_class($e)]);
            Log::error('RunCompetitorIntelligence: Job failed', [
                'customer_id' => $this->customer->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    /**
     * Check if there are significant findings to report.
     */
    protected function hasSignificantFindings(array $results): bool
    {
        // New competitors found
        if (($results['discovery']['competitors_saved'] ?? 0) >= 3) {
            return true;
        }

        // Counter-strategy generated
        if (isset($results['counter_strategy']['strategy'])) {
            return true;
        }

        // Competitors with high impression share discovered
        $auctionCompetitors = $results['auction_insights']['competitors_found'] ?? [];
        if (count($auctionCompetitors) > 0) {
            return true;
        }

        return false;
    }

    /**
     * Notify user of competitive intelligence findings.
     */
    protected function notifyUser(array $results): void
    {
        // Get the primary user for this customer
        $user = $this->customer->users()->first();

        if (! $user) {
            return;
        }

        // Build notification summary
        $summary = [];

        if ($results['discovery']['competitors_saved'] ?? 0 > 0) {
            $summary[] = "{$results['discovery']['competitors_saved']} new competitors discovered";
        }

        if ($results['analysis']['analyzed'] ?? 0 > 0) {
            $summary[] = "{$results['analysis']['analyzed']} competitors analyzed";
        }

        if (isset($results['counter_strategy']['strategy'])) {
            $summary[] = 'New counter-strategy generated';
        }

        if (! empty($summary)) {
            try {
                // Notify all users on the account, not just the first.
                foreach ($this->customer->users as $u) {
                    $u->notify(new \App\Notifications\CompetitorIntelligenceComplete($this->customer, $summary));
                }
            } catch (\Throwable $e) {
                report($e);
                Log::warning('RunCompetitorIntelligence: Failed to send notification', [
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('RunCompetitorIntelligence: Notified user', [
            'user_id' => $user->id,
            'summary' => $summary,
        ]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        WorkStatus::update($this->customer->id, 'competitors', $this->workRunId, 'failed', 'Competitor analysis could not finish. Please retry.');
        Log::error('RunCompetitorIntelligence failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
