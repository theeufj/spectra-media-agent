<?php

namespace App\Services\Health;

use App\Enums\CampaignStatus;
use App\Jobs\MonitorAgentHealth;
use App\Models\AgentRun;
use App\Models\Campaign;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/** One read-only assessment for the admin UI and the watchdog. */
final class AutomationHealth
{
    private const DELIVERY = 'CheckGoogleSearchDelivery';

    private const READINESS = 'CheckGoogleCampaignReadiness';

    private const SAFETY = 'CheckGoogleCampaignSpendSafety';

    public const CAMPAIGN_JOBS = [self::DELIVERY, self::READINESS, self::SAFETY];

    private const PRIORITY = ['failed' => 6, 'stale' => 5, 'attention' => 4, 'idle' => 3, 'waiting' => 2, 'healthy' => 1, 'standby' => 0];

    /** @return array{jobs: list<array>, issues: list<array>} */
    public function snapshot(): array
    {
        $gaps = MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS;
        // Only fetch twelve records per job. In particular, don't load full
        // campaign snapshots, untrusted provider text or exception messages.
        $ranked = DB::table('agent_runs')->selectRaw('id, row_number() over (partition by job order by created_at desc, id desc) as position');
        $latest = $this->runs()->whereIn('id', DB::query()->fromSub($ranked, 'ranked')->select('id')->where('position', '<=', 12))
            ->get()->groupBy('job');
        $jobs = $issues = [];
        foreach (array_unique([...array_keys($gaps), ...$latest->keys()->all()]) as $job) {
            if (in_array($job, self::CAMPAIGN_JOBS, true)) {
                continue;
            }
            $row = $this->assess($job, $latest->get($job, collect()), $gaps[$job] ?? null);
            $jobs[$job] = $row;
            if ($row['incident'] !== null && isset($gaps[$job])) {
                $issues[self::identity($row)] = $row;
            }
        }

        // A later successful check on B must never hide A's missed or failed
        // checks. The twelve-hour lookback exceeds three hourly check windows.
        $runs = $this->runs()->whereIn('job', self::CAMPAIGN_JOBS)->where('created_at', '>=', now()->subHours(12))
            ->get()->groupBy(fn (stdClass $run) => $run->job.':'.$this->campaignId($run));
        $worst = $counts = $eligible = [];
        foreach ($this->expectedChecks() as [$campaign, $job]) {
            $eligible[$job][$campaign->id] = true;
            $scope = $runs->get($job.':'.$campaign->id, collect())->take(12);
            $row = $this->assess($job, $scope, $gaps[$job], $campaign);
            $counts[$job] = ($counts[$job] ?? 0) + 1;
            if (! isset($worst[$job]) || self::PRIORITY[$row['health']] > self::PRIORITY[$worst[$job]['health']]) {
                $worst[$job] = $row;
            }
            if ($row['incident'] !== null) {
                $issues[self::identity($row)] = $row;
            }
        }
        foreach (self::CAMPAIGN_JOBS as $job) {
            $row = $worst[$job] ?? $this->assess($job, collect(), null);
            $jobs[$job] = $row + ['campaign_count' => $counts[$job] ?? 0];
        }
        foreach ($this->scheduledTraces() as $row) {
            $jobs[$row['job']] = $row;
            if ($row['incident'] !== null) {
                $issues[self::identity($row)] = $row;
            }
        }
        foreach ($this->executionIssues() as $row) {
            $job = $row['job'];
            if (in_array($job, self::CAMPAIGN_JOBS, true) && $row['campaign_id'] && ! isset($eligible[$job][$row['campaign_id']])) {
                continue;
            }
            $identity = self::identity($row);
            if (isset($issues[$identity]) && $issues[$identity]['escalate']) {
                continue;
            }
            $issues[$identity] = $row;
            if (! isset($jobs[$job]) || self::PRIORITY[$row['health']] >= self::PRIORITY[$jobs[$job]['health']]) {
                $jobs[$job] = $row;
            }
        }
        $sort = static fn (array $a, array $b) => (self::PRIORITY[$b['health']] <=> self::PRIORITY[$a['health']]) ?: strcmp($a['job'], $b['job']);
        usort($jobs, $sort);
        usort($issues, $sort);

        return ['jobs' => $jobs, 'issues' => $issues];
    }

