<?php

use App\Jobs\AutomatedCampaignMaintenance;
use App\Jobs\AutoStartABTests;
use App\Jobs\CheckPendingGoogleAdsLinks;
use App\Jobs\DetectKeywordCannibalization;
use App\Jobs\DetectNegativeKeywordConflicts;
use App\Jobs\HourlyBudgetOptimization;
use App\Jobs\MonitorCampaignStatus;
use App\Jobs\OptimizeCampaigns;
use App\Jobs\ProcessDailyAdSpendBilling;
use App\Jobs\ReconcileStuckDeployments;
use App\Jobs\ReviewGoogleAdsRecommendations;
use App\Jobs\RunHealthChecks;
use App\Jobs\RunPerformanceAnomalyCheck;
use App\Jobs\RunSelfHealingChecks;
use App\Jobs\RunStrategicDiagnosis;
use App\Jobs\Scheduled;
use App\Jobs\SendDailyPerformanceReports;
use App\Jobs\VerifyGtmInstallation;
use App\Models\Campaign;
use App\Models\User;
use App\Notifications\ScheduledJobFailed;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/**
 * Notify admin users when a critical scheduled job fails.
 */
if (! function_exists('notifyAdminOnFailure')) {
    function notifyAdminOnFailure(string $jobName): \Closure
    {
        return function () use ($jobName) {
            $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get();
            foreach ($admins as $admin) {
                $admin->notify(new ScheduledJobFailed($jobName, 'Scheduled execution failed'));
            }
        };
    }
}

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ============================================================
// BILLING REPORTING
// ============================================================

// Ad spend billing report - daily summary for accounting
Schedule::command('billing:report-ad-spend')->daily()->withoutOverlapping();

// Fire seven_day_return conversion for users who signed up via Google Ad exactly 7 days ago
Schedule::job(new Scheduled\RecordSevenDayReturnConversions)->name('record-seven-day-return-conversions')->dailyAt('10:00')->withoutOverlapping();

// ============================================================
// HEALTH & MONITORING
// ============================================================

// Campaign status monitoring - checks if campaigns are approved/live
Schedule::job(new MonitorCampaignStatus)->hourly()->withoutOverlapping();

// Google sends no webhook when a manager link is accepted, so the only way to
// notice is to ask. Hourly: a customer who has just approved access should not
// wait a day to be onboarded.
Schedule::job(new CheckPendingGoogleAdsLinks)->hourly()->withoutOverlapping();

// Checks whether customers actually installed their GTM snippet. Provisioning a
// container is the half we control; installing it is the half they do, and until
// then no conversion is recorded at all.
Schedule::job(new VerifyGtmInstallation)->dailyAt('05:15')->withoutOverlapping();

// Rescues strategies stranded in 'deploying' by a worker that died mid-run.
// Nothing else reconciles that state, so it is terminal without this.
Schedule::job(new ReconcileStuckDeployments)->hourly()->withoutOverlapping();

Schedule::job(new \App\Jobs\ResumeCampaignLaunches)->everyFiveMinutes()->withoutOverlapping();

// Turns on campaigns that legitimately deployed paused. This command existed but
// was never scheduled, so a paused deploy stayed paused until someone ran it by
// hand: the customer was mailed "deployment completed" for ads that never served.
// It only touches strategies settled past VerifyDeployment's window and skips any
// campaign Spectra stood down on purpose, so it cannot resume unfunded spend.
// runInBackground so a slow platform call cannot stall the scheduler tick.
//
// No onFailure hook: the command exits non-zero while testing mode is on and
// for any strategy missing a platform id, both of which persist across runs —
// admins would be mailed every hour forever. Real exceptions go to the admin
// dashboard through the per-strategy report().
Schedule::command('campaigns:activate')
    ->everyFiveMinutes()
    ->runInBackground()
    ->withoutOverlapping();

// Creative generation runs on prepaid OpenRouter credits; at $0 the pipeline
// silently falls back to the Google stack. Tell admins before that happens.
Schedule::job(new Scheduled\OpenRouterLowCreditCheck)->name('openrouter-low-credit-check')->dailyAt('07:30');

