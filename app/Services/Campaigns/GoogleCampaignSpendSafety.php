<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignStatus;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\SpectraConversionEvent;
use App\Services\Customers\DeactivateCustomerService;
use App\Services\GoogleAds\ApprovedAiMaxPilotActivation;
use App\Services\GoogleAds\CommonServices\GetCampaignSpendSafety;
use App\Services\GoogleAds\CommonServices\GetCampaignStatus;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use App\Services\GoogleAds\InspectAiMaxPilot;
use App\Services\GoogleAds\Support\SearchBudgetReadback;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V26\Enums\BiddingStrategyTypeEnum\BiddingStrategyType;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus as GoogleStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** A stop is a verified platform pause, never an AI suggestion or a local status alone. */
class GoogleCampaignSpendSafety
{
    public function check(Campaign $campaign): array
    {
        return Cache::lock("campaign-spend-safety:{$campaign->id}", 180)->block(5, function () use ($campaign) {
            $campaign->refresh()->load('customer');
            $customer = $campaign->customer;
            if (! $customer || ! $customer->cleanGoogleCustomerId()) {
                throw new \RuntimeException("Campaign {$campaign->id} has no valid customer account for spend safety.");
            }
            if ($customer->is_sandbox || $customer->google_ads_link_status === 'revoked'
                || ($customer->service_type === 'setup_only' && ! CampaignSpendGuardrails::activeTrial($campaign)
                    && ! CampaignSpendGuardrails::aiMaxPilot($campaign))) {
                return ['action' => 'skipped', 'reason' => 'account is not under automatic management'];
            }

            $accountId = $customer->cleanGoogleCustomerId();
            $resource = $campaign->googleAdsResourceName();
            $shutdown = app(DeactivateCustomerService::class);
            ['targets' => $targets, 'errors' => $errors] = $shutdown->targets($customer, $campaign);
            $hasSiblings = $errors !== [] || array_sum(array_map('count', $targets)) > 1;
            $resources = $targets['google'];
            $trial = CampaignSpendGuardrails::activeTrial($campaign);
            $pilot = CampaignSpendGuardrails::aiMaxPilot($campaign);
            $trialChanged = ($trial && ($hasSiblings || ! $this->matchesTrial($campaign, $resources, $trial)))
                || ($pilot && ($errors !== [] || $resources !== [$resource]));
            $hold = $campaign->spend_safety_hold;
            if (! $resources && ! $trialChanged) {
                throw new \RuntimeException('No Google campaign could be identified for spend safety.');
            }
            // An expanded trial has no valid combined baseline. Stop before
            // requesting metrics, even if the new placement cannot be read.
            if ($trialChanged && (! isset($hold['verified_at']) || $errors || ($hold['verified_targets'] ?? []) != $targets)) {
                $snapshot = ['status' => GoogleStatus::UNKNOWN, 'trial_targets_changed' => true];
            } else {
                $snapshot = $this->combinedSnapshot($campaign, $resources);
            }
            if ($snapshot['status'] === GoogleStatus::REMOVED && ! $hasSiblings && ! $trialChanged) {
                $campaign->applyPlatformStatus('REMOVED');

                return ['action' => 'skipped', 'reason' => 'campaign was removed'];
            }
            $reason = $hold['reason'] ?? ($trialChanged ? 'trial_targets_changed' : $this->stopReason($campaign, $snapshot));
            // Configuration reads may be slow. A newer owner hold always wins,
            // including one placed while validating the activation handshake.
            $campaign->refresh()->load('customer');
            if ($campaign->customer?->cleanGoogleCustomerId() !== $accountId || $campaign->googleAdsResourceName() !== $resource) {
                throw new \RuntimeException('Campaign ownership changed during its spend safety read.');
            }
            $hold = $campaign->spend_safety_hold;
            $reason = $hold['reason'] ?? $reason;
            if ($reason === null) {
                // The monitor reconciles a mixed campaign after reading every platform.
                if ($snapshot['status'] === GoogleStatus::PAUSED && ! $hasSiblings && ! $campaign->hasStagedLaunch()) {
                    $campaign->applyPlatformStatus('PAUSED');
                }
                if (($pilot = CampaignSpendGuardrails::aiMaxPilot($campaign)) !== null) {
                    DB::transaction(function () use ($campaign, $snapshot, $pilot) {
                        $current = Campaign::withoutCustomerScope()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                        $state = $current->search_delivery_state ?? [];
                        $state['ai_max_monitor'] = ['checked_at' => now()->toIso8601String(),
                            'reported_spend_micros' => max(0, $snapshot['cost_micros'] - $pilot['baseline_cost_micros']),
                            'review_spend_micros' => $pilot['review_spend_micros'],
                            'configuration' => $snapshot['ai_max_configuration'] ?? null,
                            'google_status' => $snapshot['status'],
                            'reporting_note' => 'Reported spend can lag; the review threshold is not a hard billing cap.'];
                        $current->update(['search_delivery_state' => $state, 'last_checked_at' => now()]);
                    });
                }

                return ['action' => 'observed', 'cost_micros' => $snapshot['cost_micros']];
            }
            if ($snapshot['status'] === GoogleStatus::PAUSED && isset($hold['verified_at'])
                && (! $hasSiblings || ($campaign->platform_status === 'PAUSED' && $errors === [] && ($hold['verified_targets'] ?? []) == $targets))) {
                if (! $trialChanged) {
                    $this->recordDelayedSpend($campaign, $snapshot);
                }

                return ['action' => 'held', 'reason' => $reason];
            }

            // Save intent first. A rejected pause or failed read-back still
            // blocks automatic enabling and is retried by the next safety run.
            $intent = DB::transaction(function () use ($campaign, $reason, $snapshot, $accountId, $resource): array {
                $locked = Campaign::withoutCustomerScope()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                if (! $locked instanceof Campaign || $locked->customer?->cleanGoogleCustomerId() !== $accountId
                    || $locked->googleAdsResourceName() !== $resource) {
                    throw new \RuntimeException('Campaign ownership changed before its protective pause.');
                }
                $latest = $locked->spend_safety_hold ?? [];
                $intent = [...$latest, 'reason' => $latest['reason'] ?? $reason,
                    'requested_at' => $latest['requested_at'] ?? now()->toIso8601String(), 'snapshot' => $snapshot];
                unset($intent['verified_at']); // The latest Enabled read needs a fresh pause confirmation.
                $locked->update(['spend_safety_hold' => $intent]);

                return $intent;
            });
            $reason = $intent['reason'];
            $campaign->refresh()->load('customer');
            if ($hasSiblings || $trialChanged || ! $campaign->googleAdsResourceName()) {
                $result = $shutdown->pauseCampaign($customer, $campaign);
                if ($result !== true) {
                    throw new \RuntimeException($result ?? 'No placement could be verified as paused.');
                }
            } else {
                if ($snapshot['status'] !== GoogleStatus::PAUSED && ! $this->pause($campaign)) {
                    throw new \RuntimeException("Google rejected the spend safety pause for campaign {$campaign->id}.");
                }
                if (! $this->isPaused($campaign)) {
                    throw new \RuntimeException("Google has not verified the spend safety pause for campaign {$campaign->id}.");
                }
            }

            $trial = $trialChanged ? null : CampaignSpendGuardrails::activeTrial($campaign);
            $pilot = $trialChanged ? null : CampaignSpendGuardrails::aiMaxPilot($campaign);
            $baseline = $trial['baseline_cost_micros'] ?? $pilot['baseline_cost_micros'] ?? null;
            $threshold = $trial['max_spend_micros'] ?? $pilot['review_spend_micros'] ?? null;
            $spend = is_int($baseline) ? max(0, $snapshot['cost_micros'] - $baseline) : null;
            $overshoot = is_int($threshold) ? max(0, $spend - $threshold) : 0;
            $verified = $campaign->spend_safety_hold;
            $verified['verified_at'] = now()->toIso8601String();
            $verified['verified_targets'] = $targets;
            $verified['observed_cap_overshoot_micros'] = $overshoot;
            $verified['last_alerted_overshoot_micros'] = $overshoot;
            DB::transaction(function () use ($campaign, $verified, $reason, $snapshot, $trial, $pilot, $spend, $overshoot) {
                $campaign->applyPlatformStatus('PAUSED');
                $campaign->update(['spend_safety_hold' => $verified, 'primary_status' => 'PAUSED', 'last_checked_at' => now()]);
                AgentActivity::record('spend_safety', 'campaign_spend_safety_paused',
                    'Paused "'.$campaign->name.'" after a spend safety stop: '.str_replace('_', ' ', $reason).'. Google confirmed it is paused.',
                    $campaign->customer_id, $campaign->id, [
                        'reason' => $reason, 'verified_platform_status' => 'PAUSED', 'snapshot' => $snapshot,
                        'trial_spend_micros' => $trial ? $spend : null,
                        'pilot_spend_micros' => $pilot ? $spend : null,
                        'observed_cap_overshoot_micros' => $overshoot,
                        'reporting_note' => 'Google reports spend with a delay. This stop is checked every 15 minutes and is not a hard billing cap.',
                    ]);
            });

            return ['action' => 'paused', 'reason' => $reason, 'overshoot_micros' => $overshoot];
        });
    }

