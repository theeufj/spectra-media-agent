<?php

namespace App\Services\AgentWork\Execution;

use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Marketing\MarketingPlans;
use App\Services\AgentWork\Marketing\PlanPermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Weekly safeguard on one verified campaign. Reporting grants and monthly plans never authorise a write. */
final readonly class PlanBudgetGuard
{
    public function __construct(private Destinations $destinations, private AgentTools $tools) {}

    public function option(Customer $business): ?array
    {
        $destination = MarketingDestination::forCustomer($business)->where('channel', 'google_ads')->first();
        $binding = $destination?->binding;
        $account = AgentTools::managedAccount($business);
        if (! $destination || ! $binding || ! $account || $account !== $binding['customer_id']
            || $business->billingCurrency() !== $binding['currency'] || ! $this->destinations->hire($business, $destination)) {
            return null;
        }

        // Rebinding even the same campaign requires fresh consent.
        $ref = hash('sha256', json_encode([$business->uuid, $destination->id, $destination->revision, $destination->target,
            $destination->agent_hire_id, $account, $binding['campaign_id'], $binding['currency'],
            $business->google_ads_link_status, $business->google_ads_manager_customer_id], JSON_THROW_ON_ERROR));

        return ['ref' => $ref, 'account' => $account, 'campaign' => $binding['campaign_id'], 'currency' => $binding['currency']];
    }

    public function save(Customer $business, array $input, array $selected): ?array
    {
        $target = $input['budget_target'] ?? null;
        $limit = $input['pause_above'] ?? null;
        if ($target === null && $limit === null) {
            return null;
        }
        $option = $this->option($business);
        if (! $option || $target !== $option['ref'] || ($selected['paid_media_manager']['work']['mode'] ?? null) !== 'automatic') {
            throw ValidationException::withMessages(['budget_target' => 'Select an automatic Paid Media Manager and review the current Google Ads campaign.']);
        }
        if (! is_string($limit) || ! preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $limit) || ! self::micros($limit)) {
            throw ValidationException::withMessages(['pause_above' => 'Enter a positive average daily budget with up to two decimal places.']);
        }

        return $option + ['pause_above' => $limit];
    }

    private static function micros(string $limit): int
    {
        [$whole, $fraction] = array_pad(explode('.', $limit), 2, '');

        return (int) $whole * 1000000 + (int) str_pad($fraction, 2, '0') * 10000;
    }

    public function matches(Customer $business, MarketingPlan $plan): bool
    {
        $guard = $plan->settings['budget_guard'] ?? null;
        if ($guard === null) {
            return true;
        }
        $option = $this->option($business);

        return $plan->customer_id === $business->id && $option && ($plan->settings['modes']['paid_media_manager'] ?? null) === 'automatic'
            && is_string($guard['pause_above'] ?? null) && preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D', $guard['pause_above'])
            && self::micros($guard['pause_above']) > 0 && $guard === $option + ['pause_above' => $guard['pause_above']];
    }

    public function results(Customer $business, Collection $runs): array
    {
        $checks = $runs->where('customer_id', $business->id)->whereNotNull('budget_result')->keyBy('id');
        if ($checks->isEmpty()) {
            return [];
        }
        $statuses = MarketingExecution::forCustomer($business)->whereIn('budget_investigation_id', $checks->keys())
            ->pluck('status', 'budget_investigation_id');

        return $checks->map(fn ($run) => $statuses[$run->id] ?? match ($run->budget_result) {
            'checking', 'reading' => $run->created_at->lt(now()->subMinutes(15)) ? 'expired' : 'checking',
            'queued' => 'blocked',
            default => $run->budget_result,
        })->all();
    }

    /** Called under the same business lock as plan pause and edit. */
    public function cancel(MarketingPlan $plan): void
    {
        $checks = $plan->runs()->forCustomer($plan->customer_id)->where('plan_revision', $plan->revision)->whereNotNull('budget_result');
        (clone $checks)->whereIn('budget_result', ['checking', 'reading'])->update(['budget_result' => 'cancelled']);
        MarketingExecution::forCustomer($plan->customer_id)->whereIn('budget_investigation_id', $checks->select('id'))
            ->where('status', 'queued')->update(['status' => 'cancelled', 'finished_at' => now(), 'payload' => null]);
    }

    /**
     * Claim once, read the provider outside locks, then compare under a fresh lock.
     * Missing, stale or unverifiable data cannot trigger a pause.
     */
    public function check(int $businessId, int $runId): void
    {
        try {
            $claim = DB::transaction(function () use ($businessId, $runId) {
                $business = Customer::lockForUpdate()->findOrFail($businessId);
                $run = AgentInvestigation::forCustomer($business)->where('budget_result', 'checking')->lockForUpdate()->find($runId);
                if (! $run) {
                    return null;
                }
                [, $bound] = $this->authority($business, $run);
                $run->update(['budget_result' => 'reading']);

                return [$business, $bound->binding];
            });
            if (! $claim) {
                return;
            }
            [$business, $binding] = $claim;
            try {
                $snapshot = $this->destinations->adapter('google_ads')->prepare($business, $binding, ['status' => 'PAUSED']);
            } catch (ExecutionBlocked $e) {
                if ($e->getCode() !== GoogleCampaign::ALREADY_PAUSED) {
                    throw $e;
                }
                $snapshot = null;
            }
            $result = DB::transaction(function () use ($businessId, $runId, $snapshot) {
                $business = Customer::lockForUpdate()->findOrFail($businessId);
                $run = AgentInvestigation::forCustomer($business)->where('budget_result', 'reading')->lockForUpdate()->findOrFail($runId);
                [$owner, $bound, $hire, $rule] = $this->authority($business, $run);
                if ($snapshot === null || ! $this->overLimit($rule, $snapshot['payload'])) {
                    $run->update(['budget_result' => $snapshot ? 'within_limit' : 'already_paused']);

                    return ['investigation' => $run->uuid, 'result' => $run->budget_result];
                }

                // A pending manual change or an uncertain write takes precedence.
                if (MarketingExecution::forCustomer($business)->where('marketing_destination_id', $bound->id)
                    ->whereIn('status', ['review', 'queued', 'scheduled', 'running', 'unconfirmed'])->exists()) {
                    throw new ExecutionBlocked('A previous action needs attention first.');
                }
                $action = MarketingExecution::create([
                    'customer_id' => $business->id, 'marketing_destination_id' => $bound->id, 'channel' => 'google_ads',
                    'agent_hire_id' => $hire->id, 'scope_version' => $hire->scope_version, 'revision' => $bound->revision,
                    'requested_by' => $owner->id, 'status' => 'review', 'budget_investigation_id' => $run->id,
                    'preview' => ['Marketing plan' => 'Automatic pause above '.$rule['currency'].' '.$rule['pause_above'].' average daily budget.'] + $snapshot['preview'],
                    'payload' => $snapshot['payload'], 'expires_at' => $run->created_at->copy()->addMinutes(15),
                ]);
                $run->update(['budget_result' => 'queued']);
                // No intermediate review is committed. The ordinary worker and recovery flow own the write.
                app(MarketingActions::class)->decide($owner, $business, $action, false);

                return ['investigation' => $run->uuid, 'result' => 'queued', 'action' => $action->uuid];
            });
            Log::info('Marketing plan budget checked', $result);
        } catch (ExecutionBlocked|AuthorizationException|ModelNotFoundException|HttpExceptionInterface $e) {
            if ($e instanceof HttpExceptionInterface && ! in_array($e->getStatusCode(), [403, 404], true)) {
                throw $e;
            }
            $changed = AgentInvestigation::forCustomer($businessId)->whereKey($runId)->whereIn('budget_result', ['checking', 'reading'])
                ->update(['budget_result' => 'blocked']);
            if ($changed) {
                Log::notice('Marketing plan budget check blocked', ['investigation_id' => $runId]);
            }
        }
    }

    /** Require the exact active plan, owner, team, automatic mode and bound advertiser on every transition. */
    private function authority(Customer $business, AgentInvestigation $run): array
    {
        $plan = MarketingPlan::forCustomer($business)->where('status', 'active')->where('revision', $run->plan_revision)
            ->where('user_id', $run->requested_by)->lockForUpdate()->findOrFail($run->marketing_plan_id);
        $owner = $plan->owner;
        if (! $owner || ! $run->planned_for || $run->agent_connection_id || $run->share_with_ai
            || ! $run->created_at->gt(now()->subMinutes(15)) || ! ($plan->settings['budget_guard'] ?? null)) {
            throw new ExecutionBlocked('The budget instruction is no longer available.');
        }
        $this->tools->requireOwner($owner, $business);
        $plans = app(MarketingPlans::class);
        $roster = $plans->roster($business, true);
        $selected = MarketingPlans::selected($roster, $plan->team);
        $bound = MarketingDestination::forCustomer($business)->where('channel', 'google_ads')->lockForUpdate()->firstOrFail();
        $hire = $selected['paid_media_manager']['hire'] ?? null;
        if (! $hire || $hire->id !== $bound->agent_hire_id || ! app(PlanPermissions::class)->matches($plan, $business, $selected)) {
            throw new ExecutionBlocked('The plan team or permissions changed.');
        }

        return [$owner, $bound, $hire, $plan->settings['budget_guard']];
    }

    private function overLimit(array $rule, array $payload): bool
    {
        $state = $payload['snapshot'] ?? [];
        if (($payload['input'] ?? null) !== ['status' => 'PAUSED'] || ($state['status'] ?? null) !== 'ENABLED'
            || ($state['account'] ?? null) !== $rule['account'] || ($state['campaign'] ?? null) !== $rule['campaign']
            || ($state['currency'] ?? null) !== $rule['currency'] || ! is_int($state['micros'] ?? null) || $state['micros'] < 1) {
            throw new ExecutionBlocked('Only the selected enabled campaign can be paused.');
        }

        return $state['micros'] > self::micros($rule['pause_above']);
    }

    /** The caller owns the business and execution locks. */
    public function authorise(Customer $business, MarketingExecution $action): void
    {
        $run = AgentInvestigation::forCustomer($business)->where('budget_result', 'queued')->lockForUpdate()->findOrFail($action->budget_investigation_id);
        [$owner, $bound, $hire, $rule] = $this->authority($business, $run);
        if ($action->channel !== 'google_ads' || $action->customer_id !== $business->id || $action->requested_by !== $owner->id
            || $action->marketing_destination_id !== $bound->id || $action->revision !== $bound->revision
            || $action->agent_hire_id !== $hire->id || $action->scope_version !== $hire->scope_version
            || ! $action->expires_at->isFuture() || ! $action->payload || ! $this->overLimit($rule, $action->payload)) {
            throw new ExecutionBlocked('The pause no longer meets the approved conditions.');
        }
    }

    /** Check again after Google's last read. Release all locks before the one status-only mutation. */
    public function beforeWrite(MarketingExecution $action): void
    {
        try {
            DB::transaction(function () use ($action) {
                $business = Customer::lockForUpdate()->findOrFail($action->customer_id);
                $current = MarketingExecution::forCustomer($business)->where('status', 'running')->lockForUpdate()->findOrFail($action->id);
                if ($current->payload !== $action->payload || ! $current->approved_at) {
                    throw new ExecutionBlocked('The pause changed during verification.');
                }
                $this->authorise($business, $current);
            });
        } catch (AuthorizationException|ModelNotFoundException|HttpExceptionInterface) {
            throw new ExecutionBlocked('The pause is no longer authorised.');
        }
    }
}