// Campaigns queued for manual admin deployment promise the customer "within
// 24 hours". This is what holds the admin team to it: a daily re-alert for
// anything still waiting past that window (the original alert was a single
// email — if it was missed, the campaign sat in the queue forever).
Schedule::job(new Scheduled\PendingAdminDeploymentOverdue)->name('pending-admin-deployment-overdue')->dailyAt('08:00');

// Hourly budget optimization - applies learned per-account multipliers and snapshots performance
Schedule::job(new HourlyBudgetOptimization)->hourly()->withoutOverlapping();

// A campaign-level stop also protects the last ad group and today's bounded
// trial spend. Dedicated workers keep it ahead of slow creative generation.
Schedule::job(new Scheduled\DispatchCampaignSpendSafetyChecks)->everyFifteenMinutes()->withoutOverlapping();
Schedule::job(new Scheduled\DispatchGoogleSearchDeliveryChecks)->hourly()->withoutOverlapping()->onFailure(notifyAdminOnFailure('DispatchGoogleSearchDeliveryChecks'));

// Proactive health checks - API connectivity, token validity, delivery issues
// Runs every 6 hours to catch issues early
Schedule::job(new RunHealthChecks)->everySixHours()->withoutOverlapping()->onFailure(notifyAdminOnFailure('RunHealthChecks'));

// Performance data fetch - pull metrics from all ad platforms for active campaigns
Schedule::job(new Scheduled\FetchPlatformPerformanceData)->name('fetch-platform-performance-data')->hourly()->withoutOverlapping();

// ============================================================
// DAILY OPERATIONS
// ============================================================

// AI-powered optimization analysis - reviews performance and suggests improvements
Schedule::job(new OptimizeCampaigns)->daily()->withoutOverlapping()->onFailure(notifyAdminOnFailure('OptimizeCampaigns'));
Schedule::job(new \App\Jobs\VerifyCompetitiveChanges)->hourly()->withoutOverlapping();

// Pause ad groups that spend without converting (deterministic; reported in the daily email).
Schedule::job(new \App\Jobs\PauseWastefulAdGroups)->dailyAt('02:30')->withoutOverlapping()->onFailure(notifyAdminOnFailure('PauseWastefulAdGroups'));

// Self-healing checks — scan for disapproved ads and rewrite/resubmit every 4 hours
Schedule::job(new RunSelfHealingChecks)->everyFourHours()->withoutOverlapping()->onFailure(notifyAdminOnFailure('RunSelfHealingChecks'));

// Strategic diagnosis — daily deep audit for conversion starvation, PMax gaps, traffic quality
// Every 6h (was daily) so structural gaps on freshly-deployed campaigns — e.g. missing
// PMax audience signals — get diagnosed and auto-remediated within hours, not a day.
// diagnose() is rule-based GAQL, so the extra cadence is cheap.
Schedule::job(new RunStrategicDiagnosis)->everySixHours()->withoutOverlapping()->onFailure(notifyAdminOnFailure('RunStrategicDiagnosis'));

// Performance anomaly detection — intra-day CTR/CPC/CVR/delivery alerts
Schedule::job(new RunPerformanceAnomalyCheck)->everyFourHours()->withoutOverlapping()->onFailure(notifyAdminOnFailure('RunPerformanceAnomalyCheck'));

// Launch evidence and the per-campaign watchdog. Dispatch only, with checks performed on workers.
Schedule::job(new \App\Jobs\MonitorLaunchEvidence)->hourly()->withoutOverlapping();
Schedule::job(new \App\Jobs\MonitorAgentHealth)->everyFifteenMinutes()->withoutOverlapping()->onFailure(notifyAdminOnFailure('MonitorAgentHealth'));

// Auto-start A/B tests — create headline split tests for live strategies with no active test
Schedule::job(new AutoStartABTests)->dailyAt('05:30')->withoutOverlapping()->onFailure(notifyAdminOnFailure('AutoStartABTests'));

