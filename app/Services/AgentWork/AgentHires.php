<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\Pages\MonitorSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AgentHires
{
    public function __construct(
        private readonly AgentCatalogue $catalogue,
        private readonly ConnectedInputs $inputs,
    ) {}

    /** The operator agrees terms offline. This grants no advertising or payment rights. */
    public function assign(User $operator, Customer $business, string $key, array $input, array $modes, bool $weekly, ?string $uuid, ?int $version): AgentHire
    {
        abort_unless($operator->isFullAdmin() && ! $business->is_sandbox, 403);
        $this->catalogue->requireEnabled($business->id);
        $role = $this->catalogue->role($key);
        $settings = $role->settings($input);
        $this->validateModes($role, $modes);
        if ($weekly && ! isset($settings['input_mode']) && (! in_array($key, ['seo_auditor', 'competitor_analyst', 'tag_manager', 'paid_media_manager', 'reporting_analyst'], true)
            || filled($settings['performance_csv'] ?? null))) {
            throw ValidationException::withMessages(['weekly' => 'Weekly checks need a live data source. Run a saved brief or export manually.']);
        }
        if ($weekly && ($modes[$role->actions()[0]] ?? 'blocked') === 'blocked') {
            throw ValidationException::withMessages(['weekly' => 'Allow the primary action before scheduling work.']);
        }

        return DB::transaction(function () use ($operator, $business, $key, $role, $settings, $modes, $weekly, $uuid, $version) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $this->catalogue->requireEnabled($business->id);
            $hire = AgentHire::forCustomer($business)->where('role', $key)
                ->where('status', '!=', 'cancelled')->lockForUpdate()->first();
            if ($uuid !== $hire?->uuid || $version !== $hire?->scope_version) {
                throw ValidationException::withMessages(['hire' => 'The assignment changed. Reload this business before saving.']);
            }
            if ($hire?->usesOwnerSetup() || (! $hire && $business->agent_invite_only)) {
                throw ValidationException::withMessages(['hire' => 'The business owner manages sources for this agent.']);
            }
            if (isset($settings['monitor']) && ! MonitorSettings::matches($business, $settings['url'])) {
                throw ValidationException::withMessages(['url' => 'Use the exact website host registered to this business.']);
            }
            // Match the importer lock order when invalidating the previous reports.
            if (isset($settings['input_mode'])) {
                $settings = $this->inputs->bind($business->id, $settings);
            }
            if ($hire) {
                if (! $hire->operator_managed && ($hire->status !== 'pending' || $hire->billing_status !== 'pending' || $hire->billing_subscription_id)) {
                    throw ValidationException::withMessages(['hire' => 'A subscription already manages this assignment.']);
                }
                $this->invalidate($hire, $operator, 'scope_changed');
            } else {
                $hire = new AgentHire;
                $hire->customer_id = $business->id;
                $hire->role = $key;
                $hire->timezone = $business->timezone ?: 'UTC';
            }
            if (isset($settings['input_mode'])) {
                $hire->timezone = $business->timezone ?: 'UTC';
            }
            $hire->settings = $settings;
            $hire->operator_managed = true;
            $hire->status = $hire->status === 'paused' ? 'paused' : 'active';
            $hire->recurrence = $weekly ? ($settings['period'] ?? $settings['monitor_frequency'] ?? 'weekly') : 'manual';
            $hire->next_run_at = $weekly && $hire->status === 'active' ? WorkPeriod::nextRun($hire) : null;
            $this->saveSettings($hire, $role, $settings, $modes);

            return $hire;
        });
    }

    /** Called under the workspace and hire locks by AgentTools after a change of consent. */
    public function prepareInvitation(User $owner, Customer $business, AgentHire $hire, array $settings, bool $ready, bool $weekly): void
    {
        abort_unless($business->agent_invite_only && $owner->isOwnerOf($business)
            && $hire->customer_id === $business->id && $hire->operator_managed, 403);
        $this->invalidate($hire, $owner, 'tool_access_changed');
        $paused = $hire->status === 'paused';
        $hire->status = $paused ? 'paused' : ($ready ? 'active' : 'pending');
        $hire->timezone = $business->timezone ?: 'UTC';
        $hire->recurrence = $weekly && $ready ? 'weekly' : 'manual';
        $hire->next_run_at = $weekly && $hire->status === 'active' ? WorkPeriod::nextRun($hire) : null;
        $role = $this->catalogue->role($hire->role);
        // Only catalogue reads and drafts. Managed publication always uses
        // the existing separate, versioned business approval process.
        $action = $role->actions()[0];
        $this->saveSettings($hire, $role, $settings, $ready ? [$action => 'automatic'] : []);
        if ($hire->status === 'active') {
            app(AgentWork::class)->startInvitation($hire, $action, $owner);
        }
    }

    public function open(User $owner, Customer $business, string $role, array $input): AgentHire
    {
        $this->authorizeOwner($owner, $business);
        $this->catalogue->requireEnabled($business->id);
        // Public URL validation can involve DNS. Do it before taking database locks.
        $settings = $this->catalogue->role($role)->settings($input);

        abort_if(isset($settings['input_mode']) || isset($settings['monitor']), 403);

        return $this->openValidated($owner, $business, $role, $settings);
    }

    private function openValidated(User $owner, Customer $business, string $role, array $settings): AgentHire
    {
        return DB::transaction(function () use ($owner, $business, $role, $settings) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $this->authorizeOwner($owner, $business);
            $existing = AgentHire::forCustomer($business)->where('role', $role)
                ->where('status', '!=', 'cancelled')->lockForUpdate()->first();
            if ($existing) {
                if ($existing->payer_user_id !== $owner->id || $existing->settings != $settings) {
                    throw ValidationException::withMessages(['role' => 'This business already has an open hire for that role.']);
                }

                return $existing;
            }

            $hire = new AgentHire;
            $hire->customer_id = $business->id;
            $hire->payer_user_id = $owner->id;
            $hire->role = $role;
            $hire->settings = $settings;
            $hire->timezone = $business->timezone ?: 'UTC';
            $hire->save();

            return $hire;
        });
    }

    /**
     * Internal boundary for a verified paid period. No browser return, ad
     * subscription, or customer plan can activate a hire. Keep reconciliation
     * available when the pilot switch is off.
     */
    public function recordPaidThrough(
        int $customerId,
        int $hireId,
        int $payerId,
        string $subscriptionId,
        string $itemId,
        CarbonInterface $through,
    ): AgentHire {
        // Compare at the same precision used by the billing provider and the column.
        $through = $through->toImmutable()->utc()->startOfSecond();

        return DB::transaction(function () use ($customerId, $hireId, $payerId, $subscriptionId, $itemId, $through) {
            $hire = AgentHire::forCustomer($customerId)->where('payer_user_id', $payerId)
                ->lockForUpdate()->findOrFail($hireId);
            if ($hire->operator_managed || $hire->status === 'cancelled') {
                return $hire;
            }
            if (blank($subscriptionId) || blank($itemId)
                || ($hire->billing_subscription_id !== null && $hire->billing_subscription_id !== $subscriptionId)
                || ($hire->billing_item_id !== null && $hire->billing_item_id !== $itemId)) {
                throw ValidationException::withMessages(['billing' => 'Payment references do not match the hire.']);
            }
            if (! $through->isFuture() || $hire->paid_through?->greaterThanOrEqualTo($through)) {
                return $hire;
            }

            $hire->billing_subscription_id = $subscriptionId;
            $hire->billing_item_id = $itemId;
            $hire->billing_status = 'paid';
            $hire->paid_through = $through;
            if ($hire->status === 'pending') {
                $hire->status = 'active';
            }
            $hire->save();

            return $hire;
        });
    }

    /**
     * Replace the complete permission set for the confirmed target.
     * Omitting an action revokes it, including on a change of URL.
     *
     * @param  array<string, string>  $modes
     */
    public function configure(User $owner, Customer $business, AgentHire $snapshot, array $input, array $modes): AgentHire
    {
        $this->authorizeOwner($owner, $business);
        $this->catalogue->requireEnabled($business->id);
        $role = $this->catalogue->role($snapshot->role);
        $settings = $role->settings($input);
        abort_if(isset($settings['input_mode']) || isset($settings['monitor']), 403);
        $this->validateModes($role, $modes);

        return DB::transaction(function () use ($owner, $business, $snapshot, $role, $settings, $modes) {
            $hire = $this->lockForOwner($owner, $business, $snapshot->id);
            abort_if($hire->operator_managed && ! $owner->isFullAdmin(), 403);
            if ($hire->status === 'cancelled' || $hire->role !== $snapshot->role || $hire->scope_version !== $snapshot->scope_version) {
                throw ValidationException::withMessages(['hire' => 'This hire has changed. Reload before saving.']);
            }

            $this->invalidate($hire, $owner, 'scope_changed');
            $this->saveSettings($hire, $role, $settings, $modes);

            return $hire;
        });
    }

    private function validateModes(AgentRole $role, array $modes): void
    {
        Validator::make(['actions' => $modes], [
            'actions' => ['array:'.implode(',', $role->actions())],
            'actions.*' => ['string', Rule::in(['blocked', 'approval', 'automatic'])],
        ])->validate();
    }

    private function saveSettings(AgentHire $hire, AgentRole $role, array $settings, array $modes): void
    {
        $hire->settings = $settings;
        $hire->save();
        $hire->rules()->delete();
        foreach ($modes as $action => $mode) {
            $hire->rules()->create([
                'customer_id' => $hire->customer_id, 'target' => $role->target($settings),
                'action' => $action, 'mode' => $mode,
            ]);
        }
    }

    public function pause(User $owner, Customer $business, int $hireId): AgentHire
    {
        return $this->transition($owner, $business, $hireId, 'paused');
    }

    public function resume(User $owner, Customer $business, int $hireId): AgentHire
    {
        $this->catalogue->requireEnabled($business->id);

        return $this->transition($owner, $business, $hireId, 'active');
    }

    public function cancel(User $owner, Customer $business, int $hireId): AgentHire
    {
        return $this->transition($owner, $business, $hireId, 'cancelled');
    }

    /** Lock hire before item in every transaction that changes agent work. */
    public function lockForOwner(User $owner, Customer $business, int $hireId): AgentHire
    {
        $this->authorizeOwner($owner, $business);

        return AgentHire::forCustomer($business)->whereHas('customer')->lockForUpdate()->findOrFail($hireId);
    }

    private function authorizeOwner(User $owner, Customer $business): void
    {
        Gate::forUser($owner)->authorize('manage', [AgentHire::class, $business]);
    }

    /** @param  'active'|'paused'|'cancelled'  $next */
    private function transition(User $owner, Customer $business, int $hireId, string $next): AgentHire
    {
        return DB::transaction(function () use ($owner, $business, $hireId, $next) {
            $hire = $this->lockForOwner($owner, $business, $hireId);
            abort_if($hire->operator_managed && ! $owner->isFullAdmin(), 403);
            if ($hire->status === $next) {
                return $hire;
            }
            $allowed = match ($next) {
                'active' => $hire->status === 'paused' && $hire->hasWorkAccess(),
                'paused' => $hire->status === 'active',
                'cancelled' => true,
            };
            if (! $allowed) {
                throw ValidationException::withMessages(['hire' => 'This hire cannot make that change.']);
            }

            $hire->status = $next;
            if ($next === 'active' && ! empty($hire->settings['invited']) && ! $hire->rules()->exists()) {
                $hire->status = 'pending';
            }
            if ($hire->status === 'active' && $hire->operator_managed && $hire->recurrence !== 'manual') {
                $hire->next_run_at = WorkPeriod::nextRun($hire);
            }
            if ($next === 'paused') {
                ActionPlans::pause($hire);
            }
            if ($next !== 'active') {
                $this->invalidate($hire, $owner, $next);
                $hire->next_run_at = null;
            }
            if ($next === 'cancelled') {
                $hire->cancelled_at = now();
            }
            $hire->save();

            return $hire;
        });
    }

    private function invalidate(AgentHire $hire, User $owner, string $reason): void
    {
        $hire->scope_version++;
        $hire->workItems()->whereNotNull('period_end')->where('needs_refresh', true)->update(['needs_refresh' => false]);
        $items = $hire->workItems()->whereIn('status', AgentWorkItem::OPEN_STATUSES)->lockForUpdate()->get();
        foreach ($items as $item) {
            $item->status = 'cancelled';
            $item->finished_at = now();
            $item->save();
            $item->record('cancelled', $owner, ['reason' => $reason]);
        }
    }
}