    /** Configure explicitly approved limits against a fresh PAUSED campaign baseline. Does not enable ads. */
    public function configureBoundedTrial(Campaign $campaign, int $maxSpendMicros, int $dailyBudgetMicros, int $cpcBidMicros, int $goalCpaMicros, string $approval): array
    {
        if (min($maxSpendMicros, $dailyBudgetMicros, $cpcBidMicros, $goalCpaMicros) < 1 || trim($approval) === '') {
            throw new \InvalidArgumentException('A bounded trial needs positive integer-micro limits and an approval record.');
        }

        return Cache::lock("campaign-spend-safety:{$campaign->id}", 180)->block(5, function () use ($campaign, $maxSpendMicros, $dailyBudgetMicros, $cpcBidMicros, $goalCpaMicros, $approval) {
            $campaign->refresh()->load('customer');
            if (CampaignSpendGuardrails::hasGoogleTotalBudget($campaign)) {
                throw new \RuntimeException('A daily-budget trial cannot replace the approved Google Search total budget.');
            }
            if (! $campaign->customer || ! $campaign->googleAdsResourceName()) {
                throw new \RuntimeException('A bounded trial requires a valid Google customer and campaign.');
            }
            $resource = $this->singleTrialResource($campaign);
            $snapshot = $this->snapshot($campaign);
            if ($snapshot['status'] !== GoogleStatus::PAUSED) {
                throw new \RuntimeException('Pause the Google campaign before configuring a bounded trial.');
            }
            if ($snapshot['campaign_type'] !== AdvertisingChannelType::SEARCH) {
                throw new \RuntimeException('A CPC-capped bounded trial requires a Google Search campaign.');
            }
            if ($snapshot['amplifying_bid_modifiers'] !== []) {
                throw new \RuntimeException('Remove bid modifiers above 1.0 before configuring the CPC-capped trial.');
            }
            $trial = [
                'enabled' => true, 'started_at' => now()->toIso8601String(),
                'campaign_resource' => $resource,
                'baseline_cost_micros' => $snapshot['cost_micros'],
                'baseline_conversions' => $snapshot['conversions'],
                'max_spend_micros' => $maxSpendMicros,
                'max_daily_budget_micros' => $dailyBudgetMicros,
                'max_cpc_bid_micros' => $cpcBidMicros,
                'goal_cpa_micros' => $goalCpaMicros, 'approval' => $approval,
                'currency_code' => $snapshot['currency_code'],
                'account_timezone' => $snapshot['account_timezone'],
            ];
            DB::transaction(function () use ($campaign, $trial, $approval) {
                $locked = Campaign::withoutCustomerScope()->lockForUpdate()->findOrFail($campaign->id);
                if (! $locked instanceof Campaign) {
                    throw new \RuntimeException('Campaign was unavailable while saving trial limits.');
                }
                if (CampaignSpendGuardrails::hasGoogleTotalBudget($locked)) {
                    throw new \RuntimeException('A daily-budget trial cannot replace the approved Google Search total budget.');
                }
                if ($this->singleTrialResource($locked) !== $trial['campaign_resource']) {
                    throw new \RuntimeException('Google trial target changed during approval.');
                }
                $locked->update(['spend_guardrails' => $trial]);
                AgentActivity::record('spend_safety', 'bounded_trial_configured',
                    'Configured approved test limits for "'.$campaign->name.'"; ads remain paused.',
                    $campaign->customer_id, $campaign->id, $trial + ['approval' => $approval]);
            });
            $campaign->refresh();

            return $trial;
        });
    }

