<?php

namespace App\Jobs;

use App\Models\AgentFollowUp;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Marketing\DelegateFollowUps;
use App\Services\AgentWork\Marketing\FollowUpTasks;
use App\Services\AgentWork\Marketing\PlanFollowUps;
use App\Services\AgentWork\Marketing\PlanPermissions;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class RunAgentFollowUp implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $taskId) {}

    public function handle(FollowUpTasks $tasks): void
    {
        $context = $this->transition();
        if (! $context) {
            return;
        }
        try {
            // A slow provider must never hold the workspace locks.
            $result = $tasks->perform(...$context);
        } catch (WorkUnavailable) {
            $result = ['needs_input', [
                'summary' => 'The specialist could not verify the required source.',
                'evidence' => [], 'next_step' => 'Check the assigned data sources and request a fresh investigation.',
            ]];
        }
        $this->transition($result);
    }

    /** Revalidate before reading any provider data and again before retaining a result. */
    private function transition(?array $result = null): ?array
    {
        return DB::transaction(function () use ($result) {
            $business = Customer::lockForUpdate()->find($this->customerId);
            $task = AgentFollowUp::forCustomer($this->customerId)->where('status', $result ? 'running' : 'queued')
                ->lockForUpdate()->find($this->taskId);
            if (! $business || ! $task) {
                return null;
            }

            try {
                $context = $this->authorised($business, $task);
            } catch (AuthorizationException|ModelNotFoundException $e) {
                $context = null;
            } catch (HttpExceptionInterface $e) {
                if (! in_array($e->getStatusCode(), [403, 404], true)) {
                    throw $e;
                }
                $context = null;
            }
            if (! $context) {
                $task->status = 'cancelled';
            } elseif ($result) {
                [$task->status, $task->result] = $result;
            } else {
                $task->status = 'running';
            }
            if ($task->status !== 'running') {
                $task->finished_at = now()->toImmutable();
            }
            $task->save();
            if ($context) {
                $context[1]->record('follow_up_'.$task->status, null, ['task' => $task->uuid, 'step' => $task->step]);
            }
            Log::info('Marketing Manager follow-up', ['task' => $task->uuid, 'step' => $task->step, 'status' => $task->status]);

            return $context;
        });
    }

    private function authorised(Customer $business, AgentFollowUp $task): ?array
    {
        if ($task->created_at->lt(now()->subMinutes(15))) {
            return null;
        }
        $run = AgentInvestigation::forCustomer($business)->findOrFail($task->agent_investigation_id);
        $owner = User::findOrFail($task->approved_by);
        $delegate = app(DelegateFollowUps::class);
        ['hires' => $hires, 'brief' => $brief, 'automation' => $rules] = $delegate->review($owner, $business, $run, true);
        $row = collect($brief['priorities'] ?? [])->firstWhere('follow_up.task_uuid', $task->uuid);
        $tasks = app(FollowUpTasks::class);
        if (! $row || ! in_array($row['status'], $task->automatic ? ['proposed', 'approved'] : ['approved'], true)
            || $tasks->describe($row['role'], $task->step) !== $task->description) {
            return null;
        }
        $ref = $run->delegations[$row['role']];
        $hire = $hires->get($ref['agent_uuid']);
        if (! $hire || $hire->role !== $row['role']) {
            return null;
        }
        $hire->setRelation('customer', $business);
        $item = $hire->workItems()->forCustomer($business)->where('uuid', $ref['work_uuid'])
            ->lockForUpdate()->findOrFail($task->agent_work_item_id);
        $plan = ActionPlans::snapshot($item);
        // Approving another task from the same report is fine. Withdrawing and
        // reapproving this one in the action plan must not revive an old request.
        if (! $plan || $plan['revision'] < $task->plan_revision
            || $item->events()->forCustomer($business)->where('event', 'plan_reviewed')
                ->where('evidence->key', $task->step)->whereIn('evidence->decision', ['dismiss', 'implement', 'reopen'])
                ->get()->contains(fn ($event) => $event->evidence['revision'] > $task->plan_revision)) {
            return null;
        }
        if ($task->automatic) {
            $work = app(AgentWork::class)->investigationAction($hire);
            if (! $work || ! $run->marketing_plan_id || $run->automation_status !== 'processed'
                || $run->agent_connection_id || $run->share_with_ai || ! $run->planned_for
                || ! app(PlanPermissions::class)->allows($rules, $hire, $work, $task->step)
                || ! PlanFollowUps::observed($item, $plan, $task->step)) {
                return null;
            }
        }
        $report = $tasks->source($hire, $item);

        $applyRules = $task->automatic || ! empty($rules['blocked_terms']) || ! empty($rules['required_terms']);

        return $report ? [$hire, $item, $task->step, $report, $applyRules ? $rules : []] : null;
    }

    public function failed(?Throwable $exception): void
    {
        AgentFollowUp::forCustomer($this->customerId)->whereKey($this->taskId)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'failed', 'finished_at' => now()]);
    }
}
