<?php

namespace App\Services\AgentWork;

use App\Jobs\RunAgentWork;
use App\Models\AgentDeliveryIssue;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Opt-in only. The existing support ticket is the idempotency boundary for one incident. */
final readonly class DeliveryRecovery
{
    public function __construct(private DeliveryQueue $queue, private AgentWork $work) {}

    public static function prefix(Customer $business): string
    {
        return 'recovery:'.$business->agent_recovery_admin_id.':'.$business->agent_recovery_enabled_at?->timestamp.':';
    }

    public static function authorised(?Customer $business, AgentWorkItem $item): bool
    {
        return $business && $business->agent_recovery_admin_id && $business->agent_recovery_enabled_at
            && str_starts_with($item->request_key, self::prefix($business))
            && User::admins()->contains('id', $business->agent_recovery_admin_id);
    }

    public function process(int $customerId): void
    {
        if (! config('agent_work.enabled')) {
            return;
        }
        DB::transaction(function () use ($customerId) {
            $business = Customer::agentBusinesses()->whereNotNull('agent_recovery_admin_id')
                ->whereNotNull('agent_recovery_enabled_at')->lockForUpdate()->find($customerId);
            if (! $business || ! User::admins()->contains('id', $business->agent_recovery_admin_id)) {
                return;
            }

            // As in manual delivery, lock the business before the assignments and
            // rederive open issues from work. No external reads or writes here.
            $hires = AgentHire::forCustomer($business)->where('operator_managed', true)->where('status', 'active')
                ->orderBy('id')->lockForUpdate()->get()->keyBy('uuid');
            $issues = $this->queue->current($business);
            $tickets = AgentDeliveryIssue::forCustomer($business)->whereIn('delivery', array_keys($issues))
                ->lockForUpdate()->get()->keyBy('delivery');
            $changed = 0;
            foreach ($issues as $key => $issue) {
                if (! in_array($issue['status'], ['failed', 'completed', 'partial', 'cancelled', 'unconfirmed', 'blocked', 'overdue', 'import_failed'], true)) {
                    continue;
                }
                $ticket = $tickets->get($key);
                // Never overwrite a manual assignment, acknowledgement, retry or dismissal.
                if ($ticket && ($ticket->version !== 1 || $ticket->recovery_reason || ! ($ticket->retries[0]['automatic'] ?? false))) {
                    continue;
                }
                $ticket ??= new AgentDeliveryIssue(['customer_id' => $business->id, 'delivery' => $key]);
                $next = null;
                if (! $ticket->exists && $issue['status'] === 'failed' && $issue['retry'] === 'report'
                    && $issue['origin'] === $issue['work'] && ($hire = $hires->get($issue['hire']))) {
                    $failed = $hire->workItems()->forCustomer($business)->where('uuid', $issue['work'])->lockForUpdate()->first();
                    if (! $failed || $failed->status !== 'failed' || $failed->getAttribute('finished_at')?->gt(now()->subMinutes(5))) {
                        continue;
                    }
                    $next = $this->work->recoverScheduled($business, $hire, $failed);
                }
                if ($next) {
                    $ticket->retries = [['automatic' => true, 'work' => $next->uuid, 'status' => $next->status, 'at' => now()->toIso8601String()]];
                    RunAgentWork::enqueue($next);
                } else {
                    $ticket->assignee_id = $business->agent_recovery_admin_id;
                    $ticket->due_at = now()->addHours(4)->toImmutable();
                    $ticket->recovery_reason = match (true) {
                        $ticket->exists => 'The automatic retry did not deliver a complete report. Check the source and permissions.',
                        $issue['status'] === 'unconfirmed' => 'Verify the result with the provider. Live changes are never replayed.',
                        $issue['status'] === 'import_failed' => 'Check the source and its next import time. Existing import backoff still applies.',
                        $issue['status'] === 'overdue', $issue['status'] === 'blocked' => 'Check the overdue or blocked delivery and coordinate with the owner.',
                        default => 'A safe automatic retry was unavailable. Check this issue with the owner.',
                    };
                }
                $ticket->version = (int) $ticket->version + 1;
                $ticket->save();
                if (++$changed >= 20) {
                    break;
                }
            }
        }, 3);
    }
}
