<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\PlanBudgetGuard;
use Illuminate\Support\Arr;

final readonly class PlanWorkspace
{
    public function __construct(
        private MarketingPlans $plans,
        private InvestigationGoals $goals,
        private InvestigationReports $reports,
        private Destinations $destinations,
        private PlanPermissions $permissions,
        private PlanBudgetGuard $budgetGuard,
    ) {}

    public function page(Customer $business, User $owner): array
    {
        $plan = MarketingPlan::forCustomer($business)->first();
        $other = $plan && $plan->user_id !== $owner->id;
        $replace = $other && ! $this->plans->hasApprover($plan, $business);
        $roster = $this->plans->roster($business);
        $agents = [];
        foreach (InvestigationGoals::teamRoles('overview', $roster) as $role) {
            $entry = $roster[$role] ?? null;
            $agents[] = $this->goals->specialist($role) + [
                'ref' => $entry ? MarketingPlans::ref($entry['hire']) : null,
                'actions' => array_map(fn ($action) => Arr::except($action, 'steps'), $this->permissions->options($entry)),
                'available' => isset($entry['work']), 'mode' => $entry['work']['mode'] ?? 'blocked',
            ];
        }

        return [
            'business' => $business->only(['uuid', 'name']) + ['timezone' => $business->timezone ?: 'UTC', 'currency' => $business->billingCurrency()],
            'planUrl' => route('agents.marketing-plan.show', $business),
            'workspaceUrl' => route('agents.workspace', $business),
            'contentUrl' => route('agents.content.index', $business),
            'executionUrl' => $this->destinations->options($business) ? route('agents.execution.index', $business) : null,
            'budgetTarget' => ($roster['paid_media_manager']['work']['mode'] ?? null) === 'automatic' ? $this->budgetGuard->option($business) : null,
            'agents' => $agents,
            'goals' => array_map(fn ($key) => ['key' => $key, 'label' => InvestigationGoals::label($key),
                'roles' => InvestigationGoals::teamRoles($key, $roster), 'description' => $this->goals->preview($key, $roster)['description']], InvestigationGoals::keys()),
            'otherOwner' => $other && ! $replace, 'replacementRevision' => $replace ? $plan->revision : null,
            'plan' => $plan && ! $other ? $this->present($business, $owner, $plan, $roster) : null,
        ];
    }

    private static function decimal(?int $number): ?string
    {
        return $number === null ? null : sprintf('%d.%02d', intdiv($number, 100), $number % 100);
    }

    private function present(Customer $business, User $owner, MarketingPlan $plan, array $roster): array
    {
        $settings = $plan->settings;
        $selected = MarketingPlans::selected($roster, $plan->team);
        $mine = $plan->user_id === $owner->id;
        $matches = $this->permissions->matches($plan, $business, $selected);
        $active = $mine && $plan->status === 'active' && $matches;
        $runs = $plan->runs()->forCustomer($business)->where('requested_by', $owner->id)->latest('id')->limit(13)->get();
        $briefs = $this->reports->present($business, $runs, $selected, shared: true);
        $budgetResults = $this->budgetGuard->results($business, $runs);
        $queue = $history = [];
        $attention = 0;
        $workspace = route('agents.workspace', $business);
        $items = AgentWorkItem::forCustomer($business)->where('status', 'awaiting_approval')->where('deadline_at', '>', now())
            ->whereIn('uuid', $runs->flatMap(fn ($run) => array_column($run->delegations, 'work_uuid'))->filter()->unique())
            ->get(['uuid', 'deadline_at'])->keyBy('uuid');
        foreach ($runs as $i => $run) {
            $brief = $briefs[$i];
            $current = $active && $run->plan_revision === $plan->revision;
            $review = $current ? route('agents.follow-ups.show', [$business, $run]) : null;
            $refs = array_filter($run->delegations, fn ($ref) => $ref['status'] !== 'excluded');
            // A finished job can still lack required imports. Only count reports usable by the manager.
            $coverage = $brief['coverage'];
            $stale = $coverage['stale'] ?? 0;
            foreach ($refs as $role => $ref) {
                $item = $items->get($ref['work_uuid']);
                if ($current && $item) {
                    $agent = $this->goals->specialist($role);
                    $queue[$item->uuid] = ['title' => $agent['task'], 'agent' => $agent['name'], 'status' => 'awaiting_approval', 'outcome' => null,
                        'due_at' => $item->deadline_at->toIso8601ZuluString(), 'review_url' => $workspace.'#hire-'.$ref['agent_uuid'], 'rank' => 0];
                }
            }
            $history[] = Arr::only($brief, ['uuid', 'goal', 'label']) + [
                'status' => $stale && $stale === count($refs) ? 'archived' : $brief['status'],
                'outdated' => $stale, 'incomplete' => $coverage['partial'] ?? 0,
                'date' => $run->planned_for, 'reason' => $run->plan_reason, 'content_results' => $run->content_results,
                'budget_result' => $budgetResults[$run->id] ?? null,
                'automation' => $run->automation_status ? [
                    'status' => $run->automation_status, 'assigned' => $run->automation_results['assigned'] ?? 0,
                    'review' => $run->automation_results['review'] ?? 0,
                ] : null,
                'review_url' => $review, 'completed' => $coverage['completed'] ?? 0, 'total' => count($refs), 'priorities' => count($brief['priorities'])];
            // A complete investigation can still have a blocked draft, check or live action.
            $needsReview = in_array($brief['status'], ['partial', 'unavailable', 'waiting'], true)
                || in_array($budgetResults[$run->id] ?? null, ['blocked', 'expired', 'unconfirmed'], true)
                || ($current && ($run->automation_status === 'expired'
                    || array_diff($run->content_results ?? [], ['drafted'])
                    || array_any($brief['priorities'], fn ($row) => in_array($row['follow_up']['status'] ?? null,
                        ['needs_input', 'failed', 'expired', 'cancelled'], true))));
            $attention += (int) $needsReview;
            if (! $current) {
                continue;
            }
            foreach ($brief['priorities'] as $row) {
                $follow = $row['follow_up'] ?? null;
                $status = $row['status'] === 'implemented' ? 'implemented' : ($follow['status'] ?? $row['status']);
                $key = $row['role'].':'.$row['title'];
                $queue[$key] ??= Arr::only($row, ['metric', 'baseline', 'current']) + [
                    'title' => $row['title'], 'agent' => $this->goals->specialist($row['role'])['name'],
                    'automatic' => $follow['automatic'] ?? false, 'reason' => $follow['reason'] ?? null,
                    'status' => $status, 'outcome' => $row['outcome'] ?? null, 'due_at' => $row['due_at'] ?? null,
                    'review_url' => $follow ? $review : $workspace.'#hire-'.$refs[$row['role']]['agent_uuid'],
                    'rank' => ($row['outcome'] ?? null) === 'worsened' || in_array($status, ['needs_input', 'expired', 'failed'], true) ? 0 : ($row['focused'] ? 1 : 1 + $row['priority']),
                ];
            }
        }
        $queue = collect($queue)->sortBy([['rank', 'asc'], ['due_at', 'asc']])->values();
        $insights = [];
        $budget = $settings['budget_cents'];
        $margin = $settings['margin_bps'];
        if ($budget !== null && $margin) {
            $sales = intdiv($budget * 10000 + $margin - 1, $margin);
            $insights[] = 'At the stated margin, covering the full monthly budget requires '.$settings['currency'].' '.self::decimal($sales).' in incremental revenue before other costs.';
        }
        if ($budget !== null) {
            $insights[] = 'The budget is a planning assumption. It does not set spend limits or authorise a campaign.';
        }
        $late = $queue->filter(fn ($row) => $row['due_at'] && $row['due_at'] < now()->toIso8601ZuluString()
            && in_array($row['status'], ['awaiting_approval', 'proposed', 'approved'], true))->count();
        if ($late) {
            $insights[] = 'This plan has '.$late.' overdue '.($late === 1 ? 'item' : 'items').'. Review the evidence before proceeding.';
        }

        return [
            'status' => $plan->status, 'revision' => $plan->revision, 'reason' => $plan->reason,
            'next_at' => $plan->next_at?->toIso8601ZuluString(), 'can_edit' => $mine, 'access_changed' => ! $matches, 'can_run' => $active && $this->plans->canRun($plan),
            'settings' => Arr::only($settings, ['objective', 'offer', 'goal', 'period', 'weekday', 'hour', 'promotions', 'channels', 'automation', 'budget_guard']) + [
                'team' => $plan->team, 'budget' => self::decimal($budget), 'margin_percent' => self::decimal($margin)],
            'calendar' => $this->plans->schedule($plan, $selected), 'runs' => $history, 'insights' => $insights,
            'queue' => $queue->map(fn ($row) => Arr::except($row, 'rank'))->all(),
            'summary' => [
                'completed' => collect($history)->where('status', 'completed')->count(),
                'attention' => $attention,
                'awaiting' => $queue->whereIn('status', ['awaiting_approval', 'proposed'])->count(),
            ],
        ];
    }
}
