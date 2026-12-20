<?php

namespace App\Services\Analytics;

use App\Services\Observatory\AgentEffectiveness;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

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
            'landing_view', 'landing_visible', 'home_preview_ready', 'preview_started', 'preview_submitted', 'preview_succeeded',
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
            ->leftJoin('signup_funnel_stages as r', fn ($join) => $after($join, 'home_preview_ready', 'r'))
            ->leftJoin('signup_funnel_stages as i', fn ($join) => $after($join, 'preview_started', 'i'))
            ->leftJoin('signup_funnel_stages as p', fn ($join) => $after($join, 'preview_submitted', 'p'))
            ->leftJoin('signup_funnel_stages as d', fn ($join) => $after($join, 'preview_succeeded', 'd'))
            ->groupBy('j.source', 'j.entry_surface')
            ->selectRaw('j.source, j.entry_surface, COUNT(*) AS visible, COUNT(r.id) AS ready, COUNT(i.id) AS interacted,
                COUNT(p.id) AS submitted, COUNT(d.id) AS displayed,
                COUNT(i.id) FILTER (WHERE p.id IS NULL) AS interacted_without_submission,
                COUNT(p.id) FILTER (WHERE (d.occurred_at, d.id) > (p.occurred_at, p.id)) AS displayed_after_submission')
            ->get();

        $traffic = array_fill_keys(['visible', 'ready', 'interacted', 'submitted', 'displayed', 'interacted_without_submission', 'displayed_after_submission'], 0);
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

        $failures = (clone $events)->where('s.stage', 'preview_failed')
            ->leftJoin('signup_funnel_stages as recovered', fn ($join) => $after($join, 'preview_succeeded', 'recovered'))
            ->groupBy('s.reason')
            ->selectRaw('s.reason, COUNT(*) AS affected, COUNT(recovered.id) AS displayed_later')
            ->get()->all();

        [$home, $sitelinks] = $this->paidDeliveries($events, $end);

        return [
            'sydney_date' => $day->toDateString(),
            'activity' => $activity,
            'served_then_visible' => $confirmed,
            'paid_home_deliveries' => $home,
            'paid_sitelink_deliveries' => $sitelinks,
            'traffic' => $traffic,
            'by_source' => $bySource,
            'by_entry' => $byEntry,
            'preview_failures' => $failures,
            'agent_effectiveness' => app(AgentEffectiveness::class)->forDate($day->toDateString()),
        ];
    }

    /** Follow tagged homepage and sitelink deliveries across midnight. A campaign tag alone cannot establish a paid click. */
    private function paidDeliveries(Builder $events, string $end): array
    {
        $asOf = CarbonImmutable::now('UTC')->toIso8601String();
        // Each stage is unique per journey. Chain joins so a missing or out-of-order step stops this path.
        $after = fn ($join, string $stage, string $alias, string $prior) => $join
            ->on($alias.'.journey_id', '=', $prior.'.journey_id')
            ->where($alias.'.stage', $stage)
            ->whereRaw("({$alias}.occurred_at, {$alias}.id) > ({$prior}.occurred_at, {$prior}.id)")
            ->where($alias.'.occurred_at', '<=', $asOf);

        $rows = $events->where('s.stage', 'landing_view')
            ->where('s.occurred_at', '<=', $asOf)
            ->where(fn ($query) => $query->where('j.entry_surface', 'home_preview')
                ->orWhere(fn ($link) => $link->where('j.source', 'google')->where('s.reason', 'sitelink')))
            ->whereIn('j.source', ['google', 'meta'])
            ->where('j.campaign_key', '~', '^spectra_[1-9][0-9]{0,17}$')
            ->leftJoin('signup_funnel_stages as v', fn ($join) => $after($join, 'landing_visible', 'v', 's'))
            // Older builds can submit without recording readiness. Measure it independently.
            ->leftJoin('signup_funnel_stages as r', fn ($join) => $after($join, 'home_preview_ready', 'r', 'v'))
            ->leftJoin('signup_funnel_stages as p', fn ($join) => $after($join, 'preview_submitted', 'p', 'v'))
            ->leftJoin('signup_funnel_stages as d', fn ($join) => $after($join, 'preview_succeeded', 'd', 'p'))
            ->groupBy('j.source', 'j.campaign_key', 'j.entry_surface', 'j.entry_guide', 's.reason')
            ->selectRaw('j.source, j.campaign_key, j.entry_surface, j.entry_guide, s.reason, COUNT(*) AS served,
                COUNT(v.id) FILTER (WHERE v.occurred_at < ?) AS visible_same_day,
                COUNT(v.id) AS visible, COUNT(r.id) AS ready, COUNT(p.id) AS submitted, COUNT(d.id) AS displayed', [$end])
            ->get();

        $bySource = $byCampaign = [];
        foreach ($rows as $row) {
            $counts = [
                'served' => (int) $row->served,
                'visible_same_day' => (int) $row->visible_same_day,
                'visible' => (int) $row->visible,
                'ready' => (int) $row->ready,
                'submitted' => (int) $row->submitted,
                'displayed' => (int) $row->displayed,
            ];
            if ($row->reason === 'sitelink') {
                $byCampaign[$row->campaign_key][] = [
                    'entry_surface' => $row->entry_surface, 'entry_guide' => $row->entry_guide, ...$counts,
                ];
            } else {
                $bySource[$row->source][$row->campaign_key] = $counts;
            }
        }

        return [
            ['as_of' => $asOf, 'by_source' => $bySource],
            ['as_of' => $asOf, 'by_campaign' => $byCampaign],
        ];
    }
}
