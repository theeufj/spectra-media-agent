<?php

namespace App\Services\AgentWork\Marketing;

use App\Jobs\RunAgentFollowUp;
use App\Models\AgentConnection;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Only the original owner can commission a follow-up, including those suggested by a recurring plan. */
final readonly class DelegateFollowUps
{
    public function __construct(
        private MarketingManager $manager,
        private AgentTools $tools,
        private Connections $connections,
        private ActionPlans $plans,
        private BusinessKnowledge $knowledge,
        private FollowUpTasks $tasks,
        private MarketingPlans $schedules,
    ) {}

    /** Reuse the same authorisation at review, approval, worker start and completion, and linked live actions. */
    public function review(User $owner, Customer $business, AgentInvestigation $run, bool $lock = false): array
    {
        $this->tools->requireOwner($owner, $business);
        abort_unless($run->customer_id === $business->id && $run->requested_by === $owner->id, 404);
        $grant = null;
        if ($run->marketing_plan_id !== null) {
            abort_if($run->agent_connection_id !== null, 404);
            $plan = MarketingPlan::forCustomer($business)->where('user_id', $owner->id)
                ->where('status', 'active')->where('revision', $run->plan_revision)
                ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($run->marketing_plan_id);
            $selected = MarketingPlans::selected($this->schedules->roster($business, $lock), $plan->team);
            abort_unless(MarketingPlans::matches($plan, $business, $selected), 404);
            $hires = collect($selected)->pluck('hire')->keyBy('uuid');
            foreach ($run->delegations as $role => $ref) {
                if (! $ref['work_uuid']) {
                    continue;
                }
                $hire = $hires->get($ref['agent_uuid']);
                abort_unless($hire && $hire->role === $role && $hire->scope_version === $ref['version']
                    && in_array($hire->uuid.':'.$hire->scope_version, $plan->team, true), 404);
            }
            $brief = $this->manager->planBrief($business, $run, $selected);
        } else {
            // Ordinary portal investigations cannot use this route.
            abort_unless($run->agent_connection_id !== null, 404);
            $grant = AgentConnection::forCustomer($business)->active()->where('user_id', $owner->id)
                ->where('can_investigate', true)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($run->agent_connection_id);
            $grant->setRelation('owner', $owner)->setRelation('customer', $business);
            $hires = $lock ? $this->connections->hires($business, $grant, array_keys($run->delegations)) : collect();
            $brief = $this->manager->answer($grant, $run->uuid);
        }
        abort_unless($brief !== null, 404);
        if (array_column($brief['priorities'], 'follow_up')) {
            $brief['owner_review_url'] = route('agents.follow-ups.show', [$business, $run]);
        }

        return compact('brief', 'grant', 'hires');
    }

    public function approve(User $owner, Customer $customer, AgentInvestigation $run, array $selections): void
    {
        DB::transaction(function () use ($owner, $customer, $run, $selections) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            ['hires' => $hires, 'brief' => $brief] = $this->review($owner, $business, $run, true);

            // A double-click (or a retry after a lost response) must never start work again.
            $existing = AgentFollowUp::forCustomer($business)->where('agent_investigation_id', $run->id)
                ->whereIn('selection', $selections)->pluck('selection')->all();
            $pending = array_diff($selections, $existing);
            if (! $pending) {
                return;
            }
            $offered = collect($brief['priorities'])->pluck('follow_up.selection')->filter()->all();
            if (array_diff($pending, $offered)) {
                $this->outdated();
            }

            // Build the batch from the locked snapshots, never from a client-supplied agent or action.
            $approved = [];
            foreach ($hires as $hire) {
                $ref = $run->delegations[$hire->role] ?? null;
                if (! isset($ref['work_uuid']) || $ref['agent_uuid'] !== $hire->uuid) {
                    continue;
                }
                $hire->setRelation('customer', $business);
                $item = $hire->workItems()->forCustomer($business)->where('uuid', $ref['work_uuid'])->first();
                $plan = $item ? ActionPlans::snapshot($item) : null;
                if (! $plan) {
                    continue;
                }
                $revision = $plan['revision'];
                foreach ($plan['actions'] as $row) {
                    $key = $row['key'];
                    $description = $this->tasks->describe($hire->role, $key);
                    if (! $description) {
                        continue;
                    }
                    $id = $this->tasks->selection($run, $item, $plan['revision'], $key, $description);
                    if (! in_array($id, $pending, true)) {
                        continue;
                    }
                    if (! $this->source($hire, $item)) {
                        $this->outdated();
                    }
                    if ($row['status'] === 'proposed') {
                        $this->plans->decide($owner, $business, $item, $revision, $key, 'approve');
                        $revision++;
                    } elseif ($row['status'] !== 'approved') {
                        $this->outdated();
                    }
                    $task = AgentFollowUp::create([
                        'customer_id' => $business->id, 'agent_investigation_id' => $run->id,
                        'agent_work_item_id' => $item->id, 'approved_by' => $owner->id, 'step' => $key,
                        'selection' => $id, 'description' => $description, 'plan_revision' => $revision, 'status' => 'queued',
                    ]);
                    $item->record('follow_up_approved', $owner, ['task' => $task->uuid, 'step' => $key, 'investigation' => $run->uuid]);
                    $approved[] = $task;
                }
            }
            if (count($approved) !== count($pending)) {
                $this->outdated();
            }
            foreach ($approved as $task) {
                RunAgentFollowUp::dispatch($business->id, $task->id)->afterCommit();
            }
        });
    }

    private function outdated(): never
    {
        throw ValidationException::withMessages(['selections' => 'The report, permissions or recommendations changed. Review the current tasks and select again.']);
    }

    public function source(AgentHire $hire, AgentWorkItem $item): ?array
    {
        $plan = $this->plans->current($hire);
        if (! $plan || $plan['stale'] || $plan['work_uuid'] !== $item->uuid) {
            return null;
        }
        $report = $item->events()->forCustomer($hire->customer_id)->where('event', 'completed')->first()?->evidence;

        return $report && $this->knowledge->current($hire, $report['knowledge_sources'] ?? []) ? $report : null;
    }
}
