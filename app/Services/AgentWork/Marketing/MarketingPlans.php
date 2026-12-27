<?php

namespace App\Services\AgentWork\Marketing;

use App\Jobs\CheckPlanBudget;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\PlanBudgetGuard;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** One owner-reviewed schedule per business. A preview grants no authority and every edit revokes the old revision. */
final readonly class MarketingPlans
{
    public function __construct(
        private AgentTools $tools,
        private MarketingManager $manager,
        private PlanCalendar $calendar,
        private InvestigationGoals $goals,
        private ActionPlans $outcomes,
        private PlanContent $content,
        private PlanPermissions $permissions,
        private PlanBudgetGuard $budgetGuard,
        private PlanFollowUps $followUps,
    ) {}

    public function roster(Customer $business, bool $lock = false): array
    {
        $hires = $business->agentHires()->where('status', '!=', 'cancelled')
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();

        return $this->manager->roster($business, $hires);
    }

    public static function ref(AgentHire $hire): string
    {
        return $hire->uuid.':'.$hire->scope_version;
    }

    public static function selected(array $roster, array $team): array
    {
        return array_filter($roster, fn ($entry) => isset($entry['work']) && in_array(self::ref($entry['hire']), $team, true));
    }

    /** A successor may prepare a new draft only after the signing owner has lost access. */
    public function hasApprover(MarketingPlan $plan, Customer $business): bool
    {
        $owner = $plan->owner;

        return $owner && ! $owner->banned_at && $owner->hasVerifiedEmail() && $owner->isOwnerOf($business);
    }

    public function change(User $owner, Customer $customer, string $operation, array $input): void
    {
        DB::transaction(function () use ($owner, $customer, $operation, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->tools->requireOwner($owner, $business);
            $plan = MarketingPlan::forCustomer($business)->lockForUpdate()->first();
            if ($plan && $plan->user_id !== $owner->id) {
                abort_unless($operation === 'save' && ! $this->hasApprover($plan, $business), 404);
            }
            if (($plan->revision ?? 0) !== (int) $input['revision']) {
                throw ValidationException::withMessages(['revision' => 'This plan changed. Refresh it and review the current version.']);
            }
            if ($operation === 'save') {
                $this->save($business, $owner, $plan ?? new MarketingPlan, $input);

                return;
            }
            abort_unless($plan !== null, 404);
            if ($operation === 'activate' && in_array($plan->status, ['draft', 'paused'], true)) {
                $selected = self::selected($this->roster($business, true), $plan->team);
                if (! $this->permissions->matches($plan, $business, $selected)) {
                    throw ValidationException::withMessages(['team' => 'The team, permissions or business settings changed. Edit and review the plan again.']);
                }
                if (! empty($plan->settings['automation']['actions']) && ($input['approve_automatic'] ?? false) !== true) {
                    throw ValidationException::withMessages(['approve_automatic' => 'Confirm the selected automatic tasks before starting this plan.']);
                }
                if (! empty($plan->settings['budget_guard']) && ($input['approve_pause'] ?? false) !== true) {
                    throw ValidationException::withMessages(['approve_pause' => 'Confirm permission to pause the specified Google Ads campaign.']);
                }
                $plan->next_at = $this->calendar->next($plan, CarbonImmutable::now());
                $plan->first_slot = $plan->next_at->setTimezone($plan->timezone)->toDateString();
                $plan->status = 'active';
                $plan->revision++;
                $plan->save();
                $this->logPermissions($plan, 'activated');
            } elseif ($operation === 'pause' && $plan->status === 'active') {
                $this->stop($plan, 'paused');
            } elseif ($operation === 'run' && $plan->status === 'active' && $plan->next_at) {
                if ($input['next_at'] !== $plan->next_at->toIso8601ZuluString() || ! $this->canRun($plan)) {
                    throw ValidationException::withMessages(['next_at' => 'That week has already been used. Refresh the plan to see the next check.']);
                }
                $this->process($business, $plan, $owner, true);
            } else {
                throw ValidationException::withMessages(['revision' => 'This action is no longer available. Review the current plan.']);
            }
        });
    }

    private function save(Customer $business, User $owner, MarketingPlan $plan, array $input): void
    {
        $team = $input['team'];
        $selected = self::selected($this->roster($business, true), $team);
        $roles = array_keys($selected);
        if (count($selected) !== count($team) || ! array_intersect($roles, InvestigationGoals::roles($input['goal']))) {
            throw ValidationException::withMessages(['team' => 'Choose available agents including at least one for your goal. Review any changes to access.']);
        }
        $channels = $input['channels'] ?? [];
        if ($channels && (! isset($selected['ad_creative_producer'])
            || (in_array('google_business_profile', $channels, true) && ! isset($selected['seo_auditor'])))) {
            throw ValidationException::withMessages(['channels' => 'Select Ad Creative Producer for social drafts and SEO Auditor for Google Business Profile.']);
        }
        if ($plan->status === 'active') {
            $this->cancelOutstanding($plan);
        }
        $plan->fill(['user_id' => $owner->id, 'customer_id' => $business->id, 'revision' => ($plan->revision ?? 0) + 1,
            'team' => $team, 'status' => 'draft', 'timezone' => $business->timezone ?: 'UTC',
            'reason' => null, 'first_slot' => null, 'next_at' => null,
            'settings' => [
                'objective' => $input['objective'], 'offer' => $input['offer'] ?? null, 'period' => $input['period'],
                'currency' => $business->billingCurrency(), 'goal' => $input['goal'], 'weekday' => (int) $input['weekday'], 'hour' => (int) $input['hour'],
                'budget_cents' => self::hundredths($input['budget'] ?? null), 'margin_bps' => self::hundredths($input['margin_percent'] ?? null),
                'promotions' => $input['promotions'] ?? [], 'channels' => $channels,
                'automation' => $this->permissions->settings($input['automation'] ?? [], $selected),
                'budget_guard' => $this->budgetGuard->save($business, $input, $selected),
                'modes' => array_map(fn ($entry) => $entry['work']['mode'], $selected),
            ],
        ])->save();
    }

    private static function hundredths(?string $amount): ?int
    {
        if ($amount === null) {
            return null;
        }
        [$whole,$fraction] = array_pad(explode('.', $amount), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    public function canRun(MarketingPlan $plan): bool
    {
        if (! $plan->next_at || $plan->status !== 'active') {
            return false;
        }

        return ! $plan->last_slot || CarbonImmutable::parse($plan->last_slot, $plan->timezone)
            ->setTime($plan->settings['hour'], 0)->isPast() && ! $plan->runs()->where('created_at', '>', now()->subDay())->exists();
    }

    public function schedule(MarketingPlan $plan, array $selected): array
    {
        $signals = [];
        $since = CarbonImmutable::now($plan->timezone)->subWeek()->startOfDay();
        foreach ($selected as $entry) {
            $hire = $entry['hire'];
            $actions = $this->outcomes->current($hire);
            if (! $actions || $actions['stale'] || CarbonImmutable::parse($actions['checked_at'])->lt($since)) {
                continue;
            }
            $actions['actions'] = array_filter($actions['actions'], fn ($row) => ($row['outcome'] ?? null) === 'worsened');
            $signals[] = ['uuid' => $hire->uuid, 'role' => $hire->role, 'plan' => $actions];
        }

        return $this->calendar->calendar($plan, array_keys($selected), $this->goals->suggest($signals, $selected, minimumTeam: 1));
    }

    public function tick(int $customerId, int $planId, int $revision): void
    {
        DB::transaction(function () use ($customerId, $planId, $revision) {
            $business = Customer::lockForUpdate()->find($customerId);
            $plan = MarketingPlan::forCustomer($customerId)->where('status', 'active')->where('revision', $revision)
                ->lockForUpdate()->find($planId);
            if (! $business || ! $plan || ! config('agent_work.enabled')) {
                return;
            }
            $owner = $plan->owner;
            if ($owner) {
                try {
                    $this->tools->requireOwner($owner, $business);
                } catch (AuthorizationException|HttpExceptionInterface) {
                    $owner = null;
                }
            }
            if (! $owner) {
                $this->stop($plan, 'blocked', 'The approving owner no longer has access. Review workspace ownership.');

                return;
            }
            $this->process($business, $plan, $owner, false);
        });
    }

    private function process(Customer $business, MarketingPlan $plan, User $owner, bool $early): void
    {
        $selected = self::selected($this->roster($business, true), $plan->team);
        if (! $this->permissions->matches($plan, $business, $selected)) {
            $this->stop($plan, 'blocked', 'A selected assignment, permission or business setting changed. Update the plan and review the team.');

            return;
        }
        // Wait for this investigation's creative report. Recording results and drafts in the same
        // transaction means a redelivery cannot produce duplicates, even if someone deletes a draft.
        foreach ($plan->runs()->forCustomer($business)->where('plan_revision', $plan->revision)
            ->whereNull('content_results')->lockForUpdate()->get() as $run) {
            $uuid = $run->delegations['ad_creative_producer']['work_uuid'] ?? null;
            if ($uuid && AgentWorkItem::forCustomer($business)->where('uuid', $uuid)
                ->whereIn('status', AgentWorkItem::OPEN_STATUSES)->where('deadline_at', '>', now())->exists()) {
                continue;
            }
            $run->update(['content_results' => $this->content->prepare($business, $plan, $run)]);
        }
        foreach ($plan->runs()->forCustomer($business)->where('plan_revision', $plan->revision)
            ->where('automation_status', 'waiting')->lockForUpdate()->get() as $run) {
            $this->followUps->process($owner, $business, $plan, $run, $selected);
        }
        if (! $plan->next_at || (! $early && $plan->next_at->isFuture())) {
            return;
        }
        $round = $this->schedule($plan, $selected)[0];
        $run = $this->manager->schedule($owner, $business, $plan, $round, $selected);
        if ($run->budget_result === 'checking') {
            CheckPlanBudget::dispatch($business->id, $run->id)->afterCommit();
        }
        $plan->last_slot = $round['date'];
        $plan->next_at = $this->calendar->next($plan, CarbonImmutable::now());
        $plan->save();
    }

    private function logPermissions(MarketingPlan $plan, string $operation): void
    {
        $settings = $plan->settings;
        if (empty($settings['automation']['actions']) && empty($settings['budget_guard'])) {
            return;
        }
        // Keep source identifiers, campaign details and brand wording out of application logs.
        $context = [
            'plan_id' => $plan->id, 'revision' => $plan->revision, 'owner_id' => $plan->user_id,
            'selected_tasks' => count($settings['automation']['actions'] ?? []),
            'limit' => $settings['automation']['max_follow_ups'] ?? null,
            'campaign_pause' => ! empty($settings['budget_guard']),
        ];
        DB::afterCommit(fn () => Log::info('Marketing plan permissions '.$operation, $context));
    }

    private function stop(MarketingPlan $plan, string $status, ?string $reason = null): void
    {
        $this->cancelOutstanding($plan);
        $plan->update(['status' => $status, 'reason' => $reason, 'next_at' => null, 'first_slot' => null, 'revision' => $plan->revision + 1]);
    }

    /** Only withdraw requests this revision actually created. Ordinary checks and reused work remain independent. */
    private function cancelOutstanding(MarketingPlan $plan): void
    {
        $this->logPermissions($plan, 'revoked');
        $this->budgetGuard->cancel($plan);
        $runs = $plan->runs()->forCustomer($plan->customer_id)->where('plan_revision', $plan->revision);
        (clone $runs)->where('automation_status', 'waiting')->update(['automation_status' => 'expired']);
        AgentFollowUp::forCustomer($plan->customer_id)->whereIn('agent_investigation_id', $runs->select('id'))
            ->whereIn('status', ['queued', 'running'])->update(['status' => 'cancelled', 'finished_at' => now()]);
        $keys = $plan->runs()->forCustomer($plan->customer_id)->where('plan_revision', $plan->revision)
            ->where('created_at', '>=', now()->subWeek())->pluck('request_id')->map(fn ($id) => 'plan:'.$id);
        $items = AgentWorkItem::forCustomer($plan->customer_id)->where('trigger', 'scheduled')->whereIn('request_key', $keys)
            ->whereIn('status', AgentWorkItem::OPEN_STATUSES)->orderBy('id')->lockForUpdate()->get();
        foreach ($items as $item) {
            $item->update(['status' => 'cancelled', 'finished_at' => now()]);
            $item->record('cancelled', null, ['reason' => 'marketing_plan_stopped']);
        }
    }
}
