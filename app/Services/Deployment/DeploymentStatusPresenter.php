<?php

namespace App\Services\Deployment;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\Strategy;
use Carbon\CarbonImmutable;

/** Read stored deployment and delivery evidence without changing lifecycle state. */
class DeploymentStatusPresenter
{
    private function unresolvedChange(Campaign $campaign): bool
    {
        $billingState = $campaign->billing_pause_receipt['state'] ?? null;

        return in_array($billingState, ['pending', 'restarting'], true)
            || (($billingState === 'review' || $campaign->spend_safety_hold) && $campaign->platform_status !== 'PAUSED');
    }

    /**
     * The list and customer notifications must be at least as conservative as
     * the individual deployment rows. One verified placement cannot speak for
     * the rest of a campaign.
     */
    public function campaignStatus(Campaign $campaign): string
    {
        if ($this->unresolvedChange($campaign)) {
            return 'needs_review';
        }
        if (in_array($campaign->status, [CampaignStatus::Completed, CampaignStatus::Ended], true)) {
            return $campaign->status->value;
        }
        if ($campaign->customer?->service_type === 'setup_only') {
            return $campaign->platform_status === 'PAUSED' ? 'paused' : 'unknown';
        }
        if ($campaign->status === CampaignStatus::Paused) {
            return 'paused';
        }

        $states = [];
        foreach ($campaign->strategies as $strategy) {
            if (! $strategy->deployment_status && ! $strategy->hasDeploymentFootprint()) {
                continue;
            }
            if ($strategy->deployment_status === 'skipped_plan' && ! $strategy->hasDeploymentFootprint()) {
                continue;
            }
            if ($strategy->deployment_error || in_array($strategy->deployment_status, ['failed', 'deploy_unverified'], true)) {
                return 'needs_review';
            }

            $delivery = $this->present($campaign, $strategy)['delivery_status']['status'] ?? 'unknown';
            if ($delivery === 'needs_review') {
                return 'needs_review';
            }
            $states[$delivery] = true;
        }

        if ($states === []) {
            return match ($campaign->status) {
                CampaignStatus::Active => 'unknown',
                CampaignStatus::PendingAdminDeployment => 'pending_admin_deployment',
                default => 'draft',
            };
        }

        return count($states) === 1 ? array_key_first($states) : 'mixed';
    }

