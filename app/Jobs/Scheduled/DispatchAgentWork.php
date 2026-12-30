<?php

namespace App\Jobs\Scheduled;

use App\Jobs\RunAgentFollowUp;
use App\Jobs\RunAgentWork;
use App\Jobs\RunMarketingPlan;
use App\Jobs\SyncAgentDocument;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\NativeImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchAgentWork implements ShouldQueue
{
    use Queueable;

    public int $timeout = 100;

    public int $tries = 2;

    public function handle(AgentWork $work, AgentCatalogue $catalogue): void
    {
        if (! config('agent_work.enabled')) {
            return;
        }

        \App\Jobs\ExecuteMarketingAction::expire();
        app(NativeImports::class)->dispatchDue();
        SyncAgentDocument::dispatchDue();

        // Recover lost dispatches and interrupted workers, without rerunning
        // a provider call whose outcome is unknown. Claims are exclusive.
        AgentFollowUp::whereIn('status', ['queued', 'running'])->where('created_at', '<=', now()->subMinutes(5))
            ->eachById(function (AgentFollowUp $task) {
                try {
                    if ($task->created_at->lt(now()->subMinutes(15))) {
                        AgentFollowUp::forCustomer($task->customer_id)->whereKey($task->id)
                            ->whereIn('status', ['queued', 'running'])->update(['status' => 'expired', 'finished_at' => now()]);
                    } elseif ($task->status === 'queued') {
                        RunAgentFollowUp::dispatch($task->customer_id, $task->id);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

        AgentWorkItem::whereIn('agent_hire_id', AgentHire::where('operator_managed', true)->select('id'))
            ->whereIn('status', AgentWorkItem::OPEN_STATUSES)
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->eachById(function (AgentWorkItem $item) use ($catalogue, $work) {
                try {
                    if (! $catalogue->enabledFor($item->customer_id)) {
                        return;
                    }
                    if ($item->status === 'queued' && $item->deadline_at->isFuture()) {
                        RunAgentWork::enqueue($item);
                    } elseif ($item->status === 'waiting_for_data' && $item->deadline_at->isFuture()) {
                        if ($ready = $work->revisit($item)) {
                            RunAgentWork::enqueue($ready);
                        }
                    } elseif ($item->status === 'running' || ! $item->deadline_at->isFuture()) {
                        $this->expire($item);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

        AgentWorkItem::where('needs_refresh', true)->whereNotNull('period_end')
            ->whereIn('agent_hire_id', AgentHire::where('status', 'active')->where('recurrence', '!=', 'manual')->select('id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('agent_work_items as later')
                ->whereColumn('later.agent_hire_id', 'agent_work_items.agent_hire_id')
                ->whereColumn('later.period_start', 'agent_work_items.period_start')
                ->whereColumn('later.period_end', 'agent_work_items.period_end')
                ->whereColumn('later.id', '>', 'agent_work_items.id'))
            ->eachById(function (AgentWorkItem $item) use ($work) {
                try {
                    if ($replacement = $work->revisit($item)) {
                        RunAgentWork::enqueue($replacement);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

        AgentHire::where('operator_managed', true)->where('status', 'active')
            ->where('next_run_at', '<=', now())->eachById(function (AgentHire $hire) use ($work) {
                try {
                    if ($item = $work->due($hire)) {
                        RunAgentWork::enqueue($item);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });

        RunMarketingPlan::dispatchDue();
        \App\Models\Customer::agentBusinesses()->whereNotNull('agent_recovery_admin_id')->select('id')
            ->eachById(function ($business) {
                try {
                    \App\Jobs\RecoverAgentDelivery::dispatch($business->id);
                } catch (Throwable $e) {
                    report($e);
                }
            });
        \App\Services\AgentWork\DeliveryHealth::heartbeat();
    }

    private function expire(AgentWorkItem $snapshot): void
    {
        DB::transaction(function () use ($snapshot) {
            $hire = AgentHire::forCustomer($snapshot->customer_id)->lockForUpdate()->find($snapshot->agent_hire_id);
            $item = $hire?->workItems()->where('status', $snapshot->status)->lockForUpdate()->find($snapshot->id);
            if (! $item) {
                return;
            }
            $item->status = 'failed';
            $message = $item->action === 'publish_tag' && $snapshot->status === 'running'
                ? 'The GTM worker stopped. Confirm the live version before considering another change.'
                : 'The request expired or the worker stopped. Request a fresh run.';
            $item->failure = (new \App\Services\Agents\AgentIssue('expired', $message))->toArray();
            $item->finished_at = now();
            $item->save();
            $item->record('failed', null, ['code' => 'expired']);
        });
    }
}
