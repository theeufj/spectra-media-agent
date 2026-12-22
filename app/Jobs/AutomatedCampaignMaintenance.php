<?php

namespace App\Jobs;

use App\Enums\CampaignStatus;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Notifications\MaintenanceSummaryNotification;
use App\Services\Agents\AdExtensionAgent;
use App\Services\Agents\AudienceIntelligenceAgent;
use App\Services\Agents\BidAdjustmentAgent;
use App\Services\Agents\BudgetIntelligenceAgent;
use App\Services\Agents\CreativeIntelligenceAgent;
use App\Services\Agents\FacebookAdRelevanceDiagnosticsAgent;
use App\Services\Agents\FacebookLearningPhaseAgent;
use App\Services\Agents\LinkedInCampaignOptimizationAgent;
use App\Services\Agents\QualityScoreImprovementAgent;
use App\Services\Agents\SearchTermMiningAgent;
use App\Services\Agents\SelfHealingAgent;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Support\ConfirmedBudgetChanges;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AutomatedCampaignMaintenance implements ShouldQueue
{
    use \App\Jobs\Concerns\RecordsAgentRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    /**
     * The campaigns the recurring agents are allowed to touch. One-time
     * setup customers bought a build, not management; a revoked BYO link
     * means we CAN'T manage. Either way the agents stay away. Public and
     * static so the guarantee is testable as the exact query the job runs.
     * (Conditions inline rather than model scopes: larastan can't type a
     * whereHas closure against the relation's model.)
     *
     * @return \Illuminate\Database\Eloquent\Builder<Campaign>
     */
    public static function eligibleCampaigns()
    {
        return Campaign::with('customer')
            ->whereHas('customer', fn ($q) => $q->where('advertising_enabled', true)->where('service_type', '!=', 'setup_only')
                ->where(fn ($qq) => $qq->whereNull('google_ads_link_status')
                    ->orWhere('google_ads_link_status', '!=', 'revoked')))
            ->whereNotIn('status', [CampaignStatus::Paused, CampaignStatus::Completed, CampaignStatus::Ended])
            ->serving()
            ->where(fn ($q) => $q->whereNotNull('google_ads_campaign_id')
                ->orWhereNotNull('facebook_ads_campaign_id')
                ->orWhereNotNull('microsoft_ads_campaign_id')
                ->orWhereNotNull('linkedin_campaign_id'));
    }

    public function handle(
        SelfHealingAgent $selfHealingAgent,
        SearchTermMiningAgent $searchTermAgent,
        BudgetIntelligenceAgent $budgetAgent,
        CreativeIntelligenceAgent $creativeAgent,
        AdExtensionAgent $extensionAgent,
        BidAdjustmentAgent $bidAgent,
        QualityScoreImprovementAgent $qsAgent,
        FacebookLearningPhaseAgent $fbLearningAgent,
        FacebookAdRelevanceDiagnosticsAgent $fbRelevanceAgent,
        LinkedInCampaignOptimizationAgent $linkedInAgent,
        AudienceIntelligenceAgent $audienceAgent
    ): void {
        Log::info('AutomatedCampaignMaintenance: Starting daily maintenance run');
        $runStart = $this->startRun();

        // Per-customer digest: customer_id → [campaign_name => changes]
        $customerDigests = [];

        // Get all active campaigns (Google, Facebook, Microsoft, and LinkedIn)
        $campaigns = self::eligibleCampaigns()->get();

        $summary = [
            'campaigns_processed' => 0,
            'google_campaigns' => 0,
            'facebook_campaigns' => 0,
            'microsoft_campaigns' => 0,
            'linkedin_campaigns' => 0,
            'healing_actions' => 0,
            'healing_warnings' => 0,
            'keywords_added' => 0,
            'negatives_added' => 0,
            'budget_adjustments' => 0,
            'bid_adjustments' => 0,
            'creative_adjustments' => 0,
            'ad_strength_repairs' => 0,
            'ad_strength_unresolved' => 0,
            'errors' => 0,
            'read_only_campaigns' => 0,
            'budget_failures' => [],
        ];

        foreach ($campaigns as $campaign) {
            // Skip if another worker is already processing this campaign
            $lock = Cache::lock("maintenance:campaign:{$campaign->id}", 3600);
            if (! $lock->get()) {
                Log::info("AutomatedCampaignMaintenance: Campaign {$campaign->id} already being processed, skipping");

                continue;
            }

            app(\App\Services\Observatory\AgentTrace::class)->target($campaign);
            try {
                $campaign->refresh();
                if (in_array($campaign->status, [CampaignStatus::Paused, CampaignStatus::Completed, CampaignStatus::Ended], true)
                    || $campaign->hasPassedEndDate()) {
                    $summary['read_only_campaigns']++;

                    continue;
                }

                Log::info('AutomatedCampaignMaintenance: Processing campaign', [
                    'campaign_id' => $campaign->id,
                    'name' => $campaign->name,
                    'has_google' => ! empty($campaign->google_ads_campaign_id),
                    'has_facebook' => ! empty($campaign->facebook_ads_campaign_id),
                    'has_microsoft' => ! empty($campaign->microsoft_ads_campaign_id),
                    'has_linkedin' => ! empty($campaign->linkedin_campaign_id),
                ]);

                if (CampaignSpendGuardrails::automaticChangesSuspended($campaign)) {
                    $reason = 'Automatic campaign changes are suspended during a bounded restart trial or spending hold; status and spend safety monitoring continue.';
                    $campaign->update(['last_maintenance_at' => now(),
                        'last_maintenance_results' => ['mutations_suspended' => true, 'reason' => $reason, 'observed_at' => now()->toIso8601String()]]);
                    AgentActivity::record('maintenance', 'automatic_changes_suspended', $reason, $campaign->customer_id, $campaign->id);
                    $summary['campaigns_processed']++;
                    $summary['read_only_campaigns']++;

                    continue;
                }

                // Track platform
                if ($campaign->google_ads_campaign_id) {
                    $summary['google_campaigns']++;
                }
                if ($campaign->facebook_ads_campaign_id) {
                    $summary['facebook_campaigns']++;
                }
                if ($campaign->microsoft_ads_campaign_id) {
                    $summary['microsoft_campaigns']++;
                }
                if ($campaign->linkedin_campaign_id) {
                    $summary['linkedin_campaigns']++;
                }

                // 1. Run Self-Healing Agent (supports multiple platforms)
                $healingResults = $selfHealingAgent->heal($campaign);
                $repairs = SelfHealingAgent::verifiedRepairs($healingResults);
                $summary['healing_actions'] += count($repairs);
                $summary['healing_warnings'] += count($healingResults['warnings'] ?? []);
                $summary['errors'] += count($healingResults['errors'] ?? []);

                // 1b. Facebook learning phase management (before any other Facebook mutations)
                if ($campaign->facebook_ads_campaign_id) {
                    $fbLearningAgent->analyze($campaign);
                }

                // 1c. Facebook Ad Relevance Diagnostics (Facebook equivalent of QS improvement)
                if ($campaign->facebook_ads_campaign_id && ! FacebookLearningPhaseAgent::isOnHold($campaign)) {
                    $fbRelevanceAgent->analyze($campaign);
                }

                // 1d. LinkedIn campaign optimization (frequency fatigue, message ad open rates, CPL benchmarks)
                if ($campaign->linkedin_campaign_id) {
                    $linkedin = $linkedInAgent->analyze($campaign);
                    $summary['errors'] += count($linkedin['errors'] ?? []);
                }

                // 2. Run Search Term Mining (only for Google Search and Microsoft Search campaigns)
                $miningResults = ['keywords_added' => [], 'negatives_added' => [], 'errors' => []];
                if ($campaign->google_ads_campaign_id || $campaign->microsoft_ads_campaign_id) {
                    $miningResults = $searchTermAgent->mine($campaign);
                    $summary['keywords_added'] += count($miningResults['keywords_added'] ?? []);
                    $summary['negatives_added'] += count($miningResults['negatives_added'] ?? []);
                    $summary['errors'] += count($miningResults['errors'] ?? []);
                }

                // 2b. Negate underperforming keywords (Google only — stagger to avoid API rate limits)
                if ($campaign->google_ads_campaign_id) {
                    FindUnderperformingKeywords::dispatch($campaign->id)
                        ->delay(now()->addSeconds($summary['campaigns_processed'] * 5));
                }

                // 2c. Ad extension coverage + rotation (Google only)
                if ($campaign->google_ads_campaign_id) {
                    $extensionResults = $extensionAgent->manage($campaign);
                    $summary['creative_adjustments'] += count($extensionResults['created'] ?? []) + count($extensionResults['rotated'] ?? []);
                    $summary['errors'] += count($extensionResults['errors'] ?? []);
                    $summary['healing_warnings'] += count($extensionResults['unresolved'] ?? []);
                }

                // 2d. Bid adjustments by device and daypart (Google only)
                if ($campaign->google_ads_campaign_id) {
                    $bidResults = $bidAgent->optimize($campaign);
                    $summary['bid_adjustments'] += count($bidResults['adjustments'] ?? []);
                    $summary['errors'] += count($bidResults['errors'] ?? []);
                }

                // 2e. Quality Score improvement — diagnose and act on low-QS keywords (Google only)
                if ($campaign->google_ads_campaign_id) {
                    $qsResults = $qsAgent->improve($campaign);
                    $summary['keywords_added'] += count($qsResults['actions'] ?? []);
                }

                $strengthResults = ['actions' => [], 'errors' => [], 'unresolved' => []];
                // 2f. RSA Ad Strength optimizer — push POOR/AVERAGE ads toward EXCELLENT (Google only)
                if ($campaign->google_ads_campaign_id) {
                    $strengthResults = $qsAgent->checkAdStrength($campaign);
                    $summary['ad_strength_repairs'] += count($strengthResults['actions'] ?? []);
                    $summary['ad_strength_unresolved'] += count($strengthResults['unresolved'] ?? []);
                    $summary['errors'] += count($strengthResults['errors'] ?? []);
                }

                // 2g. Broad match expansion — add BROAD variants of PHRASE/EXACT keywords
                //     that have ≥3 clicks but no broad version yet (rate-limited to once/30d)
                if ($campaign->google_ads_campaign_id) {
                    ExpandBroadMatchKeywords::dispatch($campaign)
                        ->delay(now()->addSeconds($summary['campaigns_processed'] * 10));
                }

                // 3. Run Budget Intelligence
                $budgetResults = $budgetAgent->optimize($campaign);
                $budgetChanges = ConfirmedBudgetChanges::from($budgetResults['adjustments'] ?? []);
                $summary['budget_adjustments'] += count($budgetChanges);
                $budgetErrors = $budgetResults['errors'] ?? [];
                $summary['errors'] += count($budgetErrors);
                if ($budgetErrors !== []) {
                    $summary['budget_failures'][$campaign->id] = $budgetErrors;
                }

                // 4. Run Creative Intelligence
                $creativeResults = $creativeAgent->analyze($campaign);
                $summary['errors'] += count($creativeResults['errors'] ?? []);
                $summary['creative_adjustments'] += count($creativeResults['recommendations'] ?? []);
                // If it generated variations, that's an action
                $summary['creative_adjustments'] += count($creativeResults['new_variations']['headlines'] ?? []);
                $summary['creative_adjustments'] += count($creativeResults['new_variations']['descriptions'] ?? []);

                $summary['campaigns_processed']++;

                // Accumulate per-customer digest
                $customerId = $campaign->customer_id;
                $healed = count($repairs);
                $kwAdded = count($miningResults['keywords_added'] ?? []);
                $negAdded = count($miningResults['negatives_added'] ?? []);
                $budgetAdj = count($budgetChanges);
                $creative = count($creativeResults['recommendations'] ?? [])
                            + count($creativeResults['new_variations']['headlines'] ?? [])
                            + count($creativeResults['new_variations']['descriptions'] ?? []);

                $customerDigests[$customerId][$campaign->name] = [
                    'total_changes' => $healed + $kwAdded + $negAdded + $budgetAdj + $creative,
                    'healed' => $healed ?: null,
                    'keywords_added' => $kwAdded ?: null,
                    'negatives_added' => $negAdded ?: null,
                    'budget_adjustments' => $budgetAdj ?: null,
                    'budget_changes' => $budgetChanges,
                    'creative_adjustments' => $creative ?: null,
                ];

                // Store maintenance results on the campaign
                $campaign->update([
                    'last_maintenance_at' => now(),
                    'last_maintenance_results' => [
                        'healing' => $healingResults,
                        'mining' => $miningResults,
                        'budget' => $budgetResults,
                        'creative' => $creativeResults,
                        'ad_strength' => $strengthResults,
                        'extensions' => $extensionResults ?? [],
                    ],
                ]);

                // Log agent activities for user visibility
                $healingActionCount = count($repairs);
                $keywordsAdded = count($miningResults['keywords_added'] ?? []);
                $negativesAdded = count($miningResults['negatives_added'] ?? []);
                $budgetChangeCount = count($budgetChanges);
                $creativeGenCount = count($creativeResults['new_variations']['headlines'] ?? []) + count($creativeResults['new_variations']['descriptions'] ?? []);

                if ($healingActionCount > 0) {
                    AgentActivity::record('maintenance', 'self_healed', "Verified {$healingActionCount} platform change(s) in \"{$campaign->name}\"", $campaign->customer_id, $campaign->id, ['actions' => $repairs]);
                }
                if ($keywordsAdded > 0 || $negativesAdded > 0) {
                    AgentActivity::record('keyword', 'mined_search_terms', "Added {$keywordsAdded} keyword(s) and {$negativesAdded} negative(s) for \"{$campaign->name}\"", $campaign->customer_id, $campaign->id);
                }
                if ($budgetChangeCount > 0) {
                    AgentActivity::record('budget', 'adjusted_budget', "Made {$budgetChangeCount} budget adjustment(s) for \"{$campaign->name}\"", $campaign->customer_id, $campaign->id, ['adjustments' => $budgetChanges]);
                }
                if ($creativeGenCount > 0) {
                    AgentActivity::record('creative', 'creative_optimized', "Generated {$creativeGenCount} new ad variations based on performance data for \"{$campaign->name}\"", $campaign->customer_id, $campaign->id);
                }

            } catch (\Throwable $e) {
                // Surface in the admin exception dashboard; the batch continues.
                report($e);
                $summary['errors']++;
                Log::error('AutomatedCampaignMaintenance: Failed to process campaign', [
                    'campaign_id' => $campaign->id,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                app(\App\Services\Observatory\AgentTrace::class)->target(null);
                $lock->release();
            }
        }

        Log::info('AutomatedCampaignMaintenance: Completed daily maintenance', $summary);

        // Per-customer post-processing: cross-platform reallocation check + summary email
        foreach ($customerDigests as $customerId => $campaignChanges) {
            $customer = \App\Models\Customer::managed()->find($customerId);
            if (! $customer) {
                continue;
            }

            // Ensure conversion tracking is set up (dispatches once; job self-skips if already done)
            if (! $customer->conversion_action_id) {
                SetupConversionTracking::dispatch($customer);
            }

            // Check cross-platform budget reallocation opportunity (Google vs Facebook)
            try {
                $budgetAgent->checkCrossPlatformReallocation($customer);
            } catch (\Throwable $e) {
                // Surface in the admin exception dashboard; the batch continues.
                report($e);
                Log::warning("AutomatedCampaignMaintenance: Cross-platform reallocation check failed for customer {$customerId}: ".$e->getMessage());
            }

            // Facebook audience refresh cycle (stale lookalikes + frequency expansion)
            try {
                $audienceAgent->refreshFacebookAudiences($customer);
            } catch (\Throwable $e) {
                // Surface in the admin exception dashboard; the batch continues.
                report($e);
                Log::warning("AutomatedCampaignMaintenance: Audience refresh failed for customer {$customerId}: ".$e->getMessage());
            }

            $processed = count($campaignChanges);
            if (array_sum(array_column($campaignChanges, 'total_changes')) > 0) {
                // Notify all users on the account, not just the first.
                foreach ($customer->users as $user) {
                    $user->notify(new MaintenanceSummaryNotification($customer, $campaignChanges, $processed));
                }
            }
        }

        $totalActions = ($summary['healing_actions'] ?? 0) + ($summary['keywords_added'] ?? 0)
            + ($summary['negatives_added'] ?? 0) + ($summary['creative_adjustments'] ?? 0)
            + ($summary['budget_adjustments'] ?? 0) + $summary['bid_adjustments'] + $summary['ad_strength_repairs'];
        $this->finishRun($runStart,
            actions: $totalActions,
            errors: $summary['errors'] ?? 0,
            warnings: ($summary['healing_warnings'] ?? 0) + $summary['ad_strength_unresolved'],
            scope: ($summary['campaigns_processed'] ?? 0).' campaigns',
            details: $summary
        );
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('AutomatedCampaignMaintenance failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
        $this->recordRunFailure($exception);
    }
}