    /** @return array{deployment_complete: bool, configuration_verification: mixed, delivery_status: ?array{status: string, checked_at: ?string, reason: ?string, ad_strength?: string}} */
    public function present(Campaign $campaign, Strategy $strategy): array
    {
        if ($strategy->deployment_status === CampaignLaunchIntent::WAITING) {
            return ['deployment_complete' => false, 'configuration_verification' => null,
                'delivery_status' => ['status' => 'awaiting_activation', 'checked_at' => null, 'reason' => 'Account access or funding is still pending.']];
        }

        $metadata = $strategy->execution_result['metadata'] ?? [];
        $configuration = $metadata['configuration_verification'] ?? null;
        $scope = $configuration['scope'] ?? null;
        $checked = $this->date($configuration['checked_at'] ?? null);
        $failed = in_array($strategy->deployment_status, ['failed', 'deploy_unverified'], true)
            || (bool) $strategy->deployment_error || ($configuration['passed'] ?? null) === false;
        $deployed = in_array($strategy->deployment_status, Strategy::DEPLOYED_STATUSES, true);
        $configurationPassed = $deployed && ! $failed && ($configuration['passed'] ?? null) === true
            && ($configuration['issues'] ?? []) === [] && $checked !== null && $checked->lessThanOrEqualTo(now())
            && in_array($scope, ['configuration_and_goals', 'paused_objects'], true)
            && $strategy->deployed_at !== null && $checked->greaterThanOrEqualTo($strategy->deployed_at);
        $complete = ! $failed && ($configurationPassed || $strategy->deployment_status === 'verified' && $configuration === null);
        $delivery = ['status' => 'unknown', 'checked_at' => null, 'reason' => 'Current delivery has not been confirmed.'];

        if ($this->unresolvedChange($campaign) && ! $failed) {
            $delivery['reason'] = 'A spending safeguard needs review. Check the current platform status before making changes.';

            return ['deployment_complete' => $complete, 'configuration_verification' => $configuration, 'delivery_status' => $delivery];
        }

        if ($deployed && ! $failed && array_key_exists('facebook_activation_pending', $metadata)) {
            $paused = $campaign->status === CampaignStatus::Paused
                || $metadata['facebook_activation_pending'] === false;
            $activated = $strategy->deployment_status === 'active';
            $delivery = [
                'status' => $paused ? 'paused' : ($activated ? 'enabled' : 'awaiting_activation'),
                'checked_at' => $activated ? $strategy->updated_at?->toIso8601String() : null,
                'reason' => $paused ? 'This Meta campaign is paused.'
                    : ($activated ? 'Meta confirmed that the campaign is enabled. Check campaign reporting for delivery.'
                        : 'The ads are staged. Site to Spend will enable delivery after the launch checks pass.'),
            ];

            return ['deployment_complete' => $complete || $activated, 'configuration_verification' => $configuration, 'delivery_status' => $delivery];
        }

        if (! $failed && $strategy->awaitsActivation() && $campaign->customer?->service_type !== 'setup_only'
            && $campaign->status !== CampaignStatus::Paused) {
            return ['deployment_complete' => $complete, 'configuration_verification' => $configuration,
                'delivery_status' => ['status' => 'awaiting_activation', 'checked_at' => null, 'reason' => 'The ads are staged and awaiting activation.']];
        }

        if (! str_contains(strtolower($strategy->platform ?? ''), 'google')) {
            return ['deployment_complete' => $complete, 'configuration_verification' => $configuration, 'delivery_status' => null];
        }

        if ($failed) {
            $delivery['status'] = 'needs_review';
            $delivery['reason'] = 'Deployment configuration needs review.';
        } elseif ($campaign->customer?->service_type === 'setup_only' && $campaign->platform_status !== 'PAUSED') {
            $delivery['reason'] = 'We have not confirmed the pause in Google Ads.';
        } elseif ($campaign->customer?->service_type === 'setup_only' || $campaign->status === CampaignStatus::Paused) {
            $delivery['status'] = 'paused';
            $delivery['reason'] = 'This campaign is paused.';
        } else {
            $delivery = $this->googleDelivery($campaign, $strategy, $metadata, $configurationPassed && $scope === 'configuration_and_goals');
        }

        return ['deployment_complete' => $complete, 'configuration_verification' => $configuration, 'delivery_status' => $delivery];
    }