    /**
     * Only a scheduled root attempt satisfies the scheduler deadline. A manual
     * replay cannot make a stopped scheduler appear healthy. Give each job a
     * full grace period from the start of queue instrumentation.
     */
    private function scheduledTraces(): \Generator
    {
        $gaps = MonitorAgentHealth::TRACE_MAX_GAP_HOURS;
        $start = DB::table('agent_executions')->where('origin', 'schedule')->whereNull('parent_run_id')
            ->whereIn('job', [...array_keys($gaps), ...array_keys(MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS), 'MonitorAgentHealth'])->min('started_at');
        if (! $start) {
            return;
        }
        $start = Carbon::parse($start);
        $root = DB::table('agent_executions')->where('origin', 'schedule')->whereNull('parent_run_id')
            ->whereIn('job', array_keys($gaps))->whereNotNull('finished_at')->where('status', '!=', 'released')
            ->select(['run_id', 'job', 'status', 'started_at as created_at'])
            ->selectRaw('row_number() over (partition by job order by started_at desc, attempt desc) as position');
        $checks = DB::query()->fromSub($root, 'checks')->where('position', '<=', 12)->orderBy('position')->get()->groupBy('job');
        foreach ($gaps as $job => $gap) {
            $row = $this->assess($job, $checks->get($job, collect()), $gap, null, $start);
            $row['actions'] = $row['errors'] = $row['warnings'] = null;
            if ($gap === null) {
                $quarter = now()->startOfQuarter();
                $due = $quarter->copy()->addDays(2);
                if ($start->lt($quarter) && $quarter->gt(now()->subDays(89)) && now()->gt($due)
                    && (! $row['last_run_at'] || $row['last_run_at']->lt($quarter))) {
                    $row['is_stale'] = $row['escalate'] = true;
                    $row['incident'] = 'check_overdue';
                    $row['health'] = 'stale';
                    $row['first_seen_at'] = $due;
                    $row['note'] = 'Quarterly reporting window missed';
                }
            }
            yield $row;
        }
    }

    public static function identity(array $issue): string
    {
        return $issue['job'].':'.($issue['scope'] ?? 'global');
    }

    /**
     * A worker may die before recording an AgentRun. Include unresolved queue
     * attempts per campaign or customer, without counting a receipt twice.
     * Exclude recent in-flight work until twice the longest job timeout.
     */
    private function executionIssues(): \Generator
    {
        $ranked = DB::table('agent_executions')->where('started_at', '>=', now()->subDays(30))
            ->where(fn ($q) => $q->whereNotNull('queue_id')->orWhere('origin', 'schedule'))
            ->where(fn ($q) => $q->whereNotNull('finished_at')->orWhere('started_at', '<', now()->subHour()))
            ->select(['run_id', 'job', 'campaign_id', 'customer_id', 'status', 'started_at as created_at', 'finished_at'])
            ->selectRaw('row_number() over (partition by job, campaign_id, case when campaign_id is null then customer_id end order by started_at desc, attempt desc) as position');
        $groups = DB::query()->fromSub($ranked, 'trace')
            ->leftJoin('agent_runs as receipt', 'receipt.run_id', '=', 'trace.run_id')
            ->where('trace.position', '<=', 3)->orderBy('trace.position')
            ->select(['trace.*', 'receipt.status as receipt_status',
                'receipt.actions_taken', 'receipt.warnings', 'receipt.errors', 'receipt.details->action as observed_action',
                'receipt.details->delivery_status as delivery_status', 'receipt.details->blocked_reason as blocked_reason'])
            ->get()->groupBy(fn ($r) => $r->job.':'.($r->campaign_id ? 'Campaign '.$r->campaign_id : 'Customer '.$r->customer_id));
        foreach ($groups as $runs) {
            $last = $runs->first();
            $missing = $last->finished_at === null;
            if (! $missing && (! $this->unresolved($last)
                || (isset(MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS[$last->job]) && $last->status === $last->receipt_status))) {
                continue;
            }
            $row = $this->assess($last->job, $runs, null);
            $row['campaign_id'] = $last->campaign_id;
            $row['scope'] = $last->campaign_id ? 'Campaign '.$last->campaign_id : ($last->customer_id ? 'Customer '.$last->customer_id : null);
            $row['actions'] = $row['errors'] = $row['warnings'] = null;
            if ($missing) {
                $row['is_stale'] = $row['escalate'] = true;
                $row['health'] = 'stale';
                $row['incident'] = 'missing_outcome';
                $row['first_seen_at'] = Carbon::parse($last->created_at)->addHour();
                $row['note'] = 'No result recorded within one hour of starting';
            }
            yield $row;
        }
    }

