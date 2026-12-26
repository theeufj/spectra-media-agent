<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The manager coordinates assignments. It has no provider credentials or work permissions of its own. */
final readonly class MarketingManager
{
    public function __construct(
        private AgentTools $tools,
        private AgentWork $work,
        private InvestigationGoals $goals,
        private InvestigationReports $reports,
    ) {}

    public function workspace(User $owner, Customer $business, Collection $hires, array $agents): array
    {
        $this->tools->requireOwner($owner, $business);
        $roster = $this->roster($business, $hires);
        $recent = AgentInvestigation::forCustomer($business)->latest('id')->limit(5)->get();

        return [
            'goals' => array_map(fn ($goal) => $this->goals->preview($goal, $roster), InvestigationGoals::keys()),
            'suggestion' => $this->goals->suggest($agents, $roster),
            'investigations' => $this->reports->present($business, $recent, $roster),
        ];
    }

    public function start(User $owner, Customer $customer, array $input): AgentInvestigation
    {
        $this->tools->requireOwner($owner, $customer);

        return DB::transaction(function () use ($owner, $customer, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->tools->requireOwner($owner, $business);
            $goal = $input['goal'];
            $existing = AgentInvestigation::forCustomer($business)->where('request_id', $input['request_id'])->first();
            if ($existing) {
                if ($existing->requested_by !== $owner->id || $existing->goal !== $goal || $existing->objective !== ($input['objective'] ?? null)) {
                    throw ValidationException::withMessages(['request_id' => 'Start a new investigation for a different question.']);
                }

                return $existing; // A replay must never restart work or restore withdrawn consent.
            }

            $hires = $business->agentHires()->whereIn('role', InvestigationGoals::roles($goal))
                ->where('status', '!=', 'cancelled')->orderBy('id')->lockForUpdate()->get();
            $roster = $this->roster($business, $hires);
            $preview = $this->goals->preview($goal, $roster);
            if ($preview['team'] !== $input['team']) {
                throw ValidationException::withMessages(['team' => 'Assignments or access changed. Review the team and try again.']);
            }
            $delegations = [];
            foreach (InvestigationGoals::roles($goal) as $role) {
                $entry = $roster[$role] ?? null;
                $hire = $entry['hire'] ?? null;
                $request = isset($entry['work']) ? $this->work->delegate($owner, $business, $hire, $input['request_id']) : null;
                $delegations[$role] = [
                    'agent_uuid' => $hire?->uuid,
                    'version' => $hire?->scope_version,
                    'work_uuid' => $request ? $request[0]->uuid : null,
                    'reused' => $request && $request[1],
                    'status' => match (true) {
                        ! $hire => 'not_assigned',
                        $hire->status === 'paused' => 'paused',
                        $hire->status === 'pending' => 'pending',
                        $hire->status !== 'active' => 'unavailable',
                        default => 'blocked',
                    },
                ];
            }
            if (! array_filter(array_column($delegations, 'work_uuid'))) {
                throw ValidationException::withMessages(['investigation' => 'No specialist is ready. Check the assignments and connected sources.']);
            }

            // Only the latest brief may be shared, never an older fallback.
            AgentInvestigation::forCustomer($business)->where('share_with_ai', true)->update(['share_with_ai' => false]);

            return AgentInvestigation::create([
                'customer_id' => $business->id, 'requested_by' => $owner->id,
                'goal' => $goal, 'objective' => $input['objective'] ?? null, 'request_id' => $input['request_id'],
                'delegations' => $delegations, 'share_with_ai' => (bool) ($input['share_with_ai'] ?? false),
            ]);
        });
    }

    /** Never reveal an investigation to a connector with a subset of the participating assignments. */
    public function shared(Customer $business, Collection $allowed): ?array
    {
        $latest = AgentInvestigation::forCustomer($business)->latest('id')->first();
        if (! $latest?->share_with_ai || ! $latest->requested_by || ! $business->agent_invite_only || $business->hasAdvertising() || $business->is_sandbox) {
            return null;
        }
        $author = $business->users()->whereKey($latest->requested_by)->wherePivot('role', 'owner')
            ->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
        if (! $author) {
            return null;
        }
        $ids = [];
        foreach ($latest->delegations as $role => $ref) {
            if (! $ref['work_uuid']) {
                continue;
            }
            if ($allowed->get($ref['agent_uuid'])?->role !== $role) {
                return null;
            }
            $ids[] = $ref['agent_uuid'];
        }
        $roster = $this->roster($business, $business->agentHires()->whereIn('uuid', $ids)->get());

        return $this->reports->present($business, collect([$latest]), $roster, shared: true)[0] ?? null;
    }

    private function roster(Customer $business, Collection $hires): array
    {
        $roster = [];
        foreach ($hires as $hire) {
            if (! $hire instanceof AgentHire || $hire->customer_id !== $business->id || $hire->status === 'cancelled') {
                continue;
            }
            $hire->setRelation('customer', $business);
            $roster[$hire->role] = ['hire' => $hire, 'work' => $this->work->investigationAction($hire)];
        }

        return $roster;
    }
}
