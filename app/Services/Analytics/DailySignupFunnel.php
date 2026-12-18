<?php

namespace App\Services\Analytics;

use App\Services\Observatory\AgentEffectiveness;
use Carbon\CarbonImmutable;

/** Sydney event-day counts. The admin report separately follows an entry cohort through report time. */
final readonly class DailySignupFunnel
{
    public function __construct(private SignupFunnelReport $report) {}

    public function forDate(string $sydneyDate): array
    {
        $day = CarbonImmutable::parse($sydneyDate, 'Australia/Sydney')->startOfDay();
        $start = $day->toIso8601String();
        $end = $day->addDay()->toIso8601String();
        $events = $this->report->visitors()
            ->join('signup_funnel_stages as s', 's.journey_id', '=', 'j.id')
            ->where('s.occurred_at', '>=', $start)
            ->where('s.occurred_at', '<', $end);

        // Each stage is unique per journey. Activity includes returning visitors, direct
        // registrations and later payments, even without a visible landing that day.
        $activity = (clone $events)->groupBy('s.stage')
            ->selectRaw('s.stage, COUNT(*) AS n')->pluck('n', 'stage')->map(fn ($n) => (int) $n)->all();
        $activity += array_fill_keys([
            'landing_view', 'landing_visible', 'preview_started', 'preview_submitted', 'preview_succeeded',
            'save_clicked', 'signup_completed', 'paid_subscription',
        ], 0);

        $after = fn ($join, string $stage, string $alias) => $join
            ->on($alias.'.journey_id', '=', 's.journey_id')
            ->where($alias.'.stage', '=', $stage)
            ->whereRaw("({$alias}.occurred_at, {$alias}.id) > (s.occurred_at, s.id)")
            ->where($alias.'.occurred_at', '<', $end);

        $confirmed = (clone $events)->where('s.stage', 'landing_view')
            ->join('signup_funnel_stages as v', fn ($join) => $after($join, 'landing_visible', 'v'))->count();

        // Each action is compared with the visible landing independently. A server-side
        // submission can still be measured if its browser interaction event was missed.
        $rows = (clone $events)->where('s.stage', 'landing_visible')
            ->leftJoin('signup_funnel_stages as i', fn ($join) => $after($join, 'preview_started', 'i'))
            ->leftJoin('signup_funnel_stages as p', fn ($join) => $after($join, 'preview_submitted', 'p'))
            ->leftJoin('signup_funnel_stages as d', fn ($join) => $after($join, 'preview_succeeded', 'd'))
            ->groupBy('j.source', 'j.entry_surface')
            ->selectRaw('j.source, j.entry_surface, COUNT(*) AS visible, COUNT(i.id) AS interacted,
                COUNT(p.id) AS submitted, COUNT(d.id) AS displayed,
                COUNT(i.id) FILTER (WHERE p.id IS NULL) AS interacted_without_submission,
                COUNT(p.id) FILTER (WHERE (d.occurred_at, d.id) > (p.occurred_at, p.id)) AS displayed_after_submission')
            ->get();

        $traffic = array_fill_keys(['visible', 'interacted', 'submitted', 'displayed', 'interacted_without_submission', 'displayed_after_submission'], 0);
        $bySource = $byEntry = [];
        foreach ($rows as $row) {
            $source = $row->source ?? 'unattributed';
            $entry = $row->entry_surface ?? 'unknown';
            foreach (array_keys($traffic) as $key) {
                $count = (int) $row->{$key};
                $traffic[$key] += $count;
                $bySource[$source][$key] = ($bySource[$source][$key] ?? 0) + $count;
                $byEntry[$entry][$key] = ($byEntry[$entry][$key] ?? 0) + $count;
            }
        }

        $failures = $events->where('s.stage', 'preview_failed')
            ->leftJoin('signup_funnel_stages as recovered', fn ($join) => $after($join, 'preview_succeeded', 'recovered'))
            ->groupBy('s.reason')
            ->selectRaw('s.reason, COUNT(*) AS affected, COUNT(recovered.id) AS displayed_later')
            ->get()->all();

        return [
            'sydney_date' => $day->toDateString(),
            'activity' => $activity,
            'served_then_visible' => $confirmed,
            'traffic' => $traffic,
            'by_source' => $bySource,
            'by_entry' => $byEntry,
            'preview_failures' => $failures,
            'agent_effectiveness' => app(AgentEffectiveness::class)->forDate($day->toDateString()),
        ];
    }
}