// Autonomous A/B Test evaluation - tracks significance and drops losers
Schedule::job(new \App\Jobs\EvaluateABTests)->dailyAt('06:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('EvaluateABTests'));

// Bidding strategy progression — graduates campaigns to smarter Smart Bidding as data matures
Schedule::job(new \App\Jobs\EvaluateBiddingStrategyProgression)
    ->weekly()->tuesdays()->at('05:00')
    ->withoutOverlapping()
    ->onFailure(notifyAdminOnFailure('EvaluateBiddingStrategyProgression'));

// DSA campaign management — creates/expands Dynamic Search Ads from website knowledge base
Schedule::job(new \App\Jobs\ManageDSACampaigns)
    ->weekly()->wednesdays()->at('04:00')
    ->withoutOverlapping()
    ->onFailure(notifyAdminOnFailure('ManageDSACampaigns'));

// Autonomous campaign maintenance - self-healing, keyword mining, budget intelligence
Schedule::job(new AutomatedCampaignMaintenance)->dailyAt('04:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('AutomatedCampaignMaintenance'));

// Drift detection for bring-your-own-account customers: notices the day a
// customer revokes our manager access, stands the agents down, and starts
// the win-back + early-exit flow. Runs before maintenance so a revoked
// account never gets a night of failing agent calls first.
Schedule::job(new \App\Jobs\VerifyLinkedGoogleAdsAccess)->dailyAt('03:30')->withoutOverlapping()->onFailure(notifyAdminOnFailure('VerifyLinkedGoogleAdsAccess'));

// Google Ads recommendation review — dismisses auto-handled recommendations and alerts
// admins if Google has flagged anything that suggests our agents made a bad decision
Schedule::job(new ReviewGoogleAdsRecommendations)->dailyAt('04:30')->withoutOverlapping()->onFailure(notifyAdminOnFailure('ReviewGoogleAdsRecommendations'));

// Daily ad spend billing - bills customers for yesterday's spend, handles failures.
// Runs at 08:00 UTC to ensure Google Ads data is finalised for all timezones including US Pacific (UTC-8).
Schedule::job(new ProcessDailyAdSpendBilling)->dailyAt('08:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('ProcessDailyAdSpendBilling'));

// Weekly ad spend reconciliation - compares platform spend to ledger deductions and
// alerts admins on divergence (alert-only, no auto-correction). (BILL-7)
Schedule::job(new \App\Jobs\ReconcileAdSpend)->weeklyOn(1, '09:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('ReconcileAdSpend'));

// Daily performance email - send yesterday's metrics summary to all users
Schedule::job(new SendDailyPerformanceReports)->dailyAt('08:00')->withoutOverlapping();

// Policy compliance checks - detects disapprovals and policy violations
Schedule::job(new Scheduled\DispatchCampaignPolicyViolationChecks)->name('check-campaign-policy-violations')->hourly()->withoutOverlapping();
Schedule::job(new Scheduled\DispatchGoogleCampaignReadinessChecks)->name('check-google-campaign-readiness')->hourly()->withoutOverlapping();

// Keyword Quality Score tracking - captures daily QS snapshots for trending
Schedule::job(new Scheduled\GetKeywordQualityScores)->name('get-keyword-quality-scores')->daily()->withoutOverlapping();

// ============================================================
// WEEKLY OPERATIONS
// ============================================================

// Competitive intelligence - runs weekly for all customers with active campaigns
Schedule::job(new Scheduled\DispatchCompetitorIntelligence)->name('run-competitor-intelligence')->weekly()->sundays()->at('02:00')->withoutOverlapping(); // Run Sunday nights

// Audience intelligence - segment and sync customer match lists
Schedule::job(new \App\Jobs\RunAudienceIntelligence)->weekly()->sundays()->at('03:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('RunAudienceIntelligence'));

// Negative keyword conflict detection — finds negatives blocking active keywords
Schedule::job(new DetectNegativeKeywordConflicts)->weekly()->mondays()->at('03:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('DetectNegativeKeywordConflicts'));

// Keyword cannibalization detection — finds duplicate keywords competing across ad groups
Schedule::job(new DetectKeywordCannibalization)->weekly()->mondays()->at('03:30')->withoutOverlapping()->onFailure(notifyAdminOnFailure('DetectKeywordCannibalization'));

// Weekly executive reports - AI-generated performance summaries per customer
Schedule::job(new Scheduled\GenerateWeeklyExecutiveReports)->name('generate-weekly-executive-reports')->weekly()->mondays()->at('07:00')->withoutOverlapping(); // Run Monday mornings

// ============================================================
// MONTHLY OPERATIONS
// ============================================================

// Monthly executive reports - detailed monthly performance summaries with PDF
Schedule::job(new Scheduled\GenerateMonthlyReports)->name('generate-monthly-reports')->monthlyOn(1, '07:00')->withoutOverlapping(); // Run 1st of each month at 7am

// Cross-channel budget rebalance - check all auto-rebalance allocations
Schedule::job(new \App\Jobs\WeeklyBudgetRebalance)->weekly()->mondays()->at('06:00')->withoutOverlapping();

// Quarterly executive reports — first day of each quarter at 08:00
Schedule::job(new Scheduled\GenerateQuarterlyExecutiveReports)->name('generate-quarterly-executive-reports')->quarterly()->at('08:00')->withoutOverlapping();

// Broad match keyword expansion — prunes poor performers, generates new keyword suggestions
Schedule::job(new Scheduled\DispatchBroadMatchKeywordExpansion)->name('expand-broad-match-keywords')->monthlyOn(5, '04:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('ExpandBroadMatchKeywords'));

// Seasonal strategy shift — adjusts budgets and bidding for current season at the start of each month
Schedule::job(new Scheduled\DispatchSeasonalStrategyShift)->name('apply-seasonal-strategy-shift')->monthly()->withoutOverlapping();

// CRM sync - sync offline conversions from connected CRMs.
// Include 'error' so a transient failure self-heals, and 'syncing' only when stale
// (>2h) so a crash-stranded run is retried without racing a genuinely in-flight sync.
Schedule::job(new Scheduled\DispatchCrmConversionSyncs)->name('sync-crm-conversions')->everyFourHours()->withoutOverlapping();

// Re-drive offline-conversion uploads: retries pending rows and previously-failed
// rows with retries left. Without this, failed uploads were never re-attempted. (JOB-3)
Schedule::job(new Scheduled\RetryOfflineConversions)->name('retry-offline-conversions')->hourly()->withoutOverlapping();

// Product feed sync - sync Merchant Center product feeds
Schedule::job(new Scheduled\SyncProductFeeds)->name('sync-product-feeds')->hourly()->withoutOverlapping();

// ============================================================
// PMAX ASSET OPTIMIZATION
// ============================================================

// Weekly PMax asset audit — checks all active PMax campaigns for low-performing assets
// and auto-generates AI replacement copy for headlines/descriptions
Schedule::command('pmax:check-assets')->weekly()->withoutOverlapping();

// ============================================================
// SEO & MAINTENANCE
// ============================================================

// Daily keyword rank tracking - tracks SEO positions for all customers with keywords
Schedule::job(new Scheduled\DispatchSearchIndexingChecks)->name('check-search-indexing')->weeklyOn(1, '05:45')->withoutOverlapping();

Schedule::job(new Scheduled\DispatchKeywordRankingTracking)->name('track-keyword-rankings')->dailyAt('05:00')->withoutOverlapping();

// PublicSitemap builds canonical URLs from the public catalog and article data
// when requested; source commit dates are cached. No scheduled rebuild needed.

// Weekly cleanup - remove expired proposals and temp files
Schedule::job(new \App\Jobs\CleanupTemporaryFiles)->weeklyOn(0, '03:00')->withoutOverlapping();

// Daily sandbox cleanup - remove expired sandbox environments
Schedule::job(new \App\Jobs\CleanupExpiredSandboxes)->dailyAt('03:30')->withoutOverlapping();

// ============================================================
// DATABASE BACKUPS
// ============================================================

// Daily database backup — runs at 02:00 before maintenance window
Schedule::command('backup:run --only-db')->dailyAt('02:00')->withoutOverlapping()->onFailure(notifyAdminOnFailure('backup:run'));

// Cleanup old backups per retention policy (7d all, 16d daily, 8w weekly, 4m monthly, 2y yearly)
Schedule::command('backup:clean')->dailyAt('02:30')->withoutOverlapping();

// Monitor backup health — alerts if latest backup is missing or too old
Schedule::command('backup:monitor')->dailyAt('03:00')->withoutOverlapping();

// Conversion tracking health check — alert admins if active campaigns have 0 conversions in 30 days
Schedule::job(new \App\Jobs\VerifyConversionTracking)
    ->weekly()->sundays()->at('04:00')
    ->withoutOverlapping()
    ->onFailure(notifyAdminOnFailure('VerifyConversionTracking'));

// Facebook System User token health check — alert admins if token is expired/invalid
Schedule::job(new \App\Jobs\RefreshFacebookTokens)
    ->dailyAt('03:00')
    ->withoutOverlapping()
    ->onFailure(notifyAdminOnFailure('RefreshFacebookTokens'));

// The MCC account-creation eligibility probe is no longer scheduled. It existed to
// watch for the moment a fresh manager account passed Google's US$1,000 spend gate
// and could create client accounts via the API; that has happened and admins were
// notified, so the daily run only alerted on its own failure. The command remains
// for ad-hoc use: `php artisan googleads:check-mcc-eligibility`.

// ============================================================
// RETENTION
// ============================================================

// Nothing pruned the operational tables, so they grew unbounded: 1,278 failed
// jobs going back to April, 1,697 captured exceptions, 1,932 agent runs. The
// volume is not the problem — the problem is that 44 ProcessDailyAdSpendBilling
// failures were invisible inside it. Keeping these tables short is what makes
// the failed-job list worth reading.
Schedule::command('queue:prune-failed --hours=336')   // 14 days
    ->daily()
    ->withoutOverlapping();

Schedule::command('queue:prune-batches --hours=336')
    ->daily()
    ->withoutOverlapping();

// Retention windows live on each model's prunable(): ExceptionLog 90d,
// AgentRun 90d, AgentActivity 180d, FeatureUsageDaily 400d
// (config('feature_usage.retention_days') — 400 rather than 365 so a
// year-over-year comparison still has both ends).
//
// Deliberately NOT pruned: ai_costs (spend history — the AI cost dashboard
// reports over long periods and this is financial data), notifications and
// recommendations (both user-facing).
Schedule::command('model:prune', [
    '--model' => [
        \App\Models\ExceptionLog::class,
        \App\Models\AgentRun::class,
        \App\Models\AgentExecution::class,
        \App\Models\AgentActivity::class,
        \App\Models\FeatureUsageDaily::class,
        \App\Models\SignupFunnelJourney::class,
    ],
])->daily()->withoutOverlapping();

// Follow-up chains for people who tried the landing page or signed up and
// stopped. Hourly because the first step lands an hour in, and a nudge that
// arrives the next morning has missed its moment. Does nothing at all while
// EMAIL_SEQUENCES_ENABLED is false.
Schedule::job(new \App\Jobs\DispatchEmailSequences)
    ->hourly()
    ->withoutOverlapping();

// Which accounts cannot yet run ads, and why. Nothing measured the gap between
// signing up and advertising, so accounts sat blocked with no one seeing it.
Schedule::job(new \App\Jobs\MonitorAccountReadiness)
    ->dailyAt('07:00')
    ->withoutOverlapping();

// Review what the support assistant has been telling customers: did it consult
// the account before answering account questions, and can the figures it quoted
// be traced to a tool? Both are only checkable after the fact, from the stored
// transcript. Shows up on /admin/automation-health with every other agent.
Schedule::job(new \App\Jobs\MonitorSupportChatQuality)
    ->dailyAt('07:30')
    ->withoutOverlapping();

// Keep the admin usage dashboard warm. It is the post-2FA redirect target, so
// a cold cache is paid for by whoever just logged in. Fifteen minutes sits
// inside the sections' own fresh windows, so warming never serves stale data
// it just refreshed.
Schedule::command('admin:warm-usage-dashboard')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Admin audit logs: keep the recent window queryable, archive the rest.
// Runs after midnight so a day is complete before it is archived.
Schedule::job(new \App\Jobs\ArchiveActivityLogs)->dailyAt('02:30')->withoutOverlapping();

Schedule::job(new \App\Jobs\ReconcileSetupHandovers)->everyFifteenMinutes()->withoutOverlapping()->onFailure(notifyAdminOnFailure('ReconcileSetupHandovers'));

Schedule::job(new Scheduled\DispatchAgentWork)->everyFiveMinutes()->withoutOverlapping();
