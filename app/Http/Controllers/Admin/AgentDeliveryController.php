<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportAgentSource;
use App\Jobs\RunAgentWork;
use App\Models\AgentDeliveryIssue;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\DeliveryQueue;
use App\Services\AgentWork\NativeImports;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AgentDeliveryController extends Controller
{
    public function recovery(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorizeOperator($request);
        $data = $request->validate(['admin' => 'present|nullable|integer', 'previous' => 'present|nullable|integer']);
        DB::transaction(function () use ($customer, $data) {
            $business = Customer::agentBusinesses()->lockForUpdate()->findOrFail($customer->id);
            if ((int) $business->agent_recovery_admin_id !== (int) $data['previous']) {
                throw ValidationException::withMessages(['admin' => 'This setting changed. Refresh before saving.']);
            }
            if ($data['admin'] !== null && ! User::admins()->contains('id', $data['admin'])) {
                throw ValidationException::withMessages(['admin' => 'Choose a current administrator.']);
            }
            if ((int) $business->agent_recovery_admin_id !== (int) $data['admin']) {
                $business->agent_recovery_admin_id = $data['admin'];
                $business->agent_recovery_enabled_at = $data['admin'] ? now()->toImmutable() : null;
                $business->save();
            }
        });

        return redirect()->route('admin.agents.index')->with('success', 'Report recovery setting saved.');
    }

    public function deadline(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorizeOperator($request);
        $data = $request->validate(['day' => 'required|integer|between:0,6', 'time' => 'required|date_format:H:i']);
        [$hour, $minute] = array_map('intval', explode(':', $data['time']));
        $changed = Customer::agentBusinesses()->whereKey($customer->id)->whereNotNull('agent_pilot_started_at')
            ->update(['agent_weekly_deadline' => $data['day'] * 1440 + $hour * 60 + $minute]);
        abort_unless($changed === 1, 404);

        return redirect()->route('admin.agents.index')->with('success', 'Weekly review deadline saved.');
    }

    public function update(Request $request, Customer $customer, string $delivery, DeliveryQueue $queue): RedirectResponse
    {
        $this->authorizeOperator($request);
        $data = $request->validate([
            'operation' => 'required|in:assign,acknowledge,retry', 'version' => 'required|integer|min:0',
            'assignee' => 'nullable|integer', 'due' => 'nullable|date_format:Y-m-d\TH:i:s.v\Z',
            'work' => 'nullable|uuid',
        ]);
        $actor = $request->user();
        DB::transaction(function () use ($actor, $data, $customer, $delivery, $queue) {
            $business = Customer::agentBusinesses()->lockForUpdate()->findOrFail($customer->id);
            $issue = $queue->current($business)[$delivery] ?? abort(404);
            $case = AgentDeliveryIssue::forCustomer($business)->lockForUpdate()
                ->firstOrNew(['customer_id' => $business->id, 'delivery' => $delivery]);
            if ((int) $case->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['delivery' => 'This issue changed. Refresh before updating it.']);
            }
            if ($data['operation'] === 'assign') {
                $id = $data['assignee'] ?? null;
                if ($id !== null && ! User::admins()->contains('id', $id)) {
                    throw ValidationException::withMessages(['assignee' => 'Choose a current administrator.']);
                }
                if ((int) $case->assignee_id !== (int) $id) {
                    $case->acknowledged_by = $case->acknowledged_at = null;
                }
                $case->assignee_id = $id;
                $case->due_at = isset($data['due']) ? \Carbon\CarbonImmutable::parse($data['due']) : null;
            } elseif ($data['operation'] === 'acknowledge') {
                if (! $case->acknowledged_at) {
                    $case->acknowledged_at = now()->toImmutable();
                    $case->acknowledged_by = $actor->id;
                }
            } else {
                $attempt = $this->retry($business, $actor, $issue, $data['work'] ?? null, $delivery, $queue);
                $case->retries = [...($case->retries ?? []), ['by' => $actor->id, 'at' => now()->toIso8601String()] + $attempt];
            }
            $case->version = (int) $case->version + 1;
            $case->save();
        }, 3);

        return redirect()->route('admin.agents.index')->with('success', 'Delivery updated.');
    }

    private function retry(Customer $business, User $actor, array $issue, ?string $workId, string $key, DeliveryQueue $queue): array
    {
        $stale = ValidationException::withMessages(['delivery' => 'No safe retry is available. Refresh and check access and current work.']);
        if ($issue['retry'] === 'import') {
            $source = AgentSource::forCustomer($business)->where('uuid', $issue['source'])->whereNull('revoked_at')
                ->whereNotNull('import_settings')->whereNotNull('import_issue')->where('next_import_at', '>', now())->lockForUpdate()->first();
            if (! $source || ! app(NativeImports::class)->inUse($source) || ! isset($queue->current($business)[$key])) {
                throw $stale;
            }
            $source->next_import_at = now()->toImmutable();
            $source->save();
            ImportAgentSource::dispatch($business->id, $source->id)->afterCommit();

            return ['source' => $source->uuid, 'status' => 'queued'];
        }

        if ($issue['retry'] !== 'report' || $issue['work'] !== $workId) {
            throw $stale;
        }
        $hire = AgentHire::forCustomer($business)->where('uuid', $issue['hire'])->where('operator_managed', true)
            ->where('status', 'active')->lockForUpdate()->firstOrFail();
        $latest = $queue->current($business)[$key] ?? null;
        if (($latest['retry'] ?? null) !== 'report' || $latest['work'] !== $workId) {
            throw $stale;
        }
        $item = $hire->workItems()->where('uuid', $workId)->where('scope_version', $hire->scope_version)->firstOrFail();
        if (! $item->canRetryReport()) {
            throw $stale;
        }
        $work = app(AgentWork::class);
        $next = $item->status === 'waiting_for_data' && $item->deadline_at->isFuture()
            ? $work->revisit($item)
            : $work->request($actor, $business, $hire, $item->action, 'delivery:'.$item->uuid, $item->period_end, retryReport: true);
        if (! $next || $next->status === 'cancelled' || ($next->is($item) && $item->status !== 'waiting_for_data')) {
            throw $stale;
        }
        $next->record('delivery_retry', $actor, ['previous' => $item->uuid]);
        RunAgentWork::enqueue($next);

        return ['work' => $next->uuid, 'status' => $next->status];
    }

    private function authorizeOperator(Request $request): void
    {
        abort_unless(config('agent_work.enabled') && $request->user()->isFullAdmin()
            && ! $request->user()->banned_at && ! $request->session()->has('impersonate_user_id'), 403);
    }
}
