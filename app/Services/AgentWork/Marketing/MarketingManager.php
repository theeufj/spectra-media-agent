<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentConnection;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Mcp\Connections;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The manager coordinates assignments. It has no provider credentials or work permissions of its own. */
final readonly class MarketingManager
{
    public function __construct(
        private AgentTools $tools,
        private AgentWork $work,
        private InvestigationGoals $goals,
        private InvestigationReports $reports,
        private Connections $connections,
        private InvestigationQuestion $questions,
        private PlanPermissions $permissions,
    ) {}

    public function workspace(User $owner, Customer $business, Collection $hires, array $agents): array
    {
        $this->tools->requireOwner($owner, $business);
        $roster = $this->roster($business, $hires);
        $plan = MarketingPlan::forCustomer($business)->first();
        $recent = AgentInvestigation::forCustomer($business)
            ->where(fn ($q) => $q->whereNull('marketing_plan_id')->orWhere('requested_by', $owner->id))->latest('id')->limit(5)->get();
        // The owner must still be able to stop sharing after several questions from AI apps.
        if ($recent->count() === 5 && ! $recent->contains('share_with_ai', true)) {
            $shared = AgentInvestigation::forCustomer($business)->where('share_with_ai', true)->latest('id')->first();
            if ($shared) {
                $recent->push($shared);
            }
        }

        $briefs = $this->reports->present($business, $recent, $roster, reviewer: $owner->id);
        $active = AgentConnection::forCustomer($business)->active()->where('user_id', $owner->id)
            ->where('can_investigate', true)->whereIn('id', $recent->pluck('agent_connection_id')->filter())->pluck('id');
        $canReview = $plan && $plan->status === 'active' && $plan->user_id === $owner->id
            && $this->permissions->matches($plan, $business, MarketingPlans::selected($roster, $plan->team));
        foreach ($briefs as $i => $brief) {
            $run = $recent[$i];
            $briefs[$i]['via_plan'] = $run->marketing_plan_id !== null;
            if (($run->marketing_plan_id && (! $canReview || $run->marketing_plan_id !== $plan->id || $plan->revision !== $run->plan_revision))
                || ($run->agent_connection_id && ! $active->contains($run->agent_connection_id))) {
                unset($briefs[$i]['weekly']);
            }
            if ($canReview && $run->marketing_plan_id === $plan->id && $plan->revision === $run->plan_revision) {
                $briefs[$i]['owner_review_url'] = route('agents.follow-ups.show', [$business, $run]);
            }
            if ($brief['priorities'] && $run->requested_by === $owner->id && $active->contains($run->agent_connection_id)) {
                $briefs[$i]['owner_review_url'] = route('agents.follow-ups.show', [$business, $run]);
            }
        }

        return [
            'plan' => ['url' => route('agents.marketing-plan.show', $business), 'status' => $plan?->status,
                'next_at' => $plan?->next_at?->toIso8601ZuluString()],
            'goals' => array_map(fn ($goal) => $this->goals->preview($goal, $roster), InvestigationGoals::keys()),
            'suggestion' => $this->goals->suggest($agents, $roster),
            'investigations' => $briefs,
        ];
    }

    public function start(User $owner, Customer $customer, array $input): AgentInvestigation
    {
        return $this->launch($owner, $customer, $input, null);
    }

    /** The client supplies a question, never a customer, action, roster or sharing setting. */
    public function ask(AgentConnection $grant, string $question, ?string $requestId): AgentInvestigation
    {
        abort_unless($grant->can_investigate && $grant->owner && $grant->customer, 404);
        $goal = $this->questions->goal($question);
        if (! $goal) {
            throw ValidationException::withMessages(['question' => 'Please clarify what to investigate. Ask about conversions and tracking, channel performance, search visibility, creative messaging or overall marketing priorities. For existing evidence only, use get_latest_report or get_work_history.']);
        }

        return $this->launch($grant->owner, $grant->customer, [
            'goal' => $goal, 'objective' => $question, 'request_id' => $requestId,
        ], $grant);
    }

    private function launch(User $owner, Customer $customer, array $input, ?AgentConnection $grant): AgentInvestigation
    {
        $this->tools->requireOwner($owner, $customer);

        return DB::transaction(function () use ($owner, $customer, $input, $grant) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            if ($grant) {
                $grant = AgentConnection::forCustomer($business)->active()->where('user_id', $owner->id)
                    ->where('can_investigate', true)->lockForUpdate()->findOrFail($grant->id);
                $owner = $grant->owner()->firstOrFail();
            }
            $this->tools->requireOwner($owner, $business);
            $goal = $input['goal'];
            $requestId = $input['request_id'] ?? (string) Str::uuid();
            $existing = AgentInvestigation::forCustomer($business)->where('request_id', $requestId)->first();
            if ($existing) {
                if ($existing->marketing_plan_id || $existing->agent_connection_id !== $grant?->id || $existing->requested_by !== $owner->id
                    || $existing->goal !== $goal || $existing->objective !== ($input['objective'] ?? null)) {
                    throw ValidationException::withMessages(['request_id' => 'Start a new investigation for a different question.']);
                }

                return $existing; // A replay must never restart work or restore withdrawn consent.
            }

            if ($grant && ($retry = $this->checkQuestionLimit($business, $grant, $input))) {
                return $retry;
            }

            $roles = InvestigationGoals::roles($goal);
            $hires = $grant ? $this->connections->hires($business, $grant, lockRoles: $roles)
                : $business->agentHires()->whereIn('role', $roles)->where('status', '!=', 'cancelled')
                    ->orderBy('id')->lockForUpdate()->get();
            $roster = $this->roster($business, $hires);
            if (! $grant && $this->goals->preview($goal, $roster)['team'] !== $input['team']) {
                throw ValidationException::withMessages(['team' => 'Assignments or access changed. Review the team and try again.']);
            }
            $delegations = $this->gather($owner, $business, InvestigationGoals::teamRoles($goal, $roster), $roster, $requestId, $grant !== null);
            if (! array_filter(array_column($delegations, 'work_uuid'))) {
                throw ValidationException::withMessages(['investigation' => 'No specialist is ready. Check the assignments and connected sources.']);
            }

            // Connection-private questions never replace a portal owner's sharing decision.
            if (! $grant) {
                AgentInvestigation::forCustomer($business)->where('share_with_ai', true)->update(['share_with_ai' => false]);
            }

            return AgentInvestigation::create([
                'customer_id' => $business->id, 'requested_by' => $owner->id,
                'agent_connection_id' => $grant?->id,
                'goal' => $goal, 'objective' => $input['objective'] ?? null, 'request_id' => $requestId,
                'delegations' => $delegations, 'share_with_ai' => (bool) ($input['share_with_ai'] ?? false),
            ]);
        });
    }

    private function gather(User $owner, Customer $business, array $roles, array $roster, string $requestId, bool $direct, bool $scheduled = false): array
    {
        $delegations = [];
        foreach ($roles as $role) {
            $entry = $roster[$role] ?? null;
            $hire = $entry['hire'] ?? null;
            $request = isset($entry['work']) ? $this->work->delegate($owner, $business, $hire, $requestId, $scheduled) : null;
            $delegations[$role] = [
                'agent_uuid' => $hire?->uuid,
                'version' => $hire?->scope_version,
                'work_uuid' => $request ? $request[0]->uuid : null,
                'reused' => $request && $request[1],
                'status' => match (true) {
                    ! $hire && $scheduled => 'excluded',
                    ! $hire && $direct => 'outside_connection',
                    ! $hire => 'not_assigned',
                    $hire->status === 'paused' => 'paused',
                    $hire->status === 'pending' => 'pending',
                    $hire->status !== 'active' => 'unavailable',
                    default => 'blocked',
                },
            ];
        }

        return $delegations;
    }

    /** Only called after locking and validating the reviewed plan and its exact assignment versions. */
    public function schedule(User $owner, Customer $business, MarketingPlan $plan, array $round, array $roster): AgentInvestigation
    {
        $this->tools->requireOwner($owner, $business);
        abort_unless(DB::transactionLevel() > 0 && $plan->customer_id === $business->id && $plan->user_id === $owner->id
            && $plan->status === 'active', 404);
        $requestId = (string) Str::uuid();
        $selected = MarketingPlans::selected($roster, $plan->team);
        abort_unless($this->permissions->matches($plan, $business, $selected), 404);
        $delegations = $this->gather($owner, $business, InvestigationGoals::roles($round['goal']), $selected, $requestId, false, true);

        return AgentInvestigation::create([
            'customer_id' => $business->id, 'requested_by' => $owner->id, 'request_id' => $requestId,
            'marketing_plan_id' => $plan->id, 'plan_revision' => $plan->revision, 'planned_for' => $round['date'],
            'plan_reason' => $round['focus'], 'goal' => $round['goal'], 'objective' => $plan->settings['objective'],
            'delegations' => $delegations, 'share_with_ai' => false,
            'automation_status' => ! empty($plan->settings['automation']['actions']) ? 'waiting' : null,
            'budget_result' => ! empty($plan->settings['budget_guard']) ? 'checking' : null,
            'content_results' => ! empty($plan->settings['channels']) && isset($delegations['ad_creative_producer']['work_uuid']) ? null : [],
        ]);
    }

    public function planBrief(Customer $business, AgentInvestigation $run, array $selected): ?array
    {
        if (! $run->marketing_plan_id || $run->customer_id !== $business->id || $run->agent_connection_id) {
            return null;
        }

        return $this->reports->present($business, collect([$run]), $selected, shared: true)[0] ?? null;
    }

    /** Serialize retries and the spending guard under the business lock before scheduling work. */
    private function checkQuestionLimit(Customer $business, AgentConnection $grant, array $input): ?AgentInvestigation
    {
        $recent = AgentInvestigation::forCustomer($business)->whereNotNull('agent_connection_id')
            ->where('created_at', '>=', now()->subHour());
        if (! isset($input['request_id'])) {
            $retry = (clone $recent)->where('agent_connection_id', $grant->id)->where('goal', $input['goal'])
                ->where('created_at', '>=', now()->subMinutes(5))->latest('id')->get()
                ->first(fn ($run) => $run->objective === $input['objective']);
            if ($retry) {
                return $retry;
            }
        }
        if ($recent->count() >= 12) {
            throw ValidationException::withMessages(['question' => 'This business has reached 12 AI investigations in an hour. Read an existing investigation or try again later.']);
        }

        return null;
    }

    /** Never reveal an investigation to a connector with a subset of the participating assignments. */
    public function shared(Customer $business, Collection $allowed): ?array
    {
        $latest = AgentInvestigation::forCustomer($business)->whereNull('agent_connection_id')->whereNull('marketing_plan_id')->latest('id')->first();
        if (! $latest?->share_with_ai || ! $latest->requested_by || ! $business->agent_invite_only || $business->hasAdvertising() || $business->is_sandbox) {
            return null;
        }
        $author = $business->users()->whereKey($latest->requested_by)->wherePivot('role', 'owner')
            ->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
        if (! $author) {
            return null;
        }

        return $this->brief($business, $latest, $allowed);
    }

    /** Retrieve progress or a completed brief only on the originating connection. */
    public function answer(AgentConnection $grant, string $uuid): ?array
    {
        if (! $grant->can_investigate || ! $grant->customer || ! $grant->owner) {
            return null;
        }
        $business = $grant->customer;
        $this->tools->requireOwner($grant->owner, $business);
        $run = AgentInvestigation::forCustomer($business)->where('agent_connection_id', $grant->id)
            ->where('requested_by', $grant->user_id)->where('uuid', $uuid)->first();

        $brief = $run ? $this->brief($business, $run, $this->connections->hires($business, $grant)) : null;
        if ($brief && array_column($brief['priorities'], 'follow_up')) {
            $brief['owner_review_url'] = route('agents.follow-ups.show', [$business, $run]);
        }

        return $brief;
    }

    private function brief(Customer $business, AgentInvestigation $run, Collection $allowed): ?array
    {
        $ids = [];
        foreach ($run->delegations as $role => $ref) {
            // Direct questions can also show approved agents that need setup or are paused.
            if (! $ref['agent_uuid'] || (! $run->agent_connection_id && ! $ref['work_uuid'])) {
                continue;
            }
            if ($allowed->get($ref['agent_uuid'])?->role !== $role) {
                return null;
            }
            $ids[] = $ref['agent_uuid'];
        }
        $roster = $this->roster($business, $business->agentHires()->whereIn('uuid', $ids)->get());

        return $this->reports->present($business, collect([$run]), $roster, shared: true)[0] ?? null;
    }

    public function roster(Customer $business, Collection $hires): array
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
