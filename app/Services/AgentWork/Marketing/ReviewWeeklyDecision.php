<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentConnection;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReviewWeeklyDecision
{
    public function __construct(private MarketingManager $manager, private ActionPlans $plans) {}

    public function save(User $owner, Customer $customer, AgentInvestigation $request, array $input): void
    {
        DB::transaction(function () use ($owner, $customer, $request, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            if ($request->agent_connection_id) {
                AgentConnection::forCustomer($business)->active()->where('user_id', $owner->id)
                    ->where('can_investigate', true)->lockForUpdate()->findOrFail($request->agent_connection_id);
            }
            $run = AgentInvestigation::forCustomer($business)->where('requested_by', $owner->id)->lockForUpdate()->findOrFail($request->id);
            $hires = $business->agentHires()->where('status', '!=', 'cancelled')->orderBy('id')->lockForUpdate()->get();
            // Rebuild under lock, including the same owner, plan and connection checks as the workspace.
            $workspace = $this->manager->workspace($owner, $business, $hires, []);
            $brief = collect($workspace['investigations'])->firstWhere('uuid', $run->uuid);
            $weekly = $brief['weekly'] ?? null;
            if (! isset($weekly['selection']) || ! hash_equals($weekly['selection'], $input['selection'])) {
                throw ValidationException::withMessages(['selection' => 'This decision or its evidence changed. Refresh the workspace and review the latest investigation.']);
            }

            $choice = $input['choice'];
            if ($weekly['kind'] === 'plan' && $choice !== 'defer') {
                $work = AgentWorkItem::forCustomer($business)->where('uuid', $weekly['work_uuid'])->firstOrFail();
                $this->plans->decide($owner, $business, $work, $weekly['revision'], $weekly['key'], $choice === 'accept' ? 'approve' : 'dismiss');
            }

            $history = $run->weekly_decisions ?? [];
            $history[] = [
                'actor' => $owner->id, 'at' => now()->toIso8601ZuluString(), 'choice' => $choice,
                'assignee' => $input['assignee'] ?? null, 'due' => $input['due'] ?? null,
                'kind' => $weekly['kind'], 'role' => $weekly['role'], 'work_uuid' => $weekly['work_uuid'],
                'key' => $weekly['key'] ?? null, 'revision' => $weekly['revision'],
            ];
            $run->weekly_decisions = $history;
            $run->save();
        });
    }
}
