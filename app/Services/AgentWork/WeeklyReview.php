<?php

namespace App\Services\AgentWork;

use App\Models\AgentWeeklyReview;
use App\Models\AgentWorkEvent;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Outcomes\ActionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Calendar weeks use the business clock. Report counts never turn into estimated labour savings. */
final readonly class WeeklyReview
{
    public function __construct(private AgentCatalogue $catalogue, private DeliveryCosts $costs) {}

    public function week(Customer $business, ?string $date): CarbonImmutable
    {
        $now = CarbonImmutable::today($business->timezone ?: 'UTC')->startOfWeek(CarbonImmutable::MONDAY);
        $week = $date ? CarbonImmutable::parse($date, $now->timezone) : $now;
        abort_if(! $week->isMonday() || $week->gt($now) || $week->lt($now->subWeeks(52)), 404);

        return $week;
    }

    public function page(Customer $business, CarbonImmutable $week, bool $operator): array
    {
        $current = $this->week($business, null);
        $url = route($operator ? 'admin.agents.weekly-review' : 'agents.weekly-review.show', $business);
        $start = $week->subWeeks(3);
        $entries = AgentWeeklyReview::forCustomer($business)->where('week_start', '>=', $start->toDateString())
            ->where('week_start', '<=', $week->toDateString())->orderByDesc('revision')->get()->groupBy('week_start');
        $activity = $this->activity($business, $start, $week->addWeek());
        $weeks = [];
        $roles = [];
        $previous = null;
        for ($day = $start; $day->lte($week); $day = $day->addWeek()) {
            $key = $day->toDateString();
            $roles = array_values($activity[$key] ?? []);
            $previous = $entries->get($key)?->first();
            $weeks[] = $this->result($day, $day->lt($current), $roles, $previous) + ['available' => $day->gte($current->subWeeks(52))];
        }

        $complete = count(array_filter($weeks, fn ($row) => $row['comparable']));
        $baseline = array_sum(array_column($weeks, 'baseline'));
        $human = array_sum(array_column($weeks, 'human'));

        return [
            'business' => $business->only(['uuid', 'name']) + ['timezone' => $week->timezoneName],
            'workspaceUrl' => route($operator ? 'admin.agents.show' : 'agents.workspace', $business),
            'operator' => $operator, 'reviewUrl' => $url,
            'current' => $current->toDateString(),
            'previous' => $week->gt($current->subWeeks(52)) ? $week->subWeek()->toDateString() : null,
            'next' => $week->lt($current) ? $week->addWeek()->toDateString() : null,
            'weeks' => $weeks, 'agents' => $roles,
            'entry' => $previous ? ['revision' => $previous->revision, 'values' => $previous->assessment] : null,
            ...($operator ? ['deliveryCosts' => $this->costs->page($business, $week, $previous, array_sum(array_column($roles, 'staff')))] : []),
            'pilot' => [
                'weeks' => $complete,
                'result' => $complete < 4 ? null : self::score($baseline, $human),
            ],
        ];
    }

    private static function score(int $baseline, int $actual): array
    {
        return [
            'baseline' => $baseline, 'human' => $actual,
            'saved' => $baseline - $actual,
            // Never round an almost-passing result up to 80%.
            'percent' => (int) floor(100 * ($baseline - $actual) / $baseline),
            'met' => $actual * 5 <= $baseline,
        ];
    }

    private function result(CarbonImmutable $week, bool $closed, array $roles, ?AgentWeeklyReview $review): array
    {
        $entry = $review?->assessment;
        $reports = array_sum(array_column($roles, 'reports'));
        $staff = array_sum(array_column($roles, 'staff'));
        $issues = array_sum(array_column($roles, 'issues'));
        $baseline = (int) ($entry['baseline'] ?? 0);
        $human = $staff + array_sum(Arr::only($entry ?? [], ['delivery', 'review', 'rework', 'upkeep']));
        $pending = $closed ? $this->reviewPending($week, $review, $staff, $reports, $issues) : 'Week in progress';
        $reason = $pending ?? match (true) {
            ! $reports => 'No usable reports',
            $entry['accepted'] !== $entry['due'] => 'Incomplete delivery',
            ! $entry['quality'] => 'Quality or deadline missed',
            ! $entry['safe'] => 'Critical incident recorded',
            default => null,
        };

        return [
            'week' => $week->toDateString(),
            'label' => $week->format('j M').' – '.$week->addDays(6)->format('j M Y'),
            'staff' => $staff, 'reports' => $reports, 'issues' => $issues,
            'baseline' => $baseline, 'human' => $human,
            'comparable' => ! $reason, 'reason' => $reason,
            'score' => $reason ? null : self::score($baseline, $human),
        ];
    }

    /** A reviewed delivery can miss its target. Only absent or stale decisions need another review. */
    private function reviewPending(CarbonImmutable $week, ?AgentWeeklyReview $review, int $staff, int $reports, int $issues): ?string
    {
        $entry = $review?->assessment;

        return match (true) {
            ! $entry => 'Awaiting review',
            $review->timezone !== $week->timezoneName => 'Time zone changed',
            $review->created_at->lt($week->addWeek()->utc()) => 'Week ended · confirm review',
            $entry['staff'] !== $staff || $entry['reports'] !== $reports || $entry['issues'] !== $issues => 'Activity changed · review again',
            default => null,
        };
    }

    /** @return array<string, string> Closed weeks that still need a current owner decision. */
    public function pending(Customer $business, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $reviews = AgentWeeklyReview::forCustomer($business)->whereBetween('week_start', [$from->toDateString(), $until->subDay()->toDateString()])
            ->orderBy('revision')->get()->keyBy('week_start');
        $activity = $reviews->isEmpty() ? [] : $this->activity($business, $from, $until);
        $pending = [];
        for ($week = $from; $week->lt($until); $week = $week->addWeek()) {
            $key = $week->toDateString();
            $roles = $activity[$key] ?? [];
            $reason = $this->reviewPending($week, $reviews->get($key), array_sum(array_column($roles, 'staff')),
                array_sum(array_column($roles, 'reports')), array_sum(array_column($roles, 'issues')));
            if ($reason !== null) {
                $pending[$key] = $reason;
            }
        }

        return $pending;
    }

    /** Only counts may leave this service. Exclude private plans, action payloads, and credentials. */
    private function activity(Customer $business, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $hires = $business->agentHires()->where('operator_managed', true)->get(['id', 'uuid', 'role'])->keyBy('id');
        $activity = [];
        $add = function ($time, $hireId, string $field, int $count) use (&$activity, $from, $hires) {
            $date = $time->setTimezone($from->timezone)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $hire = $hires->get($hireId);
            $activity[$date][$hireId] ??= [
                'name' => $this->catalogue->name($hire->role), 'uuid' => $hire->uuid,
                'reports' => 0, 'issues' => 0, 'staff' => 0,
            ];
            $activity[$date][$hireId][$field] += $count;
        };

        $work = AgentWorkItem::forCustomer($business)->whereIn('agent_hire_id', $hires->keys())
            ->where('finished_at', '>=', $from->utc())->where('finished_at', '<', $until->utc())
            ->whereIn('status', ['completed', 'partial', 'failed'])->where('action', '!=', 'publish_tag')
            ->select(['id', 'agent_hire_id', 'finished_at', 'status', 'revision', 'is_current', 'needs_refresh'])
            ->with(['events' => fn ($q) => $q->where('customer_id', $business->id)->where('event', 'completed')->select(['agent_work_item_id', 'evidence'])]);
        foreach ($work->lazyById(100) as $item) {
            $report = $item->events->first()?->evidence;
            $usable = $item->status === 'completed' && ! empty($report['title']) && ! ActionPlan::hasMissingImports($report)
                && ! $item->needs_refresh && (! $item->revision || $item->is_current);
            $add($item->getAttribute('finished_at'), $item->agent_hire_id, $usable ? 'reports' : 'issues', 1);
        }

        // Charge all staff time to the week it was logged, including work on older or failed reports.
        $logged = AgentWorkEvent::forCustomer($business)->join('agent_work_items as work', 'work.id', '=', 'agent_work_events.agent_work_item_id')
            ->where('work.customer_id', $business->id)->whereIn('work.agent_hire_id', $hires->keys())
            ->where('agent_work_events.created_at', '>=', $from->utc())->where('agent_work_events.created_at', '<', $until->utc())
            ->whereNotNull('staff_minutes')->get(['work.agent_hire_id', 'agent_work_events.created_at', 'staff_minutes']);
        foreach ($logged as $event) {
            $add($event->created_at, $event->getAttribute('agent_hire_id'), 'staff', $event->staff_minutes);
        }

        return $activity;
    }

    public function saveCosts(User $admin, Customer $business, array $data): void
    {
        DB::transaction(function () use ($admin, $business, $data) {
            $locked = Customer::lockForUpdate()->findOrFail($business->id);
            $week = $this->week($locked, $data['week']);
            $review = AgentWeeklyReview::forCustomer($locked)->where('week_start', $data['week'])->latest('revision')->first();
            $roles = $this->activity($locked, $week, $week->addWeek())[$data['week']] ?? [];
            $this->costs->save($admin, $locked, $week, $review, array_sum(array_column($roles, 'staff')), $data);
        });
    }

    public function save(User $owner, Customer $business, array $data): void
    {
        DB::transaction(function () use ($owner, $business, $data) {
            $locked = Customer::lockForUpdate()->findOrFail($business->id);
            app(AgentTools::class)->requireOwner($owner, $locked);
            $week = $this->week($locked, $data['week']);
            $current = AgentWeeklyReview::forCustomer($locked)->where('week_start', $data['week'])->max('revision') ?? 0;
            $roles = $this->activity($locked, $week, $week->addWeek())[$data['week']] ?? [];
            if ((int) $current !== (int) $data['revision'] || $week->timezoneName !== $data['timezone']
                || array_sum(array_column($roles, 'issues')) !== (int) $data['issues']
                || array_sum(array_column($roles, 'reports')) !== (int) $data['reports']
                || array_sum(array_column($roles, 'staff')) !== (int) $data['staff']) {
                throw ValidationException::withMessages(['week' => 'Activity or the review has changed. Reload this week before saving.']);
            }
            $assessment = array_map('intval', Arr::except($data, ['week', 'revision', 'timezone']));
            AgentWeeklyReview::create([
                'customer_id' => $locked->id, 'user_id' => $owner->id, 'week_start' => $data['week'],
                'timezone' => $week->timezoneName, 'revision' => $current + 1, 'assessment' => $assessment,
            ]);
        });
    }
}