    /** Explicit owner/operator decision, after preparing a fresh baseline and safe live settings. */
    public function releaseForApprovedRestart(Campaign $campaign, string $approval): void
    {
        if (trim($approval) === '') {
            throw new \InvalidArgumentException('Releasing a pause hold requires an approval record.');
        }
        Cache::lock("campaign-spend-safety:{$campaign->id}", 180)->block(5, function () use ($campaign, $approval) {
            $campaign->refresh()->load('customer');
            $resources = GoogleCampaignResources::forCampaign($campaign);
            if ($trial = CampaignSpendGuardrails::activeTrial($campaign)) {
                $this->singleTrialResource($campaign);
                if (! $this->matchesTrial($campaign, $resources, $trial)) {
                    throw new \RuntimeException('The approved trial target changed. Review the trial before restarting.');
                }
            }
            $snapshot = $this->combinedSnapshot($campaign, $resources);
            if (RestartOwnedSignupCampaign::handles($campaign) && in_array(AdvertisingChannelType::PERFORMANCE_MAX, array_column($snapshot['placements'] ?? [$snapshot], 'campaign_type'), true)) {
                throw new \RuntimeException('Restart this held campaign through the reviewed signup repair workflow.');
            }
            if ($snapshot['status'] !== GoogleStatus::PAUSED || $this->stopReason($campaign, $snapshot, false) !== null) {
                throw new \RuntimeException('The campaign still fails its spend limits. Review limits and baseline before restarting.');
            }
            DB::transaction(function () use ($campaign, $approval) {
                $locked = Campaign::withoutCustomerScope()->lockForUpdate()->findOrFail($campaign->id);
                if (! $locked instanceof Campaign) {
                    throw new \RuntimeException('Campaign was unavailable while releasing its pause hold.');
                }
                $previous = $locked->spend_safety_hold;
                $locked->update(['spend_safety_hold' => null]);
                AgentActivity::record('spend_safety', 'campaign_pause_hold_released',
                    'Approved a restart review for "'.$campaign->name.'". This action does not enable ads.',
                    $campaign->customer_id, $campaign->id, ['approval' => $approval, 'previous_hold' => $previous]);
            });
            $campaign->refresh();
        });
    }