    private function runs(): \Illuminate\Database\Query\Builder
    {
        return DB::table('agent_runs')->select(['id', 'run_id', 'job', 'campaign_id', 'status', 'created_at', 'actions_taken', 'errors', 'warnings', 'scope',
            'details->campaign_id as legacy_campaign_id', 'details->delivery_status as delivery_status',
            'details->blocked_reason as blocked_reason', 'details->action as observed_action'])
            ->latest('created_at')->latest('id');
    }

    private function campaignId(stdClass $run): ?int
    {
        if ($run->campaign_id || $run->legacy_campaign_id) {
            return (int) ($run->campaign_id ?: $run->legacy_campaign_id);
        }

        return preg_match('/^Campaign (\d+)$/D', (string) $run->scope, $match) ? (int) $match[1] : null;
    }

    /** Only expect workers where their scheduled fan-out has work to do. */
    private function expectedChecks(): \Generator
    {
        $campaigns = Campaign::withoutCustomerScope()
            ->select(['id', 'customer_id', 'status', 'primary_status', 'google_ads_campaign_id', 'created_at', 'start_date', 'end_date', 'spend_safety_hold', 'spend_guardrails'])
            ->whereHas('customer', fn ($customer) => $customer->where('is_sandbox', false))
            ->with('customer:id,timezone')
            ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('primary_status', Campaign::SERVING_PRIMARY_STATUSES)
                ->orWhereNotNull('spend_safety_hold')->orWhereNotNull('spend_guardrails'))
            ->withExists([
                'strategies as google_strategy' => fn ($q) => $q->whereNotNull('google_ads_campaign_id'),
                'strategies as google_target' => fn ($q) => $q->whereRaw('LOWER(platform) LIKE ?', ['%google%'])
                    ->where(fn ($ids) => $ids->whereNotNull('execution_result->platform_ids->campaign')
                        ->orWhereNotNull('execution_result->platform_ids->campaign_id')),
            ])->lazyById();
        /** @var Campaign $campaign */
        foreach ($campaigns as $campaign) {
            $google = $campaign->google_ads_campaign_id !== null || $campaign->getAttribute('google_strategy');
            // Spend safety must still run for an active hold, a serving sibling,
            // or a spend-guarded account, even if local status says paused.
            if ($google || $campaign->getAttribute('google_target') || ($campaign->spend_guardrails['enabled'] ?? false)) {
                yield [$campaign, self::SAFETY];
            }
            if (! $google || $campaign->status !== CampaignStatus::Active || $campaign->spend_safety_hold
                || $campaign->hasPassedEndDate() || ($campaign->getRawOriginal('start_date') && $campaign->start_date->isFuture())) {
                continue;
            }
            yield [$campaign, self::READINESS];
            if ($campaign->google_ads_campaign_id !== null) {
                yield [$campaign, self::DELIVERY];
            }
        }
    }

    private function assess(string $job, Collection $runs, ?int $gap, ?Campaign $campaign = null, ?Carbon $start = null): array
    {
        /** @var stdClass|null $last */
        $last = $runs->first();
        $since = $last ? Carbon::parse($last->created_at) : ($campaign->created_at ?? $start);
        $stale = $gap !== null && (! $since || $since->lt(now()->subHours($gap)));
        $idle = $runs->takeWhile(fn (stdClass $r) => $r->status === AgentRun::STATUS_NO_OP)->count();
        $bad = $runs->takeWhile(fn (stdClass $r) => $this->unresolved($r))->count();
        $health = match (true) {
            $stale => 'stale',
            ! $last => ($campaign || $start) ? 'waiting' : 'standby',
            $last->status === AgentRun::STATUS_FAILED => 'failed',
            $bad > 0 => 'attention',
            $this->intentionalWait($last) => 'waiting',
            $idle >= 3 => 'idle',
            $last->status === AgentRun::STATUS_NO_OP => 'waiting',
            in_array($last->status, [AgentRun::STATUS_COMPLETED, 'finished'], true) => 'healthy',
            default => 'attention',
        };
        $reason = match (true) {
            $stale => 'check_overdue',
            $bad > 0 => 'unresolved_runs',
            default => null,
        };

        return [
            'job' => $job, 'health' => $health, 'campaign_id' => $campaign?->id,
            'last_status' => $last->status ?? (($gap || $start) ? 'no_recent_run' : 'standby'),
            'last_run_at' => $last ? $since : null, 'run_id' => $last->run_id ?? null,
            'legacy' => $last !== null && empty($last->run_id),
            'age_hours' => $last ? round($since->diffInHours(now(), true), 2) : null,
            'is_stale' => $stale, 'expected_gap' => $gap,
            'actions' => $last->actions_taken ?? 0, 'errors' => $last->errors ?? 0, 'warnings' => $last->warnings ?? 0,
            'scope' => $campaign ? 'Campaign '.$campaign->id : null,
            'note' => $last ? $this->explanation($last) : null,
            'no_op_streak' => $idle, 'unresolved_streak' => $bad,
            'first_seen_at' => $stale ? $since?->copy()->addHours($gap)
                : ($bad ? Carbon::parse($runs->values()[$bad - 1]->created_at) : null),
            'incident' => $reason, 'escalate' => $stale || $bad >= 3,
            'recent' => $runs->map(fn (stdClass $r) => [
                'status' => $r->status, 'actions' => $r->actions_taken ?? null, 'errors' => $r->errors ?? null,
                'warnings' => $r->warnings ?? null, 'at' => Carbon::parse($r->created_at),
            ])->values()->all(),
        ];
    }

    private function unresolved(stdClass $run): bool
    {
        return ($run->errors ?? 0) > 0 || in_array($run->status, [AgentRun::STATUS_FAILED, AgentRun::STATUS_PARTIAL], true)
            || (($run->status === AgentRun::STATUS_ATTENTION || ($run->warnings ?? 0) > 0) && ! $this->collectingHours($run));
    }

    private function collectingHours(stdClass $run): bool
    {
        return $run->job === self::DELIVERY && $run->blocked_reason === 'collecting_complete_hours'
            && in_array($run->delivery_status, ['low_reach', 'collecting_evidence'], true);
    }

    private function intentionalWait(stdClass $run): bool
    {
        return $this->collectingHours($run)
            || ($run->job === self::DELIVERY && in_array($run->delivery_status, ['collecting_evidence', 'verifying', 'pending_native_automation', 'native_automation', 'delivering'], true))
            || ($run->job === self::SAFETY && in_array($run->observed_action, ['held', 'observed', 'skipped'], true));
    }

    /** Only expose known decisions. A run note may contain a raw provider error. */
    private function explanation(stdClass $run): ?string
    {
        if ($run->job === self::SAFETY) {
            return match ($run->observed_action) {
                'observed' => 'Spend checked',
                'held' => 'Protective pause remains in place',
                'skipped' => 'Safety check skipped',
                'paused' => 'Protective pause applied',
                default => null,
            };
        }
        if ($run->job !== self::DELIVERY) {
            return null;
        }

        return match ($run->blocked_reason) {
            'collecting_complete_hours' => 'Waiting for complete reporting hours',
            'repair_reach_unverified' => 'Forecast could not verify an increase in reach',
            'partial_repair_unresolved', 'cost_reduction_outcome_unverified' => 'Change remains unverified',
            'insufficient_meaningful_traffic' => 'Too little traffic to evaluate',
            'repair_did_not_restore_search_traffic' => 'Traffic did not recover',
            'reach_evidence_unavailable', 'search_delivery_check_unavailable' => 'Delivery evidence unavailable',
            default => match ($run->delivery_status) {
                'verifying' => 'Verifying a change',
                'delivering' => 'Delivery observed',
                'recovered' => 'Delivery recovered',
                'approval_required' => 'Approval required',
                'native_automation' => 'Native automation active',
                default => null,
            },
        };
    }
}
