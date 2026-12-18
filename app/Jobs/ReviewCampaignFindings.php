<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\Analytics\StrategyFailureReview;
use App\Services\GoogleAds\GoogleAdStrengthRepair;
use App\Services\GoogleAds\GoogleFindingReview;
use App\Services\Observatory\AgentTrace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/** Follow persistent readiness findings on a separate queue attempt. Never rerun a writer or the delivery test. */
final class ReviewCampaignFindings implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function __construct(public int $campaignId) {}

    public function uniqueId(): string
    {
        return (string) $this->campaignId;
    }

    public static function enqueueFor(array $issues): void
    {
        $warnings = collect($issues)->where('escalate', true)->where('incident', 'unresolved_runs')
            ->where('job', 'CheckGoogleCampaignReadiness')->filter(fn ($issue) => ! empty($issue['run_id']) && ! empty($issue['campaign_id']));
        if ($warnings->isEmpty()) {
            return;
        }

        // Only the specific approval hold qualifies. Do not dispatch on delivery, budget or unrelated readiness issues.
        $targets = DB::table('agent_steps as s')->whereIn('s.campaign_id', $warnings->pluck('campaign_id'))
            ->whereIn('s.run_id', $warnings->pluck('run_id'))->where('s.status', 'needs_review')
            ->where('s.event', 'google_readiness')->where('s.evidence->blocked_reason', GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED)
            ->where('s.created_at', '>=', now()->subHours(3))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('agent_executions as a')->whereColumn('a.campaign_id', 's.campaign_id')
                ->where('a.job', class_basename(self::class))->where('a.started_at', '>', now()->subHours(6)))
            ->distinct()->pluck('s.campaign_id');

        foreach ($targets as $id) {
            try {
                self::dispatch((int) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public function handle(AgentTrace $trace, StrategyFailureReview $failures, GoogleFindingReview $reviews): void
    {
        $campaign = Campaign::with('customer')->serving()->where('status', 'active')->find($this->campaignId);
        if (! $campaign?->customer || $campaign->customer->is_sandbox || $campaign->hasPassedEndDate()) {
            $trace->step('campaign_review', 'skipped', ['reason' => 'campaign_ineligible'], $this->campaignId);

            return;
        }

        $trace->target($campaign);
        try {
            $trace->step('campaign_review', 'started', ['trigger' => 'repeated_readiness_warning', 'operation' => 'review_only']);
            $this->check('account_readiness', function () use ($campaign, $failures, $trace) {
                $counts = $failures->reviewCustomer($campaign->customer_id);
                $trace->step('account_readiness', $counts['outstanding'] ? 'attention' : 'checked',
                    ['operation' => 'strategy_failures', ...$counts]);
            });

            $strategy = $reviews->approvedSearch($campaign);
            if (! $strategy) {
                $trace->step('campaign_review', 'skipped', ['reason' => 'no_eligible_search_target']);

                return;
            }
            $this->check('extension_review', fn () => $reviews->extensions($campaign, $strategy));
            $this->check('strength_review', fn () => $reviews->strength($campaign, $strategy));
        } finally {
            $trace->target(null);
        }
    }

    private function check(string $operation, callable $check): void
    {
        try {
            $check();
        } catch (\Throwable $e) {
            report($e);
            app(AgentTrace::class)->step($operation, 'failed', ['error_type' => class_basename($e), 'submitted' => false]);
        }
    }
}