    private function singleTrialResource(Campaign $campaign): string
    {
        ['targets' => $targets, 'errors' => $errors] = app(DeactivateCustomerService::class)->targets($campaign->customer, $campaign);
        $resource = $campaign->googleAdsResourceName();
        if (! $resource || $errors || $targets['google'] !== [$resource] || array_sum(array_map('count', $targets)) !== 1) {
            throw new \RuntimeException('A bounded trial requires exactly one unambiguous Google campaign and no other placements.');
        }

        return $resource;
    }

    private function matchesTrial(Campaign $campaign, array $resources, array $trial): bool
    {
        $approved = $trial['campaign_resource'] ?? $campaign->googleAdsResourceName();

        return $approved && $resources === [$approved] && $campaign->googleAdsResourceName() === $approved;
    }

    /** Use a separate model for each read so the stored primary ID never changes. */
    private function combinedSnapshot(Campaign $campaign, array $resources): array
    {
        if (! $resources) {
            throw new \RuntimeException('Spend safety requires a Google campaign.');
        }
        $placements = [];
        foreach ($resources as $resource) {
            $placement = clone $campaign;
            $placement->google_ads_campaign_id = $resource;
            $placements[$resource] = $this->snapshot($placement);
        }
        if (count($placements) === 1) {
            return reset($placements);
        }

        $statuses = array_column($placements, 'status');
        $combined = [
            'placements' => $placements,
            'status' => match (true) {
                in_array(GoogleStatus::ENABLED, $statuses, true) => GoogleStatus::ENABLED,
                (bool) array_diff($statuses, [GoogleStatus::PAUSED, GoogleStatus::REMOVED]) => GoogleStatus::UNKNOWN,
                in_array(GoogleStatus::PAUSED, $statuses, true) => GoogleStatus::PAUSED,
                default => GoogleStatus::REMOVED,
            },
        ];
        foreach (['cost_micros', 'conversions', 'matured_cost_micros', 'window_matured_cost_micros', 'window_conversions'] as $key) {
            $combined[$key] = array_sum(array_column($placements, $key));
        }

        return $combined;
    }

