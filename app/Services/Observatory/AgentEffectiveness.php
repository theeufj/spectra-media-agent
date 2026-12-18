<?php

namespace App\Services\Observatory;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Daily business report and Observatory use the same inclusive/exclusive UTC boundaries. */
final class AgentEffectiveness
{
    public function forDate(string $date, ?int $campaignId = null): array
    {
        $day = CarbonImmutable::parse($date, 'Australia/Sydney')->startOfDay();

        return $this->between($day->utc(), $day->addDay()->utc(), $campaignId);
    }

    public function between(CarbonImmutable $from, CarbonImmutable $until, ?int $campaignId = null): array
    {
        // Today ends in the future. An attempt gets a full hour to finish from its actual start.
        $observedThrough = $until->min(CarbonImmutable::now('UTC'));
        $firstTrace = DB::table('agent_executions')->where('started_at', '<', $until)->min('started_at');
        $period = static fn (Builder $query, string $field) => $query->where($field, '>=', $from)->where($field, '<', $until);
        $runs = $period(DB::table('agent_executions as a'), 'a.started_at');
        if ($campaignId) {
            $runs->where(fn ($q) => $q->where('a.campaign_id', $campaignId)
                ->orWhereIn('a.run_id', DB::table('agent_steps')->select('run_id')->where('campaign_id', $campaignId)));
        }
        $runCounts = (clone $runs)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status');
        $noEvidence = (clone $runs)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('agent_steps as e')->whereColumn('a.run_id', 'e.run_id'))->count();
        $steps = $period(DB::table('agent_steps as s')->join('agent_executions as a', 'a.run_id', '=', 's.run_id'), 's.created_at')
            ->when($campaignId, fn ($q) => $q->where('s.campaign_id', $campaignId));
        $writes = (clone $steps)->where('s.event', 'platform_write')->selectRaw("count(*) AS recorded,
            count(*) filter (where s.status='verified') as verified,
            count(*) filter (where s.status='verified' and a.origin='schedule') as scheduled_verified,
            count(*) filter (where s.status='rejected') as rejected,
            count(*) filter (where s.status not in ('verified','rejected')) as unverified")->first();

        // The provider reports cumulative figures per trial. Never sum hourly snapshots.
        $latest = (clone $steps)->where('s.event', 'trial_outcome')->whereNotNull('s.campaign_id')
            ->whereRaw("s.evidence->>'trial_id' is not null")
            ->selectRaw("distinct on (s.campaign_id,s.evidence->>'trial_id') s.status,s.evidence")
            ->orderByRaw("s.campaign_id,s.evidence->>'trial_id',s.id desc");
        $outcomes = DB::query()->fromSub($latest, 't')->selectRaw("count(*) AS seen,
            count(*) filter (where status='measured') as measured,
            count(*) filter (where status='measured' and (evidence->'performance'->>'clicks')::bigint>0) as with_clicks,
            sum((evidence->'performance'->>'clicks')::bigint) filter (where status='measured') as clicks_to_date,
            sum((evidence->'performance'->>'impressions')::bigint) filter (where status='measured') as impressions_to_date")->first();
        $incidents = DB::table('agent_health_incidents')->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId))
            ->where('first_seen_at', '<', $until)->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $from));
        $issues = (clone $incidents)->selectRaw('count(*) as active_in_window,
            count(*) filter (where closed_at < ?) as resolved,
            count(*) filter (where first_seen_at >= ?) as opened,
            count(*) filter (where escalated_at >= ? and escalated_at < ?) as escalated,
            count(*) filter (where reason in (?,?) and (closed_at is null or closed_at >= ?)) as overdue,
            round(avg(extract(epoch from (escalated_at - first_seen_at))) filter (where escalated_at >= ? and escalated_at < ?)) as mean_seconds_to_escalation',
            [$until, $from, $from, $until, 'check_overdue', 'missing_outcome', $until, $from, $until])->first();
        $unresolved = (clone $incidents)->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $until))
            ->orderBy('first_seen_at')->limit(10)->get(['job', 'campaign_id', 'reason', 'first_seen_at']);
        $costs = $period(DB::table('ai_costs'), 'created_at')->when($campaignId, fn ($q) => $q->where('campaign_id', $campaignId));
        $ai = (clone $costs)->selectRaw('count(*) as calls, count(run_id) as linked, count(campaign_id) as scoped,
            count(distinct customer_id) as customers, sum(cost) as usd, sum(cost) filter (where customer_id is null) as unassigned_usd,
            round(sum(cost) filter (where customer_id is not null)/nullif(count(distinct customer_id),0),6) as mean_usd_per_attributed_customer')->first();

        return [
            'from' => $from->toIso8601String(), 'until' => $until->toIso8601String(), 'campaign_id' => $campaignId,
            'coverage' => ['first_recorded_at' => $firstTrace, 'started_during_window' => $firstTrace && CarbonImmutable::parse($firstTrace, 'UTC')->gt($from),
                'missing_finish' => (clone $runs)->whereNull('finished_at')->where('started_at', '<', $observedThrough->subHour())->count()],
            'runs' => $runCounts->sum(), 'statuses' => $runCounts, 'without_steps' => $noEvidence,
            'writes' => $writes, 'trials' => $outcomes, 'incidents' => $issues, 'open' => $unresolved, 'ai' => $ai,
            'by_agent' => (clone $runs)->selectRaw("job,count(*) AS runs,count(*) filter (where status in ('attention','failed','partial')) as flagged,
                count(*) filter(where status='no_op') as no_op")->groupBy('job')->orderByDesc('flagged')->orderBy('job')->get(),
            'research_checks' => (clone $steps)->where('s.event', 'keyword_themes_researched')->count(),
            'recoveries' => (clone $steps)->where('s.event', 'reach_recovery_verified')->count(),
            'rollbacks' => (clone $steps)->where('s.event', 'bounded_expansion_rolled_back')->count(),
        ];
    }
}
