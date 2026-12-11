<?php

namespace App\Services\Onboarding;

use App\Jobs\GenerateFirstCampaign;
use App\Models\AgentActivity;
use App\Models\Customer;
use App\Models\KnowledgeBase;
use App\Models\Strategy;
use App\Services\Customers\SetupGoogleAdsAccess;
use App\Services\GTM\CustomerTrackingOwnership;

/** A read-only description of the purchased setup, shared by every setup screen. */
class SetupJourney
{
    public function checkoutReady(Customer $customer): bool
    {
        return filled($customer->website) && $customer->brandGuideline?->user_verified === true && $this->hasSource($customer);
    }

    public function hasSource(Customer $customer): bool
    {
        return KnowledgeBase::where('customer_id', $customer->id)
            ->whereRaw('length(content) >= ?', [GenerateFirstCampaign::MIN_CONTENT_CHARS])->exists();
    }

    public function forCustomer(Customer $customer): array
    {
        $campaign = $customer->campaigns()->with('strategies')->oldest('id')->first();
        $strategies = $campaign->strategies ?? collect();
        $strategy = $strategies->first();
        $paid = $customer->setup_fee_paid_at !== null;
        $accessActivity = $paid && $customer->google_ads_customer_id ? AgentActivity::where('customer_id', $customer->id)
            ->whereIn('action', ['google_ads_admin_invitation_sent', 'google_ads_admin_approval_pending'])
            ->where('details->google_ads_customer_id', $customer->cleanGoogleCustomerId())
            ->latest('id')->first() : null;
        $invitationSent = $accessActivity?->action === 'google_ads_admin_invitation_sent';
        $identity = SetupGoogleAdsAccess::identity($customer);
        $access = SetupGoogleAdsAccess::status($customer);
        $accessAccepted = ($access['status'] ?? null) === 'accepted';
        $invitationSent = ($access['status'] ?? null) === 'invitation_pending' || ($invitationSent && ! $identity);
        $approvalPending = ($access['status'] ?? null) === 'approval_pending';
        $ownership = app(CustomerTrackingOwnership::class)->status($customer);
        $trackingOwned = (bool) ($ownership['connected'] ?? false);
        $accessUrl = route('customers.gtm.setup', $customer);
        $ready = $this->checkoutReady($customer);
        $signed = $strategies->isNotEmpty() && $strategies->every(fn (Strategy $s) => $s->signed_off_at !== null);
        $verified = $strategies->isNotEmpty() && $strategies->every(fn (Strategy $s) => $s->deployment_status === 'verified');
        $created = $strategies->isNotEmpty() && $strategies->every(fn (Strategy $s) => $s->isDeployed());
        $pauseUnconfirmed = ($campaign?->spend_safety_hold['reason'] ?? null) === 'setup_only_pause_unverified';
        $handedOver = ! $pauseUnconfirmed && $verified && $customer->handover_at !== null && $accessAccepted && $trackingOwned;
        $error = (bool) $campaign?->strategy_generation_error;
        $deploymentProblem = $strategies->contains(fn (Strategy $s) => in_array($s->deployment_status, ['failed', 'deploy_unverified'], true));
        $buildStarted = $campaign->strategy_generation_started_at ?? $customer->setup_fee_paid_at;
        $building = $paid && ! $signed && ! $error && $strategies->isEmpty()
            && $buildStarted?->gt(now()->subMinutes(30));
        $stalled = $paid && $strategies->isEmpty() && ! $building;
        $awaitingCreation = $strategies->contains(fn (Strategy $s) => in_array($s->deployment_status, ['deploying', 'deployed'], true));
        $recentActivity = $strategies->contains(fn (Strategy $s) => $s->updated_at->gt(now()->subMinutes(30)));
        $creating = $awaitingCreation && $recentActivity;
        $deploymentProblem = $deploymentProblem || ($awaitingCreation && ! $recentActivity);
        $awaitingInvitation = false; // Acceptance and ownership require customer action, not an endless spinner.
        $campaignUrl = $campaign ? route('campaigns.show', $campaign) : null;
        $reviewUrl = $campaign && $strategy?->signed_off_at
            ? route('campaigns.collateral.show', [$campaign, $strategy]) : $campaignUrl;
        $googleStrategies = $strategies->filter(fn (Strategy $s) => str_contains(strtolower($s->platform ?? ''), 'google') && $s->campaign_type === 'search')->sortBy('id')->values();
        $goalSetups = $googleStrategies->map(fn (Strategy $s) => SetupConversionGoal::configurationFor($s));
        $goalConfigured = $goalSetups->isNotEmpty() && $goalSetups->every(fn (array $setup) => ($setup['status'] ?? null) === 'configured');
        $goalConfiguring = $goalSetups->contains(fn (array $setup) => ($setup['status'] ?? null) === 'configuring');
        $goalWaitingForCampaign = $goalSetups->contains(fn (array $setup) => ($setup['status'] ?? null) === 'waiting_for_campaign');
        $goalNeedsAttention = $goalSetups->contains(fn (array $setup) => in_array($setup['status'] ?? null, ['needs_review', 'unknown'], true));
        $goalSaved = $goalSetups->contains(fn (array $setup) => ! empty($setup['request_id']));
        $goalTarget = $googleStrategies->first(fn (Strategy $s, int $key) => ($goalSetups->get($key)['status'] ?? null) !== 'configured') ?? $googleStrategies->first();
        $goalSetupUrl = $campaign && $goalTarget ? route('campaigns.conversion-goal.edit', ['campaign' => $campaign, 'strategy' => $goalTarget->uuid]) : null;
        $trackingTarget = $googleStrategies->first(fn (Strategy $s, int $key) => ($goalSetups->get($key)['goal']['trigger'] ?? null) === 'prepare_only');
        $trackingGoal = $trackingTarget?->execution_result['metadata']['setup_conversion_goal']['goal'] ?? [];
        $purchaseTracking = ($trackingGoal['objective'] ?? null) === 'purchase';
        $nativeTracking = $trackingTarget ? app(\App\Services\OwnSitePurchaseTracking::class)->statusForStrategy($trackingTarget) : ['connected' => false];
        $trackingVerified = $googleStrategies->isNotEmpty() && $googleStrategies->every(fn (Strategy $s) => SetupConversionGoal::conversionVerificationFor($s)['verified']);
        $trackingSetupUrl = $campaign && $trackingTarget
            ? route('campaigns.conversion-goal.edit', ['campaign' => $campaign, 'strategy' => $trackingTarget->uuid])
            : $accessUrl;
        $goalDetail = match (true) {
            $goalConfigured => 'Your selected goal is configured in Google Ads. Website installation and a real conversion still need their own checks.',
            $goalConfiguring => 'We are configuring your selected goal. You can check progress here.',
            $goalWaitingForCampaign => 'Your goal is saved. Configuration will finish after your paused campaign is created.',
            $goalNeedsAttention => 'Goal setup needs attention. Review your choices and try again.',
            default => 'Choose what counts as a successful enquiry, signup or purchase. We will configure the matching Google Ads goal and tracking trigger.',
        };
        if ($googleStrategies->count() > 1 && ! $goalConfigured) {
            $goalDetail = $goalSetups->where('status', 'configured')->count().' of '.$googleStrategies->count()
                .' Search campaign goals configured. Set up the remaining goals before switching on ads.';
        }

        $steps = [
            ['key' => 'business', 'title' => 'Your business', 'completed' => $ready,
                'description' => $ready ? 'Business details checked and ready to use.' : 'Check what you sell, who buys it and where you operate.',
                'status' => $ready ? 'completed' : 'pending',
                'action_url' => $customer->brandGuideline && $this->hasSource($customer) ? route('brand-guidelines.index') : route('quick-start.scanning', ['manual' => 1]), 'action_text' => 'Review business'],
            ['key' => 'campaign', 'title' => 'Your campaign', 'completed' => $signed,
                'description' => match (true) {
                    ! $paid => 'Review the one-time fee before we build your Google Ads account.',
                    (bool) $error, $stalled => 'The build needs attention. Your payment is recorded; do not pay again.',
                    $building => 'Payment received. We are preparing your account and campaign.',
                    default => 'Check the audience, destination and daily budget before preparing your ads.',
                },
                'status' => $signed ? 'completed' : ($error || $stalled ? 'failed' : ($building ? 'in_progress' : 'pending')),
                'action_url' => $paid ? $campaignUrl : ($ready ? route('subscription.pricing') : null),
                'action_text' => $paid ? ($campaignUrl ? 'Review campaign' : null) : 'Review setup fee'],
            ['key' => 'review_ads', 'title' => 'Review your ads', 'completed' => $verified,
                'description' => $verified ? 'Campaign creation verified in Google Ads.' : ($deploymentProblem ? 'Campaign creation needs attention. Your approved ads and budget are saved.' : ($creating ? 'Creating and verifying the approved campaign in Google Ads.' : 'Preview the ads, then create the campaign paused.')),
                'status' => $verified ? 'completed' : ($deploymentProblem ? 'failed' : ($creating ? 'in_progress' : 'pending')),
                'action_url' => $campaign && ($creating || $deploymentProblem) ? route('campaigns.deployment-status', $campaign) : ($signed ? $reviewUrl : null),
                'action_text' => $creating || $deploymentProblem ? 'View creation status' : ($signed ? 'Review ads' : null)],
            ['key' => 'handover', 'title' => 'Take control of your account', 'completed' => $handedOver,
                'description' => match (true) {
                    ! $identity => 'Confirm the Google login you will use to manage your account.',
                    $approvalPending => 'A second Google Ads administrator must approve access before your invitation is sent.',
                    $invitationSent => 'Your administrator invitation has been sent. Accept it, then check access.',
                    ! $accessAccepted => 'Confirm your administrator access to the Google Ads account.',
                    ! $trackingOwned => 'Choose a Tag Manager account you control so tracking stays with you.',
                    $handedOver => 'Your Ads access and tracking ownership are confirmed. Complete the launch checks below before advertising.',
                    default => 'Account access is confirmed. Campaign verification is still pending.',
                },
                'status' => $handedOver ? 'completed' : 'pending',
                'action_url' => $paid ? $accessUrl : null, 'action_text' => $paid ? 'Review account access and tracking' : null],
        ];
        if ($pauseUnconfirmed) {
            $steps[2] = [
                'key' => 'review_ads', 'title' => 'Pause not confirmed', 'completed' => false,
                'status' => 'failed', 'description' => 'Some ads may still be spending. Check Google Ads now and contact support before continuing with handover.',
                'action_url' => route('campaigns.deployment-status', $campaign), 'action_text' => 'Check deployment status',
            ];
        }
        $current = $pauseUnconfirmed ? $steps[2] : (collect($steps)->firstWhere('completed', false) ?? $steps[3]);
        $completed = collect($steps)->where('completed', true)->count();

        return [
            'steps' => $steps, 'current_step' => $current, 'completed_steps' => $completed,
            'total_steps' => 4, 'progress' => $completed * 25, 'is_new_user' => ! $handedOver,
            'is_working' => $building || $creating, 'setup_only' => true,
            'checkout_ready' => $ready, 'paid' => $paid,
            'business' => $customer->only(['name', 'website', 'country', 'currency_code']),
            'campaign' => $campaign ? [
                'name' => $campaign->name, 'url' => $campaignUrl, 'review_url' => $reviewUrl,
                'budget' => ($campaign->approved_daily_budget ?? $campaign->daily_budget), 'budget_confirmed' => $campaign->budget_confirmed_at !== null,
                'status' => $campaign->status->value,
                'goal_setup_url' => $goalSetupUrl,
            ] : null,
            'checklist' => [
                ['title' => 'Google Ads account', 'done' => (bool) $customer->google_ads_customer_id,
                    'detail' => $customer->google_ads_customer_id ? 'Account '.$customer->google_ads_customer_id.' created.' : 'Created after payment.'],
                ['title' => 'Campaign', 'done' => $verified && ! $pauseUnconfirmed,
                    'detail' => match (true) {
                        $pauseUnconfirmed => 'Google Ads has not confirmed that every placement is paused.',
                        $verified => 'Creation verified. Current status: '.$campaign->status->value.'.',
                        $created => 'Created. Verification is still pending.',
                        default => 'Awaiting creation and verification.',
                    }],
                ['title' => 'Daily budget', 'done' => $campaign?->budget_confirmed_at !== null,
                    'detail' => $campaign?->budget_confirmed_at ? $customer->currency_code.' '.number_format((float) ($campaign->approved_daily_budget ?? $campaign->daily_budget), 2).' per day approved. Ad spend is paid separately to Google.' : 'Choose and approve this when reviewing your campaign.'],
                ['title' => 'Your Google login', 'done' => $identity !== null,
                    'detail' => $identity ? 'Confirmed Google login: '.$identity['email'].'.' : 'Choose the Google login you will use for your Ads and Tag Manager accounts.',
                    'url' => $accessUrl, 'action_text' => 'Confirm Google login'],
                ['title' => 'Google Ads administrator access', 'done' => $accessAccepted,
                    'detail' => match (true) {
                        $accessAccepted => 'Google confirmed administrator access for '.$identity['email'].'.',
                        ! $identity => 'Confirm your Google login before we send the account invitation.',
                        $approvalPending => 'Awaiting approval from a second Google Ads administrator. No invitation email has been sent yet.',
                        $invitationSent => 'Invitation sent. Accept it in Google Ads, then check access; acceptance has not been confirmed.',
                        default => 'Administrator access is not confirmed. Check access after accepting your invitation.',
                    }, 'url' => $accessUrl, 'action_text' => 'Check account access'],
                ['title' => 'You control your tracking', 'done' => $trackingOwned,
                    'detail' => $trackingOwned ? 'Your Google login controls the selected Tag Manager account. Published tags stay in that account if you remove our access.' : 'Choose your own Tag Manager account. An installed tag or a container in our shared account does not confirm that you control tracking.',
                    'url' => $accessUrl, 'action_text' => 'Review tracking ownership'],
                ['title' => 'Website tag installed', 'done' => $trackingOwned && (bool) $customer->gtm_installed,
                    'detail' => $customer->gtm_installed ? 'The selected website tag was detected. This does not confirm that a conversion event fires.' : 'Check whether the selected container is already installed. A new campaign does not require reinstalling the same container.',
                    'url' => $accessUrl, 'action_text' => 'Check website tag'],
                ['title' => 'Google billing', 'done' => false,
                    'detail' => 'Add or confirm your payment method in Google Ads. Billing readiness is not verified here.'],
                // conversion_tracking_verified_at is also set when configuration is merely published.
                // It cannot prove that a website tag is installed or that a test conversion fired.
                ['title' => 'Conversion tracking', 'done' => $trackingVerified,
                    'detail' => $trackingVerified ? 'Google reports attributed conversions for the current campaign and its selected goal. This reporting is checked separately from website installation.' : (($nativeTracking['connected'] ?? false)
                        ? 'Paid checkout tracking is connected to this Purchase goal with actual amounts and unique transaction IDs. Google delivery and attribution are not yet verified; no additional payment is needed to check the connection.'
                        : ($trackingTarget
                        ? ($purchaseTracking ? 'Connect a completed purchase on your website to this goal using a confirmation page, success event or existing action. Then install or update the website tag and test a real purchase before switching on ads.'
                            : 'Connect the chosen customer action to this goal using a confirmation page, success event or existing action. Then install or update the website tag and test a real conversion before switching on ads.')
                        : ($customer->gtm_installed ? 'Website tag detected. Confirm a successful test conversion in Google Ads before launching.' : 'Install your website tag, then test a conversion before launching.'))),
                    'url' => $trackingSetupUrl, 'action_text' => ($nativeTracking['connected'] ?? false) ? 'Review purchase tracking' : ($trackingTarget ? ($purchaseTracking ? 'Connect purchase tracking' : 'Connect tracking') : 'Set up tracking')],
                ...($goalSetupUrl ? [['title' => 'Campaign conversion goal', 'done' => $goalConfigured,
                    'detail' => $goalDetail, 'url' => $goalSetupUrl,
                    'action_text' => $goalConfiguring ? 'View goal setup' : ($goalSaved || $goalConfigured ? 'Edit goal' : 'Set up goal')]] : []),
            ],
        ];
    }
}
