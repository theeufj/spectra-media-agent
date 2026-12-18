<?php

namespace App\Jobs;

use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Recommendation;
use App\Services\Agents\CampaignOptimizationAgent;
use App\Services\Agents\FacebookAdRelevanceDiagnosticsAgent;
use App\Services\Agents\LinkedInCampaignOptimizationAgent;
use App\Services\Agents\MicrosoftAdsCampaignOptimizationAgent;
use App\Services\Agents\Optimization\RecommendationScorer;
use App\Services\Campaigns\CampaignResourceInventory;
use App\Services\Observatory\AgentTrace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class OptimizeCampaigns implements ShouldQueue
{
    use \App\Jobs\Concerns\RecordsAgentRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Execute the job.
     */
    public function handle(CampaignOptimizationAgent $optimizationAgent, FacebookAdRelevanceDiagnosticsAgent $fbDiagnostics): void
    {
        $runStart = $this->startRun();
        $totalApplied = 0;
        $errors = 0;
        $unverified = 0;
        $noData = 0;
        $trace = app(AgentTrace::class);
        $runDay = now()->startOfDay();

        // Campaigns the platform reports as actually delivering. Campaign::withServingChannel()
        // owns that list: LIMITED counts alongside ELIGIBLE and LEARNING, and these
        // queries used to spell out ['ELIGIBLE', 'LEARNING'] by hand and drop it —
        // so a campaign limited by its budget was skipped by the budget optimiser.
        $campaigns = Campaign::withServingChannel()
            ->withDeployedPlatforms()
            ->where(function ($query) use ($runDay) {
                $query->whereNull('last_optimized_at')
                    ->orWhere('last_optimized_at', '<', $runDay);
            })
            ->with('customer.plan', 'strategies')
            ->get();

        // Filter by plan-aware optimization frequency:
        // Free / Starter → weekly, Growth / Agency → once per calendar day.
        // A rolling 24-hour cutoff skips a nightly run whenever yesterday's
        // analysis finished seconds later than today's job starts.
        $campaigns = $campaigns->filter(function (Campaign $campaign) use ($runDay) {
            if (is_null($campaign->last_optimized_at)) {
                return true; // never optimized — always run
            }

            // How often an account is re-optimised is a property of its plan,
            // not of whichever of its people the query happened to return.
            $slug = $campaign->customer?->resolvePlan()->slug ?? 'free';

            $days = in_array($slug, ['growth', 'agency'], true) ? 1 : 7;
            $cutoff = $runDay->copy()->subDays($days);

            return $campaign->last_optimized_at->copy()->startOfDay()->lessThanOrEqualTo($cutoff);
        });

        foreach ($campaigns as $campaign) {
            app(\App\Services\Observatory\AgentTrace::class)->target($campaign);
            try {
                Log::info("Starting optimization for campaign {$campaign->id} ({$campaign->name})");

                $initialErrors = $errors;
                $parent = $campaign;
                $entries = CampaignResourceInventory::entries($parent);
                $analysis = [];
                foreach ($entries ?: [null] as $entry) {
                    try {
                        $campaign = $entry ? CampaignResourceInventory::view($parent, $entry) : $parent;
                        $platform = $entry['platform'] ?? match (true) {
                            (bool) $campaign->google_ads_campaign_id => 'google',
                            (bool) $campaign->facebook_ads_campaign_id => 'facebook',
                            (bool) $campaign->microsoft_ads_campaign_id => 'microsoft',
                            default => 'linkedin',
                        };
                        $resource = $entry['resource_id'] ?? $campaign->microsoft_ads_campaign_id ?? $campaign->linkedin_campaign_id;
                        $recommendations = $optimizationAgent->analyze($campaign);
                        if (! $recommendations) {
                            $noData++;
                            $trace->step('optimization_analysis', 'skipped', ['platform' => $platform, 'resource_id' => $resource, 'reason' => 'no_performance_data'], $campaign->id);
                        }

                        $appliedCount = 0;
                        $pendingCount = 0;
                        $advisoryCount = 0;

                        if ($recommendations) {
                            // Clear old pending recommendations for this campaign
                            if (count($entries) <= 1) {
                                Recommendation::where('campaign_id', $campaign->id)
                                    ->where('status', 'pending')
                                    ->whereNull('source')->where('requires_approval', false)
                                    ->delete();
                            }

                            $categorized = $recommendations['categorized'] ?? [];
                            $autoApply = $categorized['auto_apply'] ?? [];
                            $needsReview = array_merge(
                                $categorized['recommended'] ?? [],
                                $categorized['review_required'] ?? []
                            );

                            $target = $entry ? ['external_campaign_id' => $entry['resource_id'], 'strategy_id' => $entry['strategy_id'], 'account_id' => $entry['account_id']] : [];
                            if ($entry !== null && $entry['strategy_id'] === null) {
                                // Ambiguous historical ownership permits reporting only.
                                $needsReview = array_merge($needsReview, $autoApply);
                                $autoApply = [];
                            }
                            foreach ($needsReview as &$idea) {
                                $idea['target_entity'] = $target + (array) ($idea['target_entity'] ?? $idea['target'] ?? []);
                            }
                            unset($idea);

                            // Auto-apply high-confidence recommendations immediately
                            foreach ($autoApply as $rec) {
                                if (count($entries) > 1 && ($rec['source'] ?? null) === 'competitor') {
                                    $rec['target_entity'] = $target + (array) ($rec['target_entity'] ?? $rec['target'] ?? []);
                                    $needsReview[] = $rec;

                                    continue;
                                }
                                if (count($entries) <= 1 && ($rec['source'] ?? null) === 'competitor') {
                                    app(\App\Services\Competition\CompetitiveRecommendationService::class)->record($campaign, $rec, true);

                                    continue;
                                }
                                $rec['target_entity'] = $target + (array) ($rec['target_entity'] ?? $rec['target'] ?? []);
                                $type = RecommendationScorer::canonicalType($rec['type'] ?? '');
                                $previous = Recommendation::where('campaign_id', $campaign->id)->where('platform', $platform)
                                    ->where('status', 'pending_verification')->get()
                                    ->first(fn ($row) => RecommendationScorer::canonicalType($row->type) === $type
                                        && ($row->target_entity['external_campaign_id'] ?? null) === ($target['external_campaign_id'] ?? null));
                                if ($previous) {
                                    // Read-only reconciliation owns an uncertain receipt. Do not submit another change on retry.
                                    $unverified++;
                                    $trace->step('optimization_decision', 'blocked', ['action' => $type, 'platform' => $platform,
                                        'resource_id' => $resource, 'recommendation_id' => $previous->id, 'reason' => 'awaiting_platform_readback'], $campaign->id);

                                    continue;
                                }
                                $result = $optimizationAgent->applyRecommendation($campaign, $rec);
                                $verified = ! empty($result['applied']) && ! empty($result['verified_at']);
                                if (! empty($result['applied']) && ! $verified) {
                                    $result = array_replace($result, ['applied' => false, 'pending_verification' => true]);
                                }

                                $record = Recommendation::create([
                                    'campaign_id' => $campaign->id,
                                    'type' => $rec['type'] ?? 'general',
                                    'target_entity' => $rec['target_entity'] ?? $rec['target'] ?? null,
                                    'parameters' => $rec['parameters'] ?? $rec['params'] ?? null,
                                    'rationale' => $rec['rationale'] ?? $rec['reason'] ?? $rec['description'] ?? null,
                                    'status' => match (true) {
                                        $verified => 'applied',
                                        ! empty($result['requires_review']) => 'pending',
                                        ! empty($result['pending_verification']) => 'pending_verification',
                                        default => 'failed',
                                    },
                                    'requires_approval' => (bool) ($result['requires_review'] ?? false),
                                    'applied_at' => $verified ? now() : null, 'verified_at' => $verified ? now() : null,
                                    'platform' => $platform,
                                    'payload' => $rec,
                                    'execution' => ['result' => $result, 'google_configuration' => $recommendations['google_configuration'] ?? null],
                                ]);

                                if ($verified) {
                                    $appliedCount++;
                                    $totalApplied++;
                                } elseif ($record->status === 'pending_verification') {
                                    $unverified++;
                                } elseif ($record->status === 'failed') {
                                    $errors++;
                                } else {
                                    $pendingCount++;
                                }
                                $trace->step('optimization_decision', $record->status, [
                                    'platform' => $platform, 'resource_id' => $resource, 'recommendation_id' => $record->id, 'action' => $type,
                                    'confidence' => $rec['confidence_score'] ?? null, 'verified' => $verified, 'reason' => $result['message'] ?? null,
                                ], $campaign->id);
                            }

                            // Competitor recommendations have an approval + platform
                            // verification path. Other lower-confidence ideas are
                            // advisory only; the War Room must not promise that its
                            // Approve button can apply them.
                            foreach ($needsReview as $rec) {
                                if (count($entries) <= 1 && ($rec['source'] ?? null) === 'competitor') {
                                    $record = app(\App\Services\Competition\CompetitiveRecommendationService::class)->record($campaign, $rec);
                                    $pendingCount += (int) $record->wasRecentlyCreated;

                                    continue;
                                }
                                /*
                                 * Not the same suggestion twice.
                                 *
                                 * This runs nightly and re-derives its recommendations
                                 * from the same performance data, so a campaign nobody
                                 * has triaged for a fortnight collected fourteen copies
                                 * of the same advice. The list a human is meant to make
                                 * decisions from became the list they scroll past.
                                 */
                                $type = $rec['type'] ?? 'general';
                                $target = $rec['target_entity'] ?? $rec['target'] ?? null;

                                if (Recommendation::alreadyPending($campaign->id, $type, is_array($target) ? $target : null)) {
                                    continue;
                                }

                                Recommendation::create([
                                    'campaign_id' => $campaign->id,
                                    'type' => $rec['type'] ?? 'general',
                                    'target_entity' => $rec['target_entity'] ?? $rec['target'] ?? null,
                                    'parameters' => $rec['parameters'] ?? $rec['params'] ?? null,
                                    'rationale' => $rec['rationale'] ?? $rec['reason'] ?? $rec['description'] ?? null,
                                    'status' => 'pending',
                                    'requires_approval' => false,
                                    'platform' => $platform,
                                    'payload' => $rec,
                                    'execution' => ['google_configuration' => $recommendations['google_configuration'] ?? null],
                                ]);
                                $advisoryCount++;
                            }

                            $analysis[$entry ? $entry['platform'].'/'.$entry['resource_id'] : $platform] = $recommendations;

                            AgentActivity::record(
                                'optimization',
                                'analyzed_campaign',
                                "Optimised \"{$campaign->name}\": {$appliedCount} changes applied automatically, {$pendingCount} queued for approval, {$advisoryCount} advisory ideas",
                                $campaign->customer_id,
                                $campaign->id,
                                ['auto_applied' => $appliedCount, 'pending_review' => $pendingCount, 'advisory' => $advisoryCount]
                            );
                        }

                        Log::info("Optimization complete for campaign {$campaign->id}", [
                            'auto_applied' => $appliedCount,
                            'pending_review' => $pendingCount,
                            'had_data' => $recommendations !== null,
                        ]);

                        // Run Facebook ad relevance diagnostics for Facebook campaigns
                        if ($campaign->facebook_ads_campaign_id) {
                            try {
                                $fbDiagnostics->analyze($campaign);
                            } catch (\Throwable $e) {
                                // Surface in the admin exception dashboard; the batch continues.
                                report($e);
                                $errors++;
                                Log::warning("FacebookAdRelevanceDiagnosticsAgent failed for campaign {$campaign->id}: ".$e->getMessage());
                            }
                        }

                        // LinkedIn-specific optimization
                        if ($campaign->linkedin_campaign_id) {
                            try {
                                $diagnostics = (new LinkedInCampaignOptimizationAgent)->analyze($campaign);
                                $errors += count($diagnostics['errors'] ?? []);
                            } catch (\Throwable $e) {
                                // Surface in the admin exception dashboard; the batch continues.
                                report($e);
                                $errors++;
                                Log::warning("LinkedInCampaignOptimizationAgent failed for campaign {$campaign->id}: ".$e->getMessage());
                            }
                        }

                        // Microsoft Ads-specific optimization
                        if ($campaign->microsoft_ads_campaign_id) {
                            try {
                                (new MicrosoftAdsCampaignOptimizationAgent)->analyze($campaign);
                            } catch (\Throwable $e) {
                                // Surface in the admin exception dashboard; the batch continues.
                                report($e);
                                $errors++;
                                Log::warning("MicrosoftAdsCampaignOptimizationAgent failed for campaign {$campaign->id}: ".$e->getMessage());
                            }
                        }

                    } catch (\Throwable $failure) {
                        report($failure);
                        $errors++;
                        $trace->step('optimization_analysis', 'failed', ['resource_id' => $entry['resource_id'] ?? null,
                            'error_type' => class_basename($failure)], $parent->id);
                        Log::warning('Campaign resource optimization failed', [
                            'campaign_id' => $parent->id, 'resource' => $entry['resource_id'] ?? null,
                        ]);
                    }
                }
                // Missing data is expected. A failed analysis or rejected change must not
                // postpone the next attempt for another entire plan cycle.
                $changes = $initialErrors === $errors ? ['last_optimized_at' => now()] : [];
                if ($analysis) {
                    $changes['latest_optimization_analysis'] = count($entries) > 1 ? ['resources' => $analysis] : reset($analysis);
                }
                if ($changes) {
                    $parent->update($changes);
                }
                if (count($entries) > 1 && $analysis) {
                    $optimizationAgent->cacheResourceAnalyses($parent->id, $analysis);
                }
            } catch (\Throwable $e) {
                // Surface in the admin exception dashboard; the batch continues.
                report($e);
                $errors++;
                Log::error("Failed to optimize campaign {$campaign->id}: ".$e->getMessage(), [
                    'campaign_id' => $campaign->id,
                    'exception' => get_class($e),
                ]);
                // Continue to next campaign — don't let one failure block others
            } finally {
                app(\App\Services\Observatory\AgentTrace::class)->target(null);
            }
        }

        $this->finishRun($runStart, actions: $totalApplied, errors: $errors, warnings: $unverified, scope: $campaigns->count().' campaigns',
            details: ['verified' => $totalApplied, 'pending' => $unverified, 'skipped' => $noData]);
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('OptimizeCampaigns failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
        $this->recordRunFailure($exception);
    }
}
