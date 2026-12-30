<?php

namespace App\Jobs;

use App\Notifications\CriticalAgentAlert;
use App\Services\Health\AutomationHealth;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Alert admins once per open automation problem. Never change a campaign. */
class MonitorAgentHealth implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const LAST_CHECK = 'agent-health:last-successful-scan';

    /** Tolerated silence, in hours. Workers have individual campaign deadlines. */
    public const EXPECTED_MAX_GAP_HOURS = [
        'DispatchCampaignSpendSafetyChecks' => 1,
        'CheckGoogleCampaignSpendSafety' => 1,
        'DispatchGoogleCampaignReadinessChecks' => 3,
        'CheckGoogleCampaignReadiness' => 3,
        'DispatchGoogleSearchDeliveryChecks' => 3,
        'CheckGoogleSearchDelivery' => 3,
        'MonitorCampaignStatus' => 3,
        'HourlyBudgetOptimization' => 3,
        'CheckPendingGoogleAdsLinks' => 3,
        'ReconcileStuckDeployments' => 3,
        'DispatchEmailSequences' => 3,
        'RunSelfHealingChecks' => 9,
        'RunPerformanceAnomalyCheck' => 9,
        'RunHealthChecks' => 14,
        'RunStrategicDiagnosis' => 14,
        'OptimizeCampaigns' => 30,
        'AutomatedCampaignMaintenance' => 30,
        'AutoStartABTests' => 30,
        'EvaluateABTests' => 30,
        'ReviewGoogleAdsRecommendations' => 30,
        'VerifyGtmInstallation' => 30,
        'PauseWastefulAdGroups' => 30,
        'MonitorAccountReadiness' => 30,
        'MonitorSupportChatQuality' => 30,
        'RunAudienceIntelligence' => 190,
        'DetectNegativeKeywordConflicts' => 190,
        'DetectKeywordCannibalization' => 190,
        'WeeklyBudgetRebalance' => 190,
        'VerifyConversionTracking' => 190,
    ];

    /** Queue-only schedules without a legacy AgentRun summary. */
    public const TRACE_MAX_GAP_HOURS = [
        'DispatchAgentWork' => 1,
        'DispatchScheduledPosts' => 1,
        'MonitorHubSearch' => 2,
        'ResumeCampaignLaunches' => 1,
        'ReconcileSetupHandovers' => 1,
        'FetchPlatformPerformanceData' => 3,
        'VerifyCompetitiveChanges' => 3,
        'MonitorLaunchEvidence' => 3,
        'DispatchCampaignPolicyViolationChecks' => 3,
        'RetryOfflineConversions' => 3,
        'SyncProductFeeds' => 3,
        'DispatchCrmConversionSyncs' => 9,
        'MaintainKnowledgeHub' => 30,
        'RecordSevenDayReturnConversions' => 30,
        'OpenRouterLowCreditCheck' => 30,
        'PendingAdminDeploymentOverdue' => 30,
        'VerifyLinkedGoogleAdsAccess' => 30,
        'ProcessDailyAdSpendBilling' => 30,
        'SendDailyPerformanceReports' => 30,
        'GetKeywordQualityScores' => 30,
        'DispatchKeywordRankingTracking' => 30,
        'CleanupExpiredSandboxes' => 30,
        'RefreshFacebookTokens' => 30,
        'ArchiveActivityLogs' => 30,
        'EvaluateBiddingStrategyProgression' => 190,
        'ManageDSACampaigns' => 190,
        'ReconcileAdSpend' => 190,
        'DispatchCompetitorIntelligence' => 190,
        'GenerateWeeklyExecutiveReports' => 190,
        'DispatchSearchIndexingChecks' => 190,
        'CleanupTemporaryFiles' => 190,
        'GenerateMonthlyReports' => 792,
        'DispatchBroadMatchKeywordExpansion' => 792,
        'DispatchSeasonalStrategyShift' => 792,
        // Settlement uses a calendar window because traces expire after 90 days.
        'GenerateQuarterlyExecutiveReports' => null,
    ];

    public function handle(): void
    {
        // A scheduler mutex only covers enqueueing. Serialize worker scans too.
        Cache::lock('agent-health:scan', 600)->get(function () {
            $issues = app(AutomationHealth::class)->snapshot()['issues'];
            $this->reconcile($issues);
            Cache::put(self::LAST_CHECK, now()->toIso8601String(), now()->addWeek());
            try {
                ReviewCampaignFindings::enqueueFor($issues);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    private function reconcile(array $issues): void
    {
        $now = now();
        $active = [];
        $messages = [];
        foreach ($issues as $issue) {
            if (! $issue['escalate']) {
                continue;
            }
            $key = AutomationHealth::identity($issue).':'.$issue['incident'];
            $active[$key] = [
                'open_key' => $key, 'job' => $issue['job'], 'campaign_id' => $issue['campaign_id'],
                'reason' => $issue['incident'], 'first_seen_at' => $issue['first_seen_at'] ?? $now, 'last_seen_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ];
            $label = $issue['job'].($issue['scope'] ? ' on '.$issue['scope'] : '');
            if ($issue['incident'] === 'missing_outcome') {
                $messages[$key] = $label.' started over an hour ago without recording an outcome.';

                continue;
            }
            if ($issue['is_stale'] && ! $issue['expected_gap']) {
                $messages[$key] = $label.' missed its scheduled reporting window.';

                continue;
            }
            $messages[$key] = $label.($issue['is_stale']
                ? " has no check within the past {$issue['expected_gap']}h."
                : " has {$issue['unresolved_streak']} consecutive runs with warnings or errors.".($issue['note'] ? ' '.$issue['note'].'.' : ''));
        }

        $new = DB::transaction(function () use ($active, $now) {
            DB::table('agent_health_incidents')->whereNull('closed_at')->whereNotIn('open_key', array_keys($active))
                ->update(['closed_at' => $now, 'updated_at' => $now, 'open_key' => null]);
            if ($active !== []) {
                DB::table('agent_health_incidents')->upsert(array_values($active), ['open_key'], ['last_seen_at', 'updated_at']);
            }

            return DB::table('agent_health_incidents')->whereNull('closed_at')->whereNull('escalated_at')
                ->orderBy('id')->pluck('id', 'open_key');
        });
        if ($new->isEmpty()) {
            return;
        }

        // Use a new identity after recovery. A second incident must not be
        // swallowed by the generic 24-hour critical notification cooldown.
        $problems = $new->keys()->take(25)->map(fn ($key) => $messages[$key])->all();
        CriticalAgentAlert::deliver(
            'agent_health',
            "Automation health · {$new->count()} new issue(s)",
            "Review overdue checks and repeated warnings or errors.\n\n• ".implode("\n• ", $problems),
            ['problems' => $problems, 'dedupe_key' => 'health:'.$new->implode(','),
                'action_url' => route('admin.automation-health'), 'action_label' => 'Review automation health'],
            CriticalAgentAlert::RECIPIENTS_ADMINS
        );
        // Records the escalation attempt through the configured template.
        // If enqueueing throws, the next scan can retry these rows.
        DB::table('agent_health_incidents')->whereIn('id', $new->all())->update(['escalated_at' => $now, 'updated_at' => $now]);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('MonitorAgentHealth failed: '.$e->getMessage());
    }
}
