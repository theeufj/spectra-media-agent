<?php

namespace App\Services\Analytics;

use App\Services\SignupFunnel;
use App\Support\HelpArticles;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SignupFunnelReport
{
    private const PREVIEW_PATH = ['landing_visible', 'preview_succeeded', 'save_clicked', 'signup_completed', 'paid_subscription'];

    /**
     * These denominators describe observable routes. A visitor can skip the preview or
     * complete registration without the browser reporting every intermediate step.
     */
    private const TRANSITIONS = [
        'landing_view' => null,
        'landing_visible' => 'landing_view',
        'signup_cta_clicked' => 'landing_visible',
        'preview_started' => 'landing_visible',
        'preview_submitted' => 'preview_started',
        'preview_succeeded' => 'preview_submitted',
        'save_clicked' => 'preview_succeeded',
        'signup_viewed' => null,
        'signup_started' => 'signup_viewed',
        'signup_submitted' => 'signup_started',
        'signup_completed' => 'signup_submitted',
        'signup_saved_draft' => 'signup_completed',
        'email_verified' => 'signup_completed',
        'paid_subscription' => 'signup_completed',
    ];

    /** Shared base for visitor cohorts and event-date counts. The alias is supplied by the query author. */
    public function visitors(string $alias = 'j'): Builder
    {
        if (! preg_match('/\A[a-z][a-z0-9_]*\z/i', $alias)) {
            throw new \InvalidArgumentException('Invalid funnel table alias.');
        }

        return DB::table('signup_funnel_journeys', $alias)->whereNull($alias.'.exclusion_reason');
    }

    /** Count each journey on the Sydney day of its first mobile address error. Recovery may occur later. */
    public function mobileValidation(string $sydneyDate): array
    {
        $start = CarbonImmutable::parse($sydneyDate, 'Australia/Sydney')->startOfDay();
        $asOf = CarbonImmutable::now('UTC')->toIso8601String();
        // Each (journey_id, stage) is unique. A later milestone can only join through its prerequisite.
        $rows = $this->visitors()
            ->join('signup_funnel_stages as invalid', 'j.id', '=', 'invalid.journey_id')
            ->where(fn ($query) => $query->where('j.entry_surface', 'home_preview')
                ->orWhereExists(fn ($visit) => $visit->selectRaw('1')
                    ->from('signup_funnel_stages as home')
                    ->whereColumn('home.journey_id', 'invalid.journey_id')
                    ->where('home.stage', 'home_preview_viewed')
                    ->whereRaw('(home.occurred_at, home.id) < (invalid.occurred_at, invalid.id)')))
            ->where('invalid.stage', 'mobile_website_invalid')
            ->whereIn('invalid.reason', SignupFunnel::MOBILE_WEBSITE_VALIDATION_REASONS)
            ->where('invalid.occurred_at', '>=', $start->toIso8601String())
            ->where('invalid.occurred_at', '<', $start->addDay()->toIso8601String())
            ->where('invalid.occurred_at', '<=', $asOf)
            ->leftJoin('signup_funnel_stages as corrected', fn ($join) => $join
                ->on('corrected.journey_id', '=', 'invalid.journey_id')
                ->where('corrected.stage', 'mobile_website_corrected')
                ->whereRaw('(corrected.occurred_at, corrected.id) > (invalid.occurred_at, invalid.id)')
                ->where('corrected.occurred_at', '<=', $asOf))
            ->leftJoin('signup_funnel_stages as shown', fn ($join) => $join
                ->on('shown.journey_id', '=', 'corrected.journey_id')
                ->where('shown.stage', 'mobile_recovery_shown')
                ->whereRaw('(shown.occurred_at, shown.id) > (corrected.occurred_at, corrected.id)')
                ->where('shown.occurred_at', '<=', $asOf))
            ->groupBy('invalid.reason')
            ->select('invalid.reason')
            ->selectRaw('COUNT(*) AS affected, COUNT(corrected.id) AS corrected, COUNT(shown.id) AS displayed')
            ->get();

        $totals = ['affected' => 0, 'corrected' => 0, 'displayed' => 0];
        $byReason = array_fill_keys(SignupFunnel::MOBILE_WEBSITE_VALIDATION_REASONS, $totals);
        foreach ($rows as $row) {
            foreach (array_keys($totals) as $metric) {
                $count = (int) $row->{$metric};
                $byReason[$row->reason][$metric] = $count;
                $totals[$metric] += $count;
            }
        }

        return ['sydney_date' => $start->toDateString(), 'as_of' => $asOf, 'by_reason' => $byReason, 'totals' => $totals];
    }

    public function summary(array $filters = []): array
    {
        $asOf = CarbonImmutable::now('UTC');
        $end = isset($filters['funnel_to']) ? CarbonImmutable::parse($filters['funnel_to'], 'UTC') : $asOf;
        $start = isset($filters['funnel_from']) ? CarbonImmutable::parse($filters['funnel_from'], 'UTC') : $end->subDays(29);
        $source = $filters['funnel_source'] ?? null;
        $campaign = $filters['funnel_campaign'] ?? null;
        $entrySurface = $filters['funnel_entry_surface'] ?? null;

        // Keep the diagnostic counts on exactly the same entry window and filters.
        // Only the visitor query feeds any conversion metric or breakdown.
        $entries = fn (Builder $query): Builder => $query
            ->where('j.started_at', '>=', $start->startOfDay()->toIso8601String())
            ->where('j.started_at', '<', $end->startOfDay()->addDay()->toIso8601String())
            ->where('j.started_at', '<=', $asOf->toIso8601String())
            ->when($source, fn ($query) => $query->where('j.source', $source))
            ->when($campaign, fn ($query) => $query->where('j.campaign_key', $campaign))
            ->when($entrySurface !== null, fn ($query) => $query->where('j.entry_surface', $entrySurface === 'unspecified' ? null : $entrySurface));
        $cohort = $entries($this->visitors())
            ->select('id', 'entry_surface', 'started_at', 'source', 'entry_guide')
            ->selectRaw("COALESCE(entry_device, 'unknown') AS entry_device");

        $stages = DB::table('signup_funnel_stages as s')->where('s.occurred_at', '<=', $asOf->toIso8601String());
        // Stage times have second precision. Use recording order to resolve ties
        // so a Save observed before a preview cannot complete the preview path.
        $orderedStages = DB::query()->fromSub($cohort, 'j')
            ->leftJoinSub(clone $stages, 's', fn ($join) => $join
                ->on('s.journey_id', '=', 'j.id')->on('s.occurred_at', '>=', 'j.started_at'))
            ->select('j.id', 'j.entry_surface', 'j.entry_device', 'j.source', 'j.entry_guide', 's.stage')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY j.id ORDER BY s.occurred_at, s.id) AS step_order');
        $dimensions = ['s.id', 's.entry_surface', 's.entry_device', 's.source', 's.entry_guide'];
        $journeys = DB::query()->fromSub($orderedStages, 's')->groupBy($dimensions)->select($dimensions);
        $totals = ['COUNT(*) AS journeys'];
        foreach (self::TRANSITIONS as $stage => $baseline) {
            $journeys->selectRaw("MIN(s.step_order) FILTER (WHERE s.stage = ?) AS {$stage}", [$stage]);
            $totals[] = "COUNT({$stage}) AS {$stage}";
            if ($baseline !== null) {
                $totals[] = "COUNT(*) FILTER (WHERE {$baseline} <= {$stage}) AS paired_{$stage}";
            }
        }
        // The form can become interactive after the server-rendered page is visible.
        // Keep these diagnostics separate from the all-entry conversion path.
        $journeys->selectRaw("MIN(s.step_order) FILTER (WHERE s.stage = 'home_preview_ready') AS home_preview_ready");
        $totals[] = "COUNT(landing_view) FILTER (WHERE entry_surface = 'home_preview') AS home_served";
        $totals[] = "COUNT(*) FILTER (WHERE entry_surface = 'home_preview' AND landing_view < landing_visible) AS home_visible";
        $totals[] = "COUNT(*) FILTER (WHERE entry_surface = 'home_preview' AND landing_view < landing_visible AND landing_visible < home_preview_ready) AS home_ready";

        // A later event only advances the preview path if every prior event
        // was observed in order for that same session. Direct entry is independent.
        $sequence = 'landing_visible IS NOT NULL';
        foreach (self::PREVIEW_PATH as $index => $stage) {
            if ($index > 0) {
                $previous = self::PREVIEW_PATH[$index - 1];
                $sequence .= " AND {$previous} <= {$stage}";
            }
            $totals[] = "COUNT(*) FILTER (WHERE {$sequence}) AS path_{$stage}";
        }
        $totals[] = 'COUNT(*) FILTER (WHERE preview_succeeded <= signup_completed) AS signups_with_preview';
        $totals[] = "COUNT(*) FILTER (WHERE entry_surface = 'register') AS direct_entries";
        $totals[] = "COUNT(signup_completed) FILTER (WHERE entry_surface = 'register') AS direct_signups";
        $totals[] = "COUNT(*) FILTER (WHERE entry_surface = 'register' AND signup_completed <= paid_subscription) AS direct_paid";
        // All three breakdowns reuse the same journey order and observation cutoff.
        // Skip the null guide subtotal (other entry pages and pre-release journeys).
        $rows = DB::query()->fromSub($journeys, 'observed')->select('entry_device', 'source', 'entry_guide')
            ->selectRaw(implode(', ', $totals))
            ->groupByRaw('GROUPING SETS ((), (entry_device), (source), (entry_guide))')
            ->havingRaw('GROUPING(entry_guide) = 1 OR entry_guide IS NOT NULL')
            ->orderByDesc('path_landing_visible')->orderBy('source')->orderBy('entry_guide')->get();
        $counts = (array) $rows->first(fn ($row) => $row->entry_device === null && $row->source === null && $row->entry_guide === null);
        $bySource = [];
        $byGuide = [];
        $guideTitles = array_column(HelpArticles::index(), 'title', 'slug');
        foreach ($rows as $row) {
            $path = ['journeys' => (int) $row->journeys];
            foreach (self::PREVIEW_PATH as $stage) {
                $path[$stage] = (int) $row->{'path_'.$stage};
            }
            if ($row->source !== null && isset(SignupFunnel::SOURCE_LABELS[$row->source])) {
                $bySource[$row->source] = $path;
            }
            if ($row->entry_guide !== null && isset($guideTitles[$row->entry_guide])) {
                $byGuide[$row->entry_guide] = ['title' => $guideTitles[$row->entry_guide], ...$path];
            }
        }
        $byDevice = [];
        foreach ($rows->whereNotNull('entry_device') as $row) {
            $byDevice[$row->entry_device] = [
                'journeys' => (int) $row->journeys,
                'preview_submitted' => (int) $row->preview_submitted,
                'preview_succeeded' => (int) $row->preview_succeeded,
                'paired_preview_succeeded' => (int) $row->paired_preview_succeeded,
                'signup_saved_draft' => (int) $row->signup_saved_draft,
                'signup_completed' => (int) $row->signup_completed,
            ];
        }

        $previewPath = [];
        $previousCount = null;
        foreach (self::PREVIEW_PATH as $stage) {
            $reached = (int) $counts['path_'.$stage];
            $missing = $previousCount === null ? null : $previousCount - $reached;
            $previewPath[$stage] = [
                'reached' => $reached,
                'previous' => $previousCount,
                'missing' => $missing,
                'dropoff_percent' => $previousCount > 0 ? round(100 * $missing / $previousCount, 1) : null,
            ];
            $previousCount = $reached;
        }
        $steps = [];
        foreach (self::TRANSITIONS as $stage => $baseline) {
            $base = (int) $counts[$baseline ?? 'journeys'];
            $reached = (int) $counts[$stage];
            $paired = $baseline === null ? $reached : (int) $counts['paired_'.$stage];
            $steps[$stage] = [
                'reached' => $reached,
                'baseline' => $baseline,
                'baseline_count' => $base,
                'both' => $paired,
                'missing' => $base - $paired,
                'dropoff_percent' => $base > 0 ? round(100 * ($base - $paired) / $base, 1) : null,
            ];
        }

        $reasons = [...SignupFunnel::CLIENT_REASONS, 'email_taken', 'captcha'];
        $placeholders = implode(', ', array_fill(0, count($reasons), '?'));
        $failures = $stages->joinSub($cohort, 'j', 'j.id', '=', 's.journey_id')
            ->whereColumn('s.occurred_at', '>=', 'j.started_at')
            ->whereIn('s.stage', ['preview_failed', 'signup_failed'])
            ->select('s.stage')
            ->selectRaw("CASE WHEN s.reason IN ({$placeholders}) THEN s.reason ELSE 'unknown' END AS safe_reason", $reasons)
            ->selectRaw('COUNT(DISTINCT s.journey_id) AS journeys')
            ->groupBy('s.stage', 'safe_reason')->orderBy('s.stage')->orderBy('safe_reason')
            ->get()->map(fn ($row) => [
                'stage' => $row->stage,
                'reason' => $row->safe_reason,
                'journeys' => (int) $row->journeys,
            ])->all();

        $observed = $this->visitors()->where('started_at', '<=', $asOf->toIso8601String());
        $campaigns = (clone $observed)
            ->where('campaign_key', '~', '^spectra_[1-9][0-9]{0,17}$')
            ->distinct()->orderBy('campaign_key')->pluck('campaign_key')->all();

        $firstObserved = $observed->min('started_at');

        return [
            'filters' => [
                'funnel_from' => $start->toDateString(),
                'funnel_to' => $end->toDateString(),
                'funnel_source' => $source,
                'funnel_campaign' => $campaign,
                'funnel_entry_surface' => $entrySurface,
            ],
            'first_observed_at' => $firstObserved ? CarbonImmutable::parse($firstObserved)->utc()->toIso8601String() : null,
            'as_of' => $asOf->toIso8601String(),
            'campaigns' => $campaigns,
            'journeys' => (int) $counts['journeys'],
            'excluded' => $this->excluded($entries(DB::table('signup_funnel_journeys as j')), $asOf),
            'homepage_delivery' => [
                'served' => (int) $counts['home_served'],
                'visible' => (int) $counts['home_visible'],
                'ready' => (int) $counts['home_ready'],
            ],
            'by_device' => $byDevice,
            'source_labels' => SignupFunnel::SOURCE_LABELS,
            'by_source' => $bySource,
            'by_guide' => $byGuide,
            'preview_path' => $previewPath,
            'direct_entry' => [
                'journeys' => (int) $counts['direct_entries'],
                'registrations' => (int) $counts['direct_signups'],
                'paid' => (int) $counts['direct_paid'],
            ],
            'other_paths' => [
                'registrations' => $steps['signup_completed']['reached'] - $previewPath['signup_completed']['reached'],
                'paid' => $steps['paid_subscription']['both'] - $previewPath['paid_subscription']['reached'],
            ],
            'steps' => $steps,
            'signups_with_preview' => (int) $counts['signups_with_preview'],
            'signups_without_observed_preview' => $steps['signup_completed']['reached'] - (int) $counts['signups_with_preview'],
            'failures' => $failures,
        ];
    }

    private function excluded(Builder $entries, CarbonImmutable $asOf): array
    {
        $counts = array_fill_keys(['bot', 'internal_test'], ['journeys' => 0, 'landing_visible' => 0]);
        // Unique (journey_id, stage) means at most one matching visibility event.
        $rows = $entries->whereIn('j.exclusion_reason', array_keys($counts))
            ->leftJoin('signup_funnel_stages as visible', fn ($join) => $join
                ->on('visible.journey_id', '=', 'j.id')
                ->where('visible.stage', 'landing_visible')
                ->on('visible.occurred_at', '>=', 'j.started_at')
                ->where('visible.occurred_at', '<=', $asOf->toIso8601String()))
            ->groupBy('j.exclusion_reason')
            ->select('j.exclusion_reason')
            ->selectRaw('COUNT(*) AS journeys, COUNT(visible.id) AS landing_visible')
            ->get();
        foreach ($rows as $row) {
            $counts[$row->exclusion_reason] = [
                'journeys' => (int) $row->journeys,
                'landing_visible' => (int) $row->landing_visible,
            ];
        }

        return $counts;
    }
}
