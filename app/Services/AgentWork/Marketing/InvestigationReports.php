<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Outcomes\ActionPlan;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/** Derive progress from the original work, including approval, cancellation, failure and owner reviews. */
final readonly class InvestigationReports
{
    public function __construct(private InvestigationGoals $goals, private InvestigationBrief $brief, private AgentReader $reader, private FollowUpTasks $followUps) {}

    public function present(Customer $business, Collection $investigations, array $roster, bool $shared = false, ?int $reviewer = null): array
    {
        if ($investigations->isEmpty()) {
            return [];
        }
        $uuids = $investigations->flatMap(fn ($run) => array_column($run->delegations, 'work_uuid'))->filter()->unique();
        $items = AgentWorkItem::forCustomer($business)->whereIn('uuid', $uuids)->where('action', '!=', 'publish_tag')
            ->with(['events' => fn ($query) => $query->forCustomer($business)
                ->whereIn('event', ['completed', 'plan_created', 'plan_reviewed'])->latest('id')])
            ->get()->keyBy('uuid');
        $latest = AgentWorkItem::forCustomer($business)->whereIn('agent_hire_id', $items->pluck('agent_hire_id'))
            ->where('action', '!=', 'publish_tag')->whereIn('status', ['completed', 'partial', 'failed'])
            ->selectRaw('agent_hire_id, max(id) as last_id')->groupBy('agent_hire_id')->pluck('last_id', 'agent_hire_id');

        $receipts = $shared && $investigations->contains(fn ($run) => $run->agent_connection_id !== null || $run->marketing_plan_id !== null)
            ? AgentFollowUp::forCustomer($business)->whereIn('agent_work_item_id', $items->pluck('id'))
                ->get()->keyBy(fn ($task) => $task->agent_work_item_id.':'.$task->step)
            : collect();
        // Expose only the outcome of an explicitly linked action, never a preview, audience or account ID.
        if ($receipts->isNotEmpty()) {
            $actions = MarketingExecution::forCustomer($business)->whereIn('follow_up_uuid', $receipts->pluck('uuid'))
                ->whereNotNull('approved_at')->latest('id')->get(['follow_up_uuid', 'requested_by', 'channel', 'status', 'finished_at'])->groupBy('follow_up_uuid');
            foreach ($receipts as $receipt) {
                $receipt->setRelation('linkedActions', $actions->get($receipt->uuid, collect()));
            }
        }
        $result = [];
        foreach ($investigations as $run) {
            $tasks = $reports = [];
            // Direct MCP questions and owner-only plan reviews both support follow-ups.
            // A shared portal brief never receives review selections or receipts.
            $direct = $run->agent_connection_id !== null || $run->marketing_plan_id !== null;
            // PostgreSQL JSONB does not preserve the order shown in the team preview.
            foreach (InvestigationGoals::roles($run->goal) as $role) {
                if (! isset($run->delegations[$role])) {
                    continue; // An earlier investigation only covers the team at the time.
                }
                $ref = $run->delegations[$role];
                if ($run->marketing_plan_id !== null && $ref['status'] === 'excluded') {
                    continue;
                }
                $hire = $roster[$role]['hire'] ?? null;
                $item = $items->get($ref['work_uuid']);
                $work = $roster[$role]['work'] ?? null;
                $status = $this->status($ref, $hire, $work, $item, $latest);
                if ($shared && ! $direct && $ref['work_uuid'] && $status === 'stale') {
                    return []; // Consent or evidence changed after this brief was shared.
                }
                if ($status === 'completed' && $item && $hire) {
                    $report = $this->observations($item, $hire, $shared, $direct && $shared ? $run : null, $receipts);
                    if ($report === null) {
                        $status = 'partial';
                    } else {
                        $reports[$role] = $report;
                    }
                }
                $tasks[] = $this->goals->specialist($role) + [
                    'agent_uuid' => $hire?->uuid === $ref['agent_uuid'] ? $ref['agent_uuid'] : null,
                    'work_uuid' => $status === 'stale' ? null : $item?->uuid, 'status' => $status,
                    'finished_at' => $status === 'stale' ? null : $item?->getAttribute('finished_at')?->toIso8601ZuluString(),
                    'reused' => $ref['reused'],
                    ...($item && in_array($status, ['completed', 'partial', 'failed'], true) ? WebsiteCheck::flags($item) : []),
                    ...($direct && $shared && isset($reports[$role]) ? [
                        'period' => $item?->periodLabel(),
                        'metrics' => $this->reader->metrics($reports[$role]['metrics']),
                    ] : []),
                ];
            }
            if ($shared && ! $direct && ! $reports) {
                return [];
            }
            $statuses = array_column($tasks, 'status');
            $brief = $this->brief->compose($run->goal, $reports, $tasks, showReadings: $shared && $run->marketing_plan_id !== null);
            if (! $shared && $reviewer && $run->requested_by === $reviewer) {
                $brief['weekly'] = WeeklyDecision::present($business, $run, $reports, $tasks, $this->brief->ownerPriority($reports));
            }
            if ($shared) {
                // Preserve coverage and warnings, without naming any non-participants.
                $tasks = array_values(array_filter($tasks, static fn ($task) => $direct ? $task['agent_uuid'] : $task['work_uuid']));
                $roles = array_column($tasks, 'role');
                foreach ($brief['findings'] as $index => $finding) {
                    $brief['findings'][$index]['roles'] = array_values(array_intersect($finding['roles'], $roles));
                }
            }
            $result[] = [
                'uuid' => $run->uuid, 'goal' => $run->goal, 'label' => InvestigationGoals::label($run->goal),
                'created_at' => $run->created_at->toIso8601ZuluString(),
                'status' => match (true) {
                    array_intersect($statuses, ['queued', 'running']) !== [] => 'running',
                    array_intersect($statuses, ['awaiting_approval', 'waiting_for_data']) !== [] => 'waiting',
                    ! $reports => 'unavailable',
                    count($reports) < count($statuses) => 'partial',
                    default => 'completed',
                },
                'tasks' => $tasks,
                ...($shared && $run->marketing_plan_id !== null ? ['coverage' => array_count_values($statuses)] : []),
                ...($shared ? [] : ['objective' => $run->objective, 'share_with_ai' => $run->share_with_ai, 'via_mcp' => $run->agent_connection_id !== null]),
            ] + $brief;
        }

        return $result;
    }

    private function status(array $ref, ?AgentHire $hire, ?array $work, ?AgentWorkItem $item, Collection $latest): string
    {
        if (! $ref['work_uuid']) {
            return $ref['status'];
        }
        if (! $hire || ! $item || $hire->uuid !== $ref['agent_uuid'] || $item->agent_hire_id !== $hire->id
            || $hire->scope_version !== $ref['version'] || $item->scope_version !== $hire->scope_version
            || ! $work || $work['action'] !== $item->action || $work['target'] !== $item->target) {
            return 'stale';
        }
        if (in_array($item->status, AgentWorkItem::OPEN_STATUSES, true) && ! $item->deadline_at->isFuture()) {
            return 'expired';
        }
        if ($item->status === 'completed' && ($item->needs_refresh || ($item->revision && ! $item->is_current) || $latest->get($hire->id) !== $item->id
            || ! $item->getAttribute('finished_at')?->gte(now()->subWeek()))) {
            return 'stale';
        }

        return $item->status;
    }

    private function observations(AgentWorkItem $item, AgentHire $hire, bool $shared, ?AgentInvestigation $direct, Collection $receipts): ?array
    {
        $event = $item->events->firstWhere('event', 'completed');
        if (! $event?->evidence || ActionPlan::hasMissingImports($event->evidence)) {
            return null;
        }
        $public = ReportKnowledge::publicReport($event->evidence);
        $findings = array_map(static fn ($row) => Arr::only($row, ['title', 'severity']), $public['findings'] ?? []);
        $plan = $item->events->first(fn ($event) => in_array($event->event, ['plan_created', 'plan_reviewed'], true));

        $actions = $plan?->evidence['actions'] ?? [];
        if ($shared) {
            foreach ($actions as $i => $step) {
                $actions[$i] = $this->reader->step($step);
                if ($direct && isset($step['key'], $plan->evidence['revision'])) {
                    $offer = $this->followUps->offer($direct, $item, $hire->role, $step, $plan->evidence['revision'],
                        $receipts->get($item->id.':'.$step['key']));
                    if ($offer) {
                        $actions[$i]['follow_up'] = $offer;
                    }
                }
            }
        }

        return [
            'metrics' => array_map(static fn ($row) => Arr::only($row, ['label', 'value']), $public['metrics'] ?? []),
            'findings' => $findings, 'actions' => $actions,
            'revision' => $plan?->evidence['revision'] ?? null, 'period' => $item->periodLabel(),
            'incomplete' => $item->hasIncompleteInputs(),
            'started_at' => $item->getAttribute('started_at')?->toIso8601ZuluString(), 'finished_at' => $item->getAttribute('finished_at')?->toIso8601ZuluString(),
            'period_start' => $item->period_start, 'period_end' => $item->period_end, 'target' => $item->target,
            'timezone' => $hire->timezone,
        ];
    }
}
