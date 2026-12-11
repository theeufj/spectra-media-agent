<?php

namespace App\Services\Billing;

use App\Enums\CampaignStatus;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Customer;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\Customers\DeactivateCustomerService;
use App\Services\FacebookAds\CampaignService as FacebookCampaign;
use App\Services\GoogleAds\CommonServices\GetCampaignStatus;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use App\Services\LinkedInAds\CampaignService as LinkedInCampaign;
use App\Services\MicrosoftAds\CampaignService as MicrosoftCampaign;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus as GoogleStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** A payment can only undo stops that billing made and verified itself. */
class BillingCampaignRecovery
{
    public function __construct(private readonly DeactivateCustomerService $deactivator) {}

    /** @return array{paused: int, failed: int} */
    public function pauseAll(Customer $customer): array
    {
        $summary = ['paused' => 0, 'failed' => 0];
        $campaigns = $customer->campaigns()
            ->where(fn ($q) => $q->where('status', 'active')
                ->orWhere('platform_status', 'ENABLED')
                ->orWhere('billing_pause_receipt->state', 'pending'))
            ->get();

        foreach ($campaigns as $campaign) {
            try {
                if ($this->pause($customer, $campaign)) {
                    $summary['paused']++;
                }
            } catch (\Throwable $e) {
                report($e);
                $summary['failed']++;
                Log::error('AdSpendBilling: Could not verify campaign pause', [
                    'campaign_id' => $campaign->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    private function needsChannelControl(Customer $customer, Campaign $campaign): bool
    {
        return $customer->isSelfFundedAds()
            || ! empty($campaign->search_delivery_state['billing_resource_pauses'])
            || $campaign->strategies->contains(fn ($strategy) => ($strategy->launch_intent['version'] ?? 1) === 2);
    }

    public function pause(Customer $customer, Campaign $campaign): bool
    {
        // A shared campaign may combine directly paid and agency-funded
        // placements. Only their individual, payer-bound holds can restart them.
        if ($this->needsChannelControl($customer, $campaign)) {
            $result = app(ChannelSpendControl::class)->apply($campaign, resume: false);
            if ($result['failed'] > 0) {
                throw new \RuntimeException("One or more funded resources could not be paused for campaign {$campaign->id}.");
            }

            return ! empty($campaign->fresh()->search_delivery_state['billing_resource_pauses']);
        }

        $receipt = $campaign->billing_pause_receipt;
        if (($receipt['state'] ?? null) !== 'pending') {
            // Preserve the original evidence across retries of a partial pause.
            // A failed read must never prevent the actual stop attempt.
            $targets = [];
            try {
                if ($campaign->status === CampaignStatus::Active
                    && $campaign->platform_status !== 'PAUSED'
                    && ! CampaignSpendGuardrails::automaticChangesSuspended($campaign)) {
                    $snapshot = $this->targets($customer, $campaign);
                    if ($this->allEnabled($customer, $snapshot)) {
                        $targets = $snapshot;
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
            $receipt = ['state' => 'pending', 'targets' => $targets, 'requested_at' => now()->toIso8601String()];
            $campaign->forceFill(['billing_pause_receipt' => $receipt])->saveOrFail();
        }

        $result = $this->deactivator->pauseCampaign($customer, $campaign);
        if ($result !== true) {
            throw new \RuntimeException("Ad spend pause unverified for campaign {$campaign->id}: ".($result ?? 'No deployed campaign found.'));
        }

        $receipt['state'] = empty($receipt['targets']) ? 'review' : 'verified';
        $receipt['verified_at'] = now()->toIso8601String();
        $campaign->forceFill(['billing_pause_receipt' => $receipt])->saveOrFail();

        return true;
    }

    /** @return array{resumed: int, failed: int, skipped: int} */
    public function resumeAll(Customer $customer): array
    {
        $summary = ['resumed' => 0, 'failed' => 0, 'skipped' => 0];
        $campaigns = $customer->campaigns()->whereNotNull('billing_pause_receipt')->orderBy('id')->get();
        foreach ($campaigns as $campaign) {
            $attempted = [];
            $accepted = [];
            try {
                $targets = $this->claimRestart($customer, $campaign);
                if ($targets === []) {
                    $summary['skipped']++;

                    continue;
                }

                foreach ($targets as [$platform, $account, $id]) {
                    $attempted[] = $platform;
                    $this->enable($customer, $platform, $account, $id);
                    $accepted[] = $platform;
                }

                if (! $this->allEnabled($customer, $targets)) {
                    throw new \RuntimeException('The advertising platforms did not confirm every restart.');
                }
                $campaign->forceFill(['billing_pause_receipt' => null]);
                $campaign->applyPlatformStatus('ENABLED');
                $summary['resumed']++;
            } catch (\Throwable $e) {
                report($e);
                $summary['failed']++;
                try {
                    $campaign->forceFill(['billing_pause_receipt' => ['state' => 'review']]);
                    if ($attempted !== []) {
                        // A timeout or partial write can leave some ads enabled.
                        $campaign->applyPlatformStatus('UNKNOWN');
                    } else {
                        $campaign->saveOrFail();
                    }
                    AgentActivity::record(
                        'billing', 'campaign_resume_failed',
                        'Payment recovery could not confirm every campaign restart. Review the campaign before restarting it.',
                        $customer->id, $campaign->id,
                        ['attempted_platforms' => $attempted, 'accepted_platforms' => $accepted, 'error' => $e->getMessage()],
                        'failed',
                    );
                } catch (\Throwable $recordError) {
                    report($recordError);
                }
                Log::error('AdSpendBilling: Failed to resume campaign', [
                    'campaign_id' => $campaign->id, 'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    /** Claim once under lock, then release the lock before any platform call.
     *
     * @return list<array{string, string, string}>
     */
    private function claimRestart(Customer $customer, Campaign $campaign): array
    {
        return DB::transaction(function () use ($customer, $campaign) {
            $current = $customer->campaigns()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            $receipt = $current->billing_pause_receipt;
            if (($receipt['state'] ?? null) !== 'verified') {
                return [];
            }

            if ($this->needsChannelControl($customer, $current) || $current->status !== CampaignStatus::Paused
                || $current->platform_status !== 'PAUSED' || $current->hasPassedEndDate()
                || CampaignSpendGuardrails::automaticChangesSuspended($current)) {
                $current->forceFill(['billing_pause_receipt' => ['state' => 'review']])->saveOrFail();

                return [];
            }
            $targets = $this->targets($customer, $current);
            if ($targets === [] || $targets !== ($receipt['targets'] ?? null)) {
                throw new \RuntimeException('The paused campaign or its advertising account changed. Review it before restarting.');
            }
            $receipt['state'] = 'restarting';
            $current->forceFill(['billing_pause_receipt' => $receipt])->saveOrFail();

            return $targets;
        });
    }

    /** Stable account and campaign identities for every deployed strategy.
     *
     * @return list<array{string, string, string}>
     */
    private function targets(Customer $customer, Campaign $campaign): array
    {
        ['targets' => $byPlatform, 'errors' => $errors] = $this->deactivator->targets($customer, $campaign);
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }
        $targets = [];
        foreach ($byPlatform as $platform => $ids) {
            if ($ids === []) {
                continue;
            }
            $account = match ($platform) {
                'google' => $customer->cleanGoogleCustomerId(),
                'facebook' => preg_replace('/^act_/', '', (string) $customer->facebook_ads_account_id),
                'microsoft' => $customer->microsoft_ads_account_id,
                'linkedin' => $customer->linkedin_ads_account_id,
                default => throw new \RuntimeException("Unsupported campaign platform {$platform}."),
            };
            if (empty($account)) {
                throw new \RuntimeException($this->label($platform).' ad account is missing.');
            }
            sort($ids, SORT_STRING);
            foreach ($ids as $id) {
                $targets[] = [$platform, (string) $account, (string) $id];
            }
        }

        return $targets;
    }

    /** @param list<array{string, string, string}> $targets */
    private function allEnabled(Customer $customer, array $targets): bool
    {
        $params = ['customer' => $customer];
        foreach ($targets as [$platform, $account, $id]) {
            if ($platform === 'facebook') {
                $read = app(FacebookCampaign::class, $params)->getCampaign($id);
                if (($read['id'] ?? null) !== $id || (string) ($read['account_id'] ?? '') !== $account
                    || ($read['status'] ?? null) !== 'ACTIVE') {
                    return false;
                }

                continue;
            }
            $enabled = match ($platform) {
                'google' => (app(GetCampaignStatus::class, $params)($account, $id)['status'] ?? null) === GoogleStatus::ENABLED,
                'microsoft' => app(MicrosoftCampaign::class, $params)->getCampaignStatus($id) === 'Active',
                'linkedin' => (app(LinkedInCampaign::class, $params)->getCampaign($id)['status'] ?? null) === 'ACTIVE',
                default => false,
            };
            if (! $enabled) {
                return false;
            }
        }

        return $targets !== [];
    }

    private function enable(Customer $customer, string $platform, string $account, string $id): void
    {
        $params = ['customer' => $customer];
        $accepted = match ($platform) {
            'google' => (app(UpdateCampaignStatus::class, $params)->enable($account, $id, ownerApprovedRestart: true)['success'] ?? false) === true,
            'facebook' => app(FacebookCampaign::class, $params)->updateCampaign($id, ['status' => 'ACTIVE']),
            'microsoft' => app(MicrosoftCampaign::class, $params)->updateStatus($id, 'Active'),
            'linkedin' => app(LinkedInCampaign::class, $params)->updateStatus($id, 'ACTIVE') !== null,
            default => false,
        };
        if (! $accepted) {
            throw new \RuntimeException($this->label($platform).' refused to resume the campaign.');
        }
    }

    private function label(string $platform): string
    {
        return $platform === 'linkedin' ? 'LinkedIn' : ucfirst($platform);
    }
}
