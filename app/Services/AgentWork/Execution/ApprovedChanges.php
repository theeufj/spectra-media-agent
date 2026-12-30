<?php

namespace App\Services\AgentWork\Execution;

use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Marketing\BrandRules;

/** The caller holds the business lock. Never grant authority from a reporting connection. */
final class ApprovedChanges
{
    public function record(Customer $business, User $owner, MarketingDestination $bound, AgentHire $hire,
        array $snapshot, ?ContentPost $post = null, ?string $task = null, ?AgentInvestigation $budgetRun = null): MarketingExecution
    {
        $this->available($business, $bound, $post, $budgetRun);
        $expires = $budgetRun ? $budgetRun->created_at->copy()->addMinutes(15) : now()->addMinutes(15);
        if ($post?->publish_at && $post->publish_at->lt($expires)) {
            $expires = $post->publish_at;
        }
        if (! $expires->isFuture()) {
            throw new ExecutionBlocked('This preview has expired.');
        }
        $preview = $snapshot['preview'] ?? null;
        $payload = $snapshot['payload'] ?? null;
        if (! is_array($preview) || ! $preview || ! array_all($preview, fn ($v) => is_string($v))
            || ! is_array($payload) || ! $payload || strlen(json_encode($preview, JSON_THROW_ON_ERROR)) > 131072
            || strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > 262144) {
            throw new ExecutionBlocked('The full change could not be previewed safely.');
        }
        $action = new MarketingExecution([
            'customer_id' => $business->id, 'marketing_destination_id' => $bound->id, 'channel' => $bound->channel,
            'agent_hire_id' => $hire->id, 'scope_version' => $hire->scope_version, 'revision' => $bound->revision,
            'follow_up_uuid' => $task, 'requested_by' => $owner->id, 'status' => 'review',
            'content_post_id' => $post?->id, 'publish_at' => $post?->publish_at, 'budget_investigation_id' => $budgetRun?->id,
            'preview' => $preview, 'payload' => $payload, 'expires_at' => $expires,
        ]);
        $action->setUniqueIds();
        $action->approval_digest = $this->digest($business, $bound, $action, $post);
        $action->save();

        return $action;
    }

    /** The business lock serialises checks and inserts. Scheduled posts can share a target at different times. */
    private function available(Customer $business, MarketingDestination $bound, ?ContentPost $post, ?AgentInvestigation $budgetRun): void
    {
        $pending = MarketingExecution::forCustomer($business)->where('marketing_destination_id', $bound->id)
            ->whereIn('status', ['review', 'queued', 'scheduled', 'running', 'unconfirmed']);
        if ($post?->publish_at) {
            $pending->where(fn ($q) => $q->where('status', 'unconfirmed')->orWhere('publish_at', $post->publish_at));
        } elseif (! $budgetRun) {
            $pending->where(fn ($q) => $q->whereNull('publish_at')->orWhereIn('status', ['running', 'unconfirmed']));
        }
        if ($pending->exists()) {
            throw new ExecutionBlocked('There is already a pending action for this destination. Finish or cancel it first.');
        }
    }

    public function verify(Customer $business, MarketingDestination $bound, MarketingExecution $action, ?ContentPost $post): void
    {
        if (! $action->approval_digest || ! hash_equals($action->approval_digest, $this->digest($business, $bound, $action, $post))) {
            throw new ExecutionBlocked('The reviewed change, destination or plan rules changed. Cancel and preview again.');
        }
    }

    /** Only the approval transition may replace the review deadline with a scheduled execution window. */
    public function approve(Customer $business, MarketingDestination $bound, MarketingExecution $action, ?ContentPost $post): void
    {
        $action->status = $action->publish_at ? 'scheduled' : 'queued';
        $action->approved_at = now()->toImmutable();
        if ($action->publish_at) {
            $action->expires_at = $action->publish_at->addMinutes(15);
        }
        $action->approval_digest = $this->digest($business, $bound, $action, $post);
        $action->save();
    }