    private function stopReason(Campaign $campaign, array &$snapshot, bool $respectLocalPause = true): ?string
    {
        if ($campaign->hasPassedEndDate()) {
            return 'approved_end_date_passed';
        }
        if (CampaignSpendGuardrails::hasGoogleTotalBudget($campaign) && ! $this->fixedSearchBudgetMatches($campaign, $snapshot)) {
            return 'google_search_total_budget_changed';
        }
        if ($respectLocalPause && $campaign->status === CampaignStatus::Paused && $snapshot['status'] === GoogleStatus::ENABLED) {
            // Google can confirm the authorized enable before local lifecycle readback
            // is committed. This exact, short journalled handshake is not a new
            // manual pause. Every actual hold and every other safety check still wins.
            $activation = $this->approvedAiMaxActivation($campaign);
            if ($activation !== null) {
                return $this->pilotStopReason($campaign, $snapshot, false, $activation);
            }

            return 'manual_pause_drift';
        }
        if (CampaignSpendGuardrails::aiMaxPilot($campaign) !== null) {
            return $this->pilotStopReason($campaign, $snapshot, $respectLocalPause);
        }
        $trial = CampaignSpendGuardrails::activeTrial($campaign);
        if ($trial) {
            if ($snapshot['campaign_type'] !== AdvertisingChannelType::SEARCH) {
                return 'trial_campaign_type_changed';
            }
            if (($snapshot['amplifying_bid_modifiers'] ?? []) !== []) {
                return 'trial_bid_modifier_exceeded';
            }
            if ($snapshot['daily_budget_micros'] > (int) $trial['max_daily_budget_micros']) {
                return 'trial_daily_budget_exceeded';
            }
            if ($snapshot['bidding_strategy'] !== BiddingStrategyType::TARGET_SPEND
                || $snapshot['cpc_bid_ceiling_micros'] <= 0
                || $snapshot['cpc_bid_ceiling_micros'] > (int) $trial['max_cpc_bid_micros']) {
                return 'trial_bidding_limit_missing';
            }
            if (max(0, $snapshot['cost_micros'] - (int) $trial['baseline_cost_micros']) >= (int) $trial['max_spend_micros']) {
                return 'trial_spend_cap_reached';
            }
            if ($snapshot['conversions'] <= ($trial['baseline_conversions'] ?? 0)
                && max(0, $snapshot['matured_cost_micros'] - (int) $trial['baseline_cost_micros']) >= (int) $trial['goal_cpa_micros']) {
                return 'trial_no_conversions_after_goal_spend';
            }

            return null;
        }

        return $snapshot['window_conversions'] <= 0
            && $snapshot['window_matured_cost_micros'] >= (int) config('optimization.campaign_spend_safety.zero_conversion_spend_micros', 50_000_000)
            ? 'no_conversions_after_matured_spend' : null;
    }

    private function fixedSearchBudgetMatches(Campaign $campaign, array $snapshot): bool
    {
        $strategies = $campaign->strategies()->limit(2)->get();
        if ($strategies->count() !== 1 || ($snapshot['campaign_type'] ?? null) !== AdvertisingChannelType::SEARCH) {
            return false;
        }
        $strategy = $strategies->first()->setRelation('campaign', $campaign);
        try {
            $expected = GoogleSearchTotalBudget::forStrategy($strategy);
        } catch (ValidationException) {
            return false;
        }

        return $expected !== null && $strategy->google_ads_campaign_id === ($snapshot['resource'] ?? null)
            && ($snapshot['account_timezone'] ?? null) === ($campaign->customer?->timezone ?: config('app.timezone'))
            && SearchBudgetReadback::matches($expected, $snapshot);
    }