    /** @param array<string, mixed> $metadata
     * @return array{status: string, checked_at: ?string, reason: ?string, ad_strength?: string}
     */
    private function googleDelivery(Campaign $campaign, Strategy $strategy, array $metadata, bool $configurationPassed): array
    {
        $unknown = ['status' => 'unknown', 'checked_at' => null, 'reason' => 'Current Google delivery has not been confirmed.'];
        $account = $campaign->customer?->cleanGoogleCustomerId();
        $id = $strategy->google_ads_campaign_id ?: ($strategy->execution_result['platform_ids']['campaign'] ?? $strategy->execution_result['platform_ids']['campaign_id'] ?? $strategy->reusableGoogleCampaignId());
        $resource = is_string($id) && ctype_digit($id) ? "customers/{$account}/campaigns/{$id}" : $id;
        if (! $account || ! is_string($resource) || ! preg_match('#^customers/'.preg_quote($account, '#').'/campaigns/\d+$#D', $resource)) {
            return $unknown;
        }

        $observations = $campaign->placement_statuses;
        $platform = $campaign->platform_status;
        $primary = $campaign->primary_status;
        $reasons = $campaign->primary_status_reasons ?? [];
        $observedAt = $campaign->last_checked_at?->toIso8601String();
        if ($observations !== null) {
            // The aggregate can be ENABLED solely because a sibling is running.
            $observation = $observations['google'][$resource] ?? null;
            $observedAt = $observations['checked_at'] ?? null;
            if (! $observation || ! $this->fresh($observedAt)) {
                return $unknown;
            }
            $platform = $observation['platform_status'] ?? null;
            $primary = $observation['primary_status'] ?? null;
            $reasons = $observation['primary_status_reasons'] ?? [];
        } elseif ($resource !== $campaign->googleAdsResourceName()) {
            return $unknown;
        }

        if ($platform === 'PAUSED') {
            return ['status' => 'paused', 'checked_at' => $observedAt, 'reason' => 'This campaign is paused.'];
        }
        // Policy checks currently verify only the primary Google campaign.
        if (! $configurationPassed || $resource !== $campaign->googleAdsResourceName()) {
            return $unknown;
        }

        $activation = $metadata['search_reach_activation'] ?? [];
        if (isset($activation['campaign_resource']) && $activation['campaign_resource'] !== $resource) {
            return $unknown;
        }
        $today = now($campaign->customer->timezone ?: config('app.timezone'))->toDateString();
        if ($campaign->status !== CampaignStatus::Active || $campaign->spend_safety_hold
            || $campaign->hasPassedEndDate() || $campaign->start_date->toDateString() > $today
            || ! $this->fresh($observedAt)) {
            return $unknown;
        }

        $policy = $campaign->policy_checks['platforms']['google_ads'] ?? [];
        $checkedAt = $policy['checked_at'] ?? null;
        if (($policy['issues'] ?? []) !== []) {
            return ['status' => 'needs_review', 'checked_at' => is_string($checkedAt) ? $checkedAt : null, 'reason' => 'Google policy restrictions need review.'];
        }
        if ($this->fresh($checkedAt) && $platform === 'ENABLED'
            && (($policy['error'] ?? null) === 'Google is reviewing the Performance Max asset groups.'
                || $primary === 'PENDING'
                && (in_array('MOST_ADS_UNDER_REVIEW', $reasons, true)
                    || ($policy['error'] ?? null) === 'The current ads are still awaiting review. Approval has not been confirmed.'))) {
            return ['status' => 'under_review', 'checked_at' => $observedAt, 'reason' => 'Google review is pending.'];
        }
        if (! $this->fresh($checkedAt) || ($policy['status'] ?? null) !== 'clear' || ! empty($policy['error'])) {
            return $unknown;
        }
        // A later goal/configuration check can invalidate an earlier successful
        // verification. Ad-strength quality itself is deliberately independent.
        $goal = $metadata['conversion_goal_readiness'] ?? [];
        if (($goal['ready'] ?? null) === false && $this->date($goal['checked_at'] ?? null)?->greaterThanOrEqualTo($this->date($metadata['configuration_verification']['checked_at'] ?? null))) {
            return ['status' => ($goal['status'] ?? null) === 'unknown' ? 'unknown' : 'needs_review',
                'checked_at' => $goal['checked_at'], 'reason' => 'Current conversion-goal settings need review.'];
        }
        if ($platform === 'ENABLED' && in_array($primary, Campaign::SERVING_PRIMARY_STATUSES, true)) {
            $delivery = ['status' => 'live', 'checked_at' => $observedAt, 'reason' => null];
            if ($strategy->campaign_type !== 'performance_max') {
                return $delivery;
            }

            $group = collect($policy['evidence']['asset_groups'] ?? [])->firstWhere('resource_name', $metadata['google_pmax_staging']['asset_group'] ?? '');
            if (! $group) {
                return $unknown;
            }
            if (is_string($group['ad_strength'] ?? null)) {
                $delivery['ad_strength'] = $group['ad_strength'];
            }
            if ($primary === 'LEARNING') {
                $delivery['status'] = 'learning';
                $delivery['reason'] = 'Google has enabled your campaign and its bidding strategy is learning. Check campaign reporting for impressions.';
            } elseif (! $campaign->googleAdsPerformanceData()
                ->where(function ($query) use ($campaign, $resource) {
                    $query->where('google_campaign_id', basename($resource));
                    if (! $campaign->strategies()->whereNotNull('google_ads_campaign_id')
                        ->where('google_ads_campaign_id', '!=', $resource)->where('google_ads_campaign_id', '!=', basename($resource))->exists()) {
                        $query->orWhereNull('google_campaign_id');
                    }
                })
                ->where('date', '>=', $strategy->deployed_at?->copy()->setTimezone($campaign->customer->timezone ?: config('app.timezone'))->toDateString())
                ->where('impressions', '>', 0)->exists()) {
                $delivery['status'] = 'eligible';
                $delivery['reason'] = 'Google reports that your campaign can serve. Impressions are awaiting confirmation.';
            }

            return $delivery;
        }

        return $unknown;
    }

    private function fresh(mixed $value): bool
    {
        $date = $this->date($value);

        return $date !== null && $date->lessThanOrEqualTo(now())
            && $date->greaterThanOrEqualTo(now()->subHours((int) config('optimization.search_delivery.stale_after_hours', 3)));
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
