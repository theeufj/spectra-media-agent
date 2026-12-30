<?php

namespace App\Services\AgentWork;

use App\Models\AgentDeliveryIssue;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Services\AgentWork\Outcomes\ActionPlan;
use Carbon\CarbonImmutable;

final readonly class DeliveryQueue
{
    public function __construct(private AgentCatalogue $catalogue, private NativeImports $imports, private WeeklyReview $reviews) {}

    public function dashboard(): array
    {
        $rows = [];
        $weekly = [];
        $recovery = [];
        foreach (Customer::agentBusinesses()->orderBy('name')->get(['id', 'uuid', 'name', 'agent_pilot_started_at', 'timezone', 'agent_weekly_deadline', 'agent_recovery_admin_id']) as $business) {
            $recovery[] = ['business' => $business->uuid, 'name' => $business->name, 'admin' => $business->agent_recovery_admin_id];
            $issues = $this->current($business);
            if ($business->agent_pilot_started_at) {
                $weekly[] = $this->weekly($business);
            }
            if (! $issues) {
                continue;
            }
            $tickets = AgentDeliveryIssue::forCustomer($business)->whereIn('delivery', array_keys($issues))->get()->keyBy('delivery');
            foreach ($issues as $key => $issue) {
                $ticket = $tickets->get($key);
                $rows[] = [
                    'business' => $business->uuid, 'name' => $business->name, 'key' => $key,
                    'recoveryReason' => $ticket?->recovery_reason,
                    'version' => $ticket->version ?? 0, 'assignee' => $ticket?->assignee_id,
                    'due_at' => $ticket?->due_at, 'acknowledged_by' => $ticket?->acknowledged_by,
                    'acknowledged_at' => $ticket?->acknowledged_at, 'retries' => $ticket->retries ?? [],
                ] + $issue;
            }
        }

        return ['exceptions' => $rows, 'recoverySettings' => $recovery, 'weeklyDeliveries' => $weekly, 'worker' => DeliveryHealth::check()];
    }

    /** Derive issues from live work. Never persist or expose report content on the support board. */
    public function current(Customer $business): array
    {
        $issues = $this->reports($business);
        $sources = AgentSource::forCustomer($business)->whereNull('revoked_at')->whereNotNull('import_settings')
            ->whereNotNull('import_issue')->get();
        foreach ($sources as $source) {
            if ($this->imports->inUse($source)) {
                $issues['source:'.$source->uuid.':'.$source->import_failed_since] = [
                    'role' => $source->name, 'issue' => $source->import_issue, 'status' => 'import_failed',
                    'deadline' => $source->next_import_at, 'source' => $source->uuid,
                    'retry' => $source->next_import_at?->isFuture() ? 'import' : null,
                ];
            }
        }
        foreach (MarketingExecution::forCustomer($business)->where('status', 'unconfirmed')->get(['uuid', 'channel', 'started_at']) as $action) {
            $issues['execution:'.$action->uuid] = [
                'role' => 'Check '.str_replace('_', ' ', $action->channel), 'status' => 'unconfirmed',
                'deadline' => $action->started_at, 'issue' => 'Verify the live result before any further change. Reference '.$action->uuid,
            ];
        }
        foreach (MarketingPlan::forCustomer($business)->where(fn ($q) => $q->where('status', 'blocked')
            ->orWhere(fn ($active) => $active->where('status', 'active')->where('next_at', '<=', now()->subMinutes(15))))->get() as $plan) {
            $issues['plan:'.$plan->id.':'.$plan->revision.':'.$plan->next_at] = [
                'role' => 'Marketing plan', 'status' => $plan->status === 'blocked' ? 'blocked' : 'overdue',
                'deadline' => $plan->next_at ?? $plan->updated_at, 'issue' => $plan->reason ?: 'The scheduled plan is overdue. Check the worker.',
            ];
        }
        if ($business->agent_pilot_started_at) {
            $this->reviews($business, $issues);
        }

        $result = [];
        foreach ($issues as $id => $row) {
            $result[hash('sha256', $business->uuid.'|'.$id)] = $row + ['retry' => null];
        }

        return $result;
    }

    private function reports(Customer $business): array
    {
        $hires = AgentHire::forCustomer($business)->where('operator_managed', true)->where('status', 'active')
            ->get(['id', 'role', 'uuid', 'scope_version'])->keyBy('id');
        if ($hires->isEmpty()) {
            return [];
        }
        // Read compact metadata, never scans, drafts, evidence bodies or change payloads.
        $work = AgentWorkItem::forCustomer($business)->whereIn('agent_hire_id', $hires->keys())
            ->leftJoin('agent_work_events as e', fn ($join) => $join->on('e.agent_work_item_id', '=', 'agent_work_items.id')->where('e.event', 'completed'))
            ->select(['agent_work_items.id', 'agent_work_items.uuid', 'agent_hire_id', 'action', 'scope_version', 'status', 'request_key',
                'period_start', 'period_end', 'deadline_at', 'failure', 'updated_at', 'needs_refresh', 'input_coverage'])
            ->selectRaw("EXISTS (SELECT 1 FROM agent_work_events pending WHERE pending.agent_work_item_id = agent_work_items.id AND pending.event = 'waiting_for_data') as waited")
            ->selectRaw("e.evidence->>'title' as title, jsonb_path_query_array(e.evidence, '$.findings[*].title') as findings")
            ->orderBy('agent_work_items.id')->cursor();

        $open = [];
        foreach ($work as $item) {
            $hire = $hires->get($item->agent_hire_id);
            if (! $hire || $hire->scope_version !== $item->scope_version) {
                continue;
            }
            $slot = implode(':', [$hire->uuid, $item->action, $item->period_start, $item->period_end]);
            if ($item->action === 'publish_tag') {
                $slot .= ':'.$item->uuid;
            }
            $prior = $open[$slot] ?? null;
            if ($item->status === 'cancelled') {
                if ($prior) {
                    // A declined replacement must not replay an earlier request or solicit approval again.
                    $open[$slot]['status'] = 'cancelled';
                    $open[$slot]['retry'] = null;
                    $open[$slot]['issue'] = 'The replacement was cancelled. Review this with the business owner.';
                }

                continue;
            }
            if ($item->status === 'completed' && ($item->action === 'publish_tag' || $this->valid($item))) {
                unset($open[$slot]);

                continue;
            }
            if (! $prior && ! $item->getAttribute('waited') && (($item->status === 'awaiting_approval' && $item->deadline_at->gt(now()->addDay()))
                || (in_array($item->status, ['queued', 'running'], true) && $item->updated_at?->gt(now()->subMinutes(15)) && $item->deadline_at->isFuture()))) {
                continue;
            }
            $message = match ($item->status) {
                'queued', 'running' => $prior || $item->getAttribute('waited') ? 'Waiting for a complete replacement report.' : 'Work has stalled. Check the worker.',
                'awaiting_approval' => 'Business approval is due.',
                'completed', 'partial' => 'The report is incomplete or its sources changed.',
                default => $item->failure['message'] ?? 'The report could not be delivered.',
            };
            if (str_starts_with($item->request_key, 'plan:') || str_starts_with($item->request_key, 'manager:')) {
                $message .= ' Review the investigation with the owner in Marketing Manager.';
            }
            $open[$slot] = [
                'origin' => $prior['origin'] ?? $item->uuid, 'work' => $item->uuid, 'hire' => $hire->uuid,
                'role' => $this->catalogue->name($hire->role), 'period' => $item->periodLabel(),
                'status' => $item->status, 'issue' => $message, 'deadline' => $prior['deadline'] ?? $item->deadline_at,
                'retry' => $item->canRetryReport() ? 'report' : null,
            ];
        }

        return array_column($open, null, 'origin');
    }

    private function valid(AgentWorkItem $item): bool
    {
        $titles = json_decode($item->getAttribute('findings') ?? '[]', true);

        return $item->getAttribute('title') && ! $item->needs_refresh && ! $item->hasIncompleteInputs()
            && ! ActionPlan::hasMissingImports(['findings' => array_map(fn ($title) => ['title' => $title], $titles)]);
    }

    // Number of local wall-clock minutes since Monday. Preserve the time across DST.
    private function weekly(Customer $business): array
    {
        $minutes = $business->agent_weekly_deadline ?? 720;
        $zone = $business->timezone ?: 'UTC';
        $due = CarbonImmutable::today($zone)->startOfWeek(CarbonImmutable::MONDAY)
            ->addDays(intdiv($minutes, 1440))->setTime(intdiv($minutes % 1440, 60), $minutes % 60);

        return ['business' => $business->uuid, 'name' => $business->name, 'timezone' => $zone,
            'day' => intdiv($minutes, 1440), 'time' => $due->format('H:i'), 'deadline' => $due];
    }

    private function reviews(Customer $business, array &$issues): void
    {
        $due = $this->weekly($business)['deadline'];
        $first = CarbonImmutable::parse($business->agent_pilot_started_at, 'UTC')->setTimezone($due->timezone)
            ->startOfWeek(CarbonImmutable::MONDAY);
        $week = $due->startOfWeek(CarbonImmutable::MONDAY)->subWeek();
        $pending = $this->reviews->pending($business, $first->max($week->subWeeks(51)), $week->addWeek());
        for ($i = 0; $i < 52 && $week->gte($first); $i++, $week = $week->subWeek(), $due = $due->subWeek()) {
            if (isset($pending[$week->toDateString()])) {
                $issues['weekly:'.$week->toDateString()] = [
                    'role' => 'Weekly review', 'period' => $week->toDateString().' – '.$week->addDays(6)->toDateString(),
                    'status' => $due->isPast() ? 'overdue' : 'due', 'deadline' => $due,
                    'issue' => $pending[$week->toDateString()].'. Confirm the weekly delivery decision with the owner.', 'week' => $week->toDateString(),
                ];
            }
        }
    }
}