    private function pilotStopReason(Campaign $campaign, array &$snapshot, bool $allowPausedPreparation, ?array $activationReadiness = null): ?string
    {
        $pilot = CampaignSpendGuardrails::aiMaxPilot($campaign);
        if (! $pilot || ! CampaignSpendGuardrails::validAiMaxPilot($campaign)) {
            return 'ai_max_approval_unverified';
        }
        if (CarbonImmutable::parse($pilot['ends_at'])->lte(now())) {
            return 'ai_max_approved_end_reached';
        }
        if (($snapshot['currency_code'] ?? null) !== $pilot['currency_code']
            || ($snapshot['account_timezone'] ?? null) !== $pilot['account_timezone']
            || ! is_int($snapshot['cost_micros'] ?? null) || $snapshot['cost_micros'] < $pilot['baseline_cost_micros']) {
            return 'ai_max_spend_evidence_unverified';
        }
        if ($pilot['review_spend_micros'] <= $snapshot['cost_micros'] - $pilot['baseline_cost_micros']) {
            return 'ai_max_reported_spend_review_reached';
        }
        // Preparation is performed while Google is paused. The owner service
        // validates configuration before activation; this monitor never enables.
        if ($allowPausedPreparation && $snapshot['status'] === GoogleStatus::PAUSED) {
            return null;
        }
        if (CarbonImmutable::parse($pilot['starts_at'])->gt(now())) {
            return 'ai_max_started_before_approved_window';
        }
        if ($snapshot['campaign_type'] !== AdvertisingChannelType::SEARCH
            || $snapshot['daily_budget_micros'] !== $pilot['max_daily_budget_micros']
            || $snapshot['bidding_strategy'] !== BiddingStrategyType::MAXIMIZE_CONVERSIONS) {
            return 'ai_max_serving_limits_changed';
        }
        try {
            $readiness = $activationReadiness ?? $this->pilotReadiness($campaign, $pilot);
            $snapshot['ai_max_configuration'] = array_intersect_key($readiness, array_flip(['ready', 'issues', 'fingerprint', 'checked_at']));
            if (($readiness['ready'] ?? null) !== true) {
                return 'ai_max_configuration_unverified';
            }
        } catch (\Throwable $e) {
            report($e);
            $snapshot['ai_max_configuration'] = ['ready' => false, 'checked_at' => now()->toIso8601String(),
                'issues' => ['Native configuration could not be read; review the failure before restarting.']];

            return 'ai_max_configuration_unverified';
        }

        return $this->pilotTrackingFailure($campaign, $pilot);
    }