    /** Persist only the encrypted digest. Include destination credentials in the comparison, never in the preview. */
    private function digest(Customer $business, MarketingDestination $bound, MarketingExecution $action, ?ContentPost $post): string
    {
        $rules = $this->rules($business, $action);
        $account = match ($action->channel) {
            'google_ads' => [AgentTools::managedAccount($business), $business->google_ads_link_status,
                $business->google_ads_manager_customer_id, $business->billingCurrency()],
            'facebook', 'instagram' => $business->facebook_page_id,
            'wordpress' => $business->website,
            'google_business_profile', 'mailchimp', 'hubspot' => null,
            'google_search' => [$business->website, AgentTools::managedAccount($business), $business->google_ads_link_status, $business->google_ads_manager_customer_id, $business->billingCurrency()],
            default => throw new ExecutionBlocked('This action is unavailable.'),
        };

        return hash('sha256', json_encode([
            $business->uuid, $account, $action->uuid, $action->customer_id, $action->requested_by, $action->channel,
            $action->marketing_destination_id, $bound->target, $bound->binding, $action->revision,
            $action->agent_hire_id, $action->scope_version, $action->follow_up_uuid, $action->budget_investigation_id,
            $action->content_post_id, $post?->revision, $post?->content, $action->publish_at?->timestamp,
            $action->expires_at->timestamp, $action->approved_at?->timestamp, $action->preview, $action->payload, $rules,
        ], JSON_THROW_ON_ERROR));
    }

    /** Evaluate the actual customer-facing words, excluding provider labels, URLs and unchanged fields. */
    private function rules(Customer $business, MarketingExecution $action): array
    {
        $plan = MarketingPlan::forCustomer($business)->where('status', 'active')->lockForUpdate()->first();
        $payload = $action->payload;
        if ($action->channel === 'google_ads') {
            // Enabling cannot defeat an active plan's pause rule. The adapter also enforces the owner's exact ceiling.
            if (($payload['input']['status'] ?? null) === 'PAUSED' || ! $plan || ! isset($plan->settings['budget_guard'])) {
                return [];
            }
            if (($payload['input']['status'] ?? null) === 'BUDGET') {
                $payload['snapshot']['micros'] = PaidLimits::micros($payload['input']['daily_budget'] ?? null);
            }
            app(PlanBudgetGuard::class)->checkEnable($business, $plan, $payload);

            return $plan->settings['budget_guard'];
        }

        if ($action->channel === 'hubspot') {
            return [];
        }
        $automation = $plan?->settings['automation'] ?? [];
        $rules = array_intersect_key($automation, ['blocked_terms' => true, 'required_terms' => true]);
        if (! BrandRules::valid($rules)) {
            throw new ExecutionBlocked('Review the active marketing plan’s brand rules before continuing.');
        }
        if (empty($rules['blocked_terms']) && empty($rules['required_terms'])) {
            return [];
        }
        if ($action->channel === 'google_search' && ! BrandRules::allows($payload['headlines'][0] ?? '', $rules)) {
            throw new ExecutionBlocked('The first pinned headline must meet the active plan’s required and blocked terms.');
        }
        $preview = $action->preview;
        $copies = match ($action->channel) {
            'google_search' => [implode("\n", [...$payload['headlines'], ...$payload['descriptions']])],
            // An exact revision-checked removal adds no new copy. Keep the rules in its approval digest.
            'wordpress' => isset($payload['experiment']['restore_uuid']) && ($payload['changes'] ?? null) === []
                ? [] : [implode("\n", $payload['changes'] ?? [])],
            'mailchimp' => $this->emailCopies($preview),
            'instagram', 'facebook', 'google_business_profile' => [$payload['message'] ?? ''],
            default => throw new ExecutionBlocked('This action has no approved content checks.'),
        };
        foreach ($copies as $copy) {
            if (! BrandRules::allows($copy, $rules)) {
                throw new ExecutionBlocked('The proposed copy does not meet the active marketing plan’s brand rules. Review the wording and preview again.');
            }
        }

        return $rules;
    }

    private function emailCopies(array $preview): array
    {
        $header = ($preview['Subject'] ?? '')."\n".($preview['Preview text'] ?? '')."\n";
        // Hidden styles and markup are not evidence that a required phrase is present.
        $html = preg_replace('~<(script|style|head)\b[^>]*>.*?</\1>~is', '', $preview['HTML source'] ?? '') ?? '';
        $copies = [$header.html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        if (trim($preview['Plain text'] ?? '') !== '') {
            $copies[] = $header.$preview['Plain text'];
        }

        return $copies;
    }

    public function receipt(array $receipt): array
    {
        foreach (['reference', 'summary'] as $key) {
            if (! is_string($receipt[$key] ?? null) || trim($receipt[$key]) === '' || strlen($receipt[$key]) > 2048) {
                throw new \UnexpectedValueException('Provider confirmation is incomplete.');
            }
        }

        return array_intersect_key($receipt, ['reference' => true, 'summary' => true]);
    }
}
