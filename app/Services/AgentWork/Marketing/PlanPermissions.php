<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Services\AgentWork\Execution\PlanBudgetGuard;
use Illuminate\Validation\ValidationException;

/** Authorise exact, code-defined specialist tasks, never the recommendation's prose or a provider write. */
final readonly class PlanPermissions
{
    public function __construct(private FollowUpTasks $tasks, private PlanBudgetGuard $budgetGuard) {}

    public function options(?array $entry): array
    {
        if (($entry['work']['mode'] ?? null) !== 'automatic') {
            return [];
        }
        $hire = $entry['hire'];
        $keys = match ($hire->role) {
            'conversion_manager' => ['verify_key_event', 'missing_website_event', 'missing_website_confirmation',
                'website_only', 'unconfirmed_on_provider', 'duplicate_rows', 'extra_confirmations'],
            'reporting_analyst' => ['traffic_without_lift', 'compare_traffic', 'report_ad_coverage'],
            'paid_media_manager' => ['verify_delivery', 'budget_overrun', 'refresh_spend', 'google_dates', 'microsoft_dates'],
            'ad_creative_producer' => ['review_draft', 'test_headlines'],
            'crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager' => TeamFollowUp::keys($hire->role),
            default => PageFollowUp::keys($hire->role),
        };
        // Several report formats describe the same task. Pin the whole set, including the
        // reviewed wording, so changes to task definitions require a fresh owner decision.
        $groups = [];
        foreach ($keys as $key) {
            $description = $this->tasks->describe($hire->role, $key);
            if ($description) {
                $groups[$description][] = $key;
            }
        }
        $options = [];
        foreach ($groups as $description => $steps) {
            $id = hash('sha256', json_encode([MarketingPlans::ref($hire), $hire->role, $entry['work'], $steps, $description], JSON_THROW_ON_ERROR));
            $options[] = ['id' => $id, 'key' => $steps[0], 'description' => $description, 'steps' => $steps];
        }

        return $options;
    }

    public function settings(array $input, array $selected): array
    {
        $rules = [
            'actions' => $input['actions'] ?? [],
            'max_follow_ups' => (int) ($input['max_follow_ups'] ?? 5),
            'blocked_terms' => $input['blocked_terms'] ?? [],
            'required_terms' => $input['required_terms'] ?? [],
        ];
        if (! BrandRules::valid($rules)) {
            throw ValidationException::withMessages(['automation' => 'Check your brand rules for empty or conflicting phrases.']);
        }
        if (! $this->current($rules, $selected)) {
            throw ValidationException::withMessages(['automation' => 'Choose current tasks for automatic agents in this plan.']);
        }

        return $rules;
    }

    public function matches(MarketingPlan $plan, Customer $business, array $selected): bool
    {
        $settings = $plan->settings;
        $modes = $settings['modes'] ?? [];
        $current = array_map(fn ($entry) => $entry['work']['mode'], $selected);
        ksort($modes);
        ksort($current);

        return $current !== [] && count($selected) === count($plan->team) && $plan->timezone === ($business->timezone ?: 'UTC')
            && ($settings['currency'] ?? null) === $business->billingCurrency() && $modes === $current
            && $this->current($settings['automation'] ?? [], $selected)
            && $this->budgetGuard->matches($business, $plan);
    }

    private function current(array $rules, array $selected): bool
    {
        if (! $rules) {
            return true; // Plans created before standing permissions.
        }
        $ids = $rules['actions'] ?? null;
        $max = $rules['max_follow_ups'] ?? null;
        if (! is_array($ids) || ! is_int($max) || $max < 1 || $max > 20 || ! BrandRules::valid($rules)) {
            return false;
        }
        foreach ($selected as $entry) {
            if (! $ids) {
                break;
            }
            $ids = array_diff($ids, array_column($this->options($entry), 'id'));
        }

        return ! $ids;
    }

    public function allows(array $rules, AgentHire $hire, array $work, string $step): bool
    {
        foreach ($this->options(compact('hire', 'work')) as $option) {
            if (in_array($step, $option['steps'], true) && in_array($option['id'], $rules['actions'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