    /** A provider readback exception, never permission for an unjournalled or stale enable. */
    private function approvedAiMaxActivation(Campaign $campaign): ?array
    {
        try {
            $fresh = $campaign->fresh(['customer']);
            $pilot = $fresh ? CampaignSpendGuardrails::aiMaxPilot($fresh) : null;
            if (! $fresh || ! $pilot || CampaignSpendGuardrails::aiMaxPilot($campaign) !== $pilot
                || ! $this->activationJournalMatches($fresh, $pilot)) {
                return null;
            }
            $readiness = $this->pilotReadiness($fresh, $pilot);
            if (($readiness['ready'] ?? null) !== true || ($readiness['fingerprint'] ?? null) !== $pilot['settings_fingerprint']) {
                return null;
            }
            // An owner may pause/cancel while native configuration is being read.
            $again = $campaign->fresh(['customer']);
            if (! $again || CampaignSpendGuardrails::aiMaxPilot($again) !== $pilot
                || ! $this->activationJournalMatches($again, $pilot)) {
                return null;
            }

            return $readiness;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function activationJournalMatches(Campaign $campaign, array $pilot): bool
    {
        $journal = $campaign->search_delivery_state['ai_max_setup'] ?? [];
        if ($campaign->status !== CampaignStatus::Paused || $campaign->spend_safety_hold
            || $campaign->customer?->service_type !== 'managed' || $campaign->customer->is_sandbox
            || $campaign->customer->google_ads_link_status === 'revoked'
            || ! CampaignSpendGuardrails::canEnable($campaign, true)
            || ($journal['status'] ?? null) !== 'activation_pending' || ! empty($journal['activated_at'])
            || ($journal['customer_id'] ?? null) !== $campaign->customer->cleanGoogleCustomerId()
            || ($journal['campaign_resource'] ?? null) !== $campaign->googleAdsResourceName()
            || ! is_string($pilot['settings_fingerprint'] ?? null) || $pilot['settings_fingerprint'] === ''
            || ($journal['settings_fingerprint'] ?? null) !== $pilot['settings_fingerprint']
            || ! is_string($journal['activation_started_at'] ?? null) || ! is_string($journal['prepared_at'] ?? null)) {
            return false;
        }
        $activation = CarbonImmutable::parse($journal['activation_started_at']);
        if ($activation->lt(now()->subMinutes(10)) || $activation->gt(now())
            || CarbonImmutable::parse($journal['prepared_at'])->gt($activation)) {
            return false;
        }
        $approval = $pilot;
        unset($approval['settings_fingerprint']);
        ksort($approval);

        return ($journal['pilot_hash'] ?? null) === hash('sha256', json_encode($approval, JSON_THROW_ON_ERROR))
            && app(ApprovedAiMaxPilotActivation::class)->ownerRequestAllowsActivation($campaign, $pilot);
    }

    protected function pilotReadiness(Campaign $campaign, array $pilot): array
    {
        return (new InspectAiMaxPilot($campaign->customer))->inspect($campaign, $pilot);
    }

    private function pilotTrackingFailure(Campaign $campaign, array $pilot): ?string
    {
        if ($campaign->customer?->cleanGoogleCustomerId() !== (string) config('conversions.google_ads_customer_id')) {
            return null;
        }
        $events = SpectraConversionEvent::where('event', 'paid_setup')->where('mode', 'server_google')
            ->where('google_conversion_resource', $pilot['selected_conversion_action'])
            ->where('created_at', '>=', CarbonImmutable::parse($pilot['starts_at']))->lazyById(200);
        foreach ($events as $event) {
            if (in_array($event->googleDeliveryStatus(), ['upload_failed', 'processing_failed', 'processing_unknown', 'legacy_unverified'], true)) {
                return 'ai_max_purchase_delivery_failed';
            }
        }

        return null;
    }

    protected function snapshot(Campaign $campaign): array
    {
        return app()->makeWith(GetCampaignSpendSafety::class, ['customer' => $campaign->customer])->forCampaign($campaign);
    }

    private function recordDelayedSpend(Campaign $campaign, array $snapshot): void
    {
        $trial = CampaignSpendGuardrails::activeTrial($campaign);
        $pilot = CampaignSpendGuardrails::aiMaxPilot($campaign);
        $baseline = $trial['baseline_cost_micros'] ?? $pilot['baseline_cost_micros'] ?? null;
        $threshold = $trial['max_spend_micros'] ?? $pilot['review_spend_micros'] ?? null;
        if (! is_int($baseline) || ! is_int($threshold)) {
            return;
        }
        $hold = $campaign->spend_safety_hold;
        $spend = max(0, $snapshot['cost_micros'] - $baseline);
        $overshoot = max(0, $spend - $threshold);
        $alert = $overshoot - (int) ($hold['last_alerted_overshoot_micros'] ?? 0)
            >= (int) config('optimization.campaign_spend_safety.overshoot_alert_micros', 1_000_000);
        $hold['latest_snapshot'] = $snapshot;
        $hold['observed_trial_spend_micros'] = $spend;
        $hold['observed_cap_overshoot_micros'] = $overshoot;
        if ($alert) {
            $hold['last_alerted_overshoot_micros'] = $overshoot;
        }
        DB::transaction(function () use ($campaign, $hold, $alert, $spend, $overshoot) {
            $campaign->update(['spend_safety_hold' => $hold, 'last_checked_at' => now()]);
            if ($alert) {
                AgentActivity::record('spend_safety', 'trial_spend_overshoot_reported',
                    'Google reported additional spend above the test stop threshold for "'.$campaign->name.'" after it was paused.',
                    $campaign->customer_id, $campaign->id,
                    ['trial_spend_micros' => $spend, 'observed_cap_overshoot_micros' => $overshoot, 'verified_platform_status' => 'PAUSED'], 'needs_review');
            }
        });
    }

    protected function pause(Campaign $campaign): bool
    {
        return app()->makeWith(UpdateCampaignStatus::class, ['customer' => $campaign->customer])
            ->pause($campaign->customer->cleanGoogleCustomerId(), $campaign->googleAdsResourceName())['success'];
    }

    protected function isPaused(Campaign $campaign): bool
    {
        $reader = app()->makeWith(GetCampaignStatus::class, ['customer' => $campaign->customer]);
        $status = $reader($campaign->customer->cleanGoogleCustomerId(), $campaign->googleAdsResourceName());

        return ($status['status'] ?? null) === GoogleStatus::PAUSED;
    }
}
