<?php

namespace App\Services\Customers;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\DeploymentService;
use App\Services\FacebookAds\CampaignService as FacebookCampaign;
use App\Services\GoogleAds\CommonServices\GetCampaignStatus;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use App\Services\LinkedInAds\CampaignService as LinkedInCampaign;
use App\Services\MicrosoftAds\CampaignService as MicrosoftCampaign;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus as GoogleStatus;
use Illuminate\Support\Facades\Log;

/**
 * Stop everything a customer is spending before their record goes away.
 *
 * Deleting a customer used to be one line — `$customer->delete()` — with an
 * empty deleted() observer behind it. The campaigns on Google, Facebook,
 * Microsoft and LinkedIn kept running and kept charging the customer's card,
 * while the rows recording which campaigns those were had just been destroyed.
 * The single action most likely to be taken *because* someone wanted the
 * spending to stop was the one that removed the means to stop it.
 *
 * So pausing comes first, and it reports honestly: a customer whose campaigns
 * could not be paused must not be quietly deleted anyway.
 */
class DeactivateCustomerService
{
    /**
     * Pause every live campaign this customer has on every platform.
     *
     * @return array{paused: int, failed: int, errors: list<string>}
     */
    public function pauseAllCampaigns(Customer $customer): array
    {
        $paused = 0;
        $failed = 0;
        $errors = [];

        $campaigns = Campaign::where('customer_id', $customer->id)
            ->where(fn ($query) => $query->withDeployedPlatforms()
                ->orWhereHas('strategies', fn ($strategies) => $strategies->whereIn('deployment_status', ['deploying', 'deploy_unverified'])))
            ->get();

        foreach ($campaigns as $campaign) {
            // Per campaign, so one platform refusing does not leave the rest
            // running. This loop is the whole point of the service.
            try {
                $result = $this->pauseCampaign($customer, $campaign);

                if ($result === true) {
                    $paused++;
                } else {
                    $failed++;
                    $errors[] = "Campaign {$campaign->id}: ".($result ?? 'No deployed campaign identifier could be verified.');
                }
            } catch (\Throwable $e) {
                report($e);
                $failed++;
                $errors[] = "Campaign {$campaign->id}: ".$e->getMessage();
                Log::error('DeactivateCustomer: failed to pause campaign', [
                    'customer_id' => $customer->id,
                    'campaign_id' => $campaign->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('DeactivateCustomer: pause sweep complete', [
            'customer_id' => $customer->id,
            'paused' => $paused,
            'failed' => $failed,
        ]);

        return ['paused' => $paused, 'failed' => $failed, 'errors' => $errors];
    }

    /**
     * Pause one campaign wherever it is deployed.
     *
     * Returns true when something was paused, null when the campaign was not
     * live anywhere, and an error string when a platform refused.
     *
     * Public because this is now the only implementation: ad spend billing
     * pauses on the third consecutive failed charge and kept its own copy,
     * which called Google's UpdateCampaignStatus::pause() with one of its two
     * required arguments and so pauses nothing.
     */
    public function pauseCampaign(Customer $customer, Campaign $campaign): true|string|null
    {
        return $this->pauseTargets($customer, $campaign);
    }

    /** @return array{targets: array<string, list<string>>, errors: list<string>} */
    public function targets(Customer $customer, Campaign $campaign): array
    {
        if ($campaign->customer_id !== $customer->id) {
            return ['targets' => [], 'errors' => ['Campaign does not belong to this advertising account.']];
        }
        $campaign->setRelation('customer', $customer);
        ['resources' => $google, 'errors' => $problems] = GoogleCampaignResources::inspect($campaign);
        $targets = [
            'google' => $google,
            'facebook' => array_filter([$campaign->facebook_ads_campaign_id]),
            'microsoft' => array_filter([$campaign->microsoft_ads_campaign_id]),
            'linkedin' => array_filter([$campaign->linkedin_campaign_id]),
        ];
        $blocked = [];
        foreach ($campaign->strategies()->get() as $strategy) {
            if ($strategy->deployment_status === 'deploying') {
                $problems[] = "Strategy {$strategy->id} is still deploying. Verify the platform after deployment finishes.";
            }
            $platform = DeploymentService::normalizePlatform((string) $strategy->platform);
            if ($platform === 'google') {
                continue;
            }
            $ids = $strategy->execution_result['platform_ids'] ?? [];
            $facebookId = $platform === 'facebook' ? $strategy->facebook_campaign_id : null;
            $id = $facebookId ?: ($ids['campaign'] ?? $ids['campaign_id'] ?? null);
            if (! isset($targets[$platform]) || (! $id && ! $targets[$platform])) {
                if ($strategy->isDeployed() || $strategy->deployment_status === 'deploy_unverified') {
                    $problems[] = "Missing platform or campaign ID for deployed strategy {$strategy->id}.";
                }

                continue;
            }
            $field = $platform.'_ads_account_id';
            $bound = $strategy->launch_intent['staged_accounts'][$field] ?? $strategy->launch_intent['accounts'][$field] ?? null;
            if ($bound && preg_replace('/^act_/', '', (string) $bound) !== preg_replace('/^act_/', '', (string) $customer->getAttribute($field))) {
                $problems[] = "The {$platform} account for strategy {$strategy->id} has changed.";
                $blocked[$platform][] = (string) ($id ?: $targets[$platform][0]);

                continue;
            }
            if ($id && (is_int($id) || is_string($id))) {
                $targets[$platform][] = (string) $id;
            } elseif ($id) {
                $problems[] = "Invalid campaign ID for strategy {$strategy->id}.";
            }
        }

        foreach ($targets as $platform => $ids) {
            $targets[$platform] = array_values(array_unique(array_diff($ids, $blocked[$platform] ?? [])));
        }

        return ['targets' => $targets, 'errors' => $problems];
    }

    /** A staged handover reuses its existing Google client. */
    public function pauseTargets(Customer $customer, Campaign $campaign, ?UpdateCampaignStatus $googleWriter = null): true|string|null
    {
        ['targets' => $targets, 'errors' => $problems] = $this->targets($customer, $campaign);
        $paused = false;
        foreach ($targets as $platform => $ids) {
            foreach ($ids as $id) {
                try {
                    if (! $this->pauseAndVerify($customer, $platform, $id, $googleWriter)) {
                        $problems[] = "{$platform} campaign {$id} refused the pause or its stopped status could not be verified.";

                        continue;
                    }
                    $paused = true;
                } catch (\Throwable $e) {
                    report($e);
                    $problems[] = "{$platform} campaign {$id}: ".$e->getMessage();
                }
            }
        }
        if ($problems !== []) {
            return implode('; ', $problems);
        }
        if (! $paused) {
            return null;
        }

        $campaign->applyPlatformStatus('PAUSED');

        return true;
    }

    private function pauseAndVerify(Customer $customer, string $platform, string $id, ?UpdateCampaignStatus $googleWriter): bool
    {
        switch ($platform) {
            case 'google':
                $account = $customer->cleanGoogleCustomerId();
                $result = ($googleWriter ?? app(UpdateCampaignStatus::class, ['customer' => $customer]))->pause($account, $id);

                return ($result['success'] ?? false) === true
                    && in_array(app(GetCampaignStatus::class, ['customer' => $customer])($account, $id)['status'] ?? null,
                        [GoogleStatus::PAUSED, GoogleStatus::REMOVED], true);
            case 'facebook':
                if (! $customer->facebook_ads_account_id) {
                    return false;
                }
                $facebook = app(FacebookCampaign::class, ['customer' => $customer]);
                if (! $facebook->updateCampaign($id, ['status' => 'PAUSED'])) {
                    return false;
                }
                $read = $facebook->getCampaign($id);

                return ($read['id'] ?? null) === $id
                    && (string) ($read['account_id'] ?? '') === preg_replace('/^act_/', '', $customer->facebook_ads_account_id)
                    && in_array($read['status'] ?? null, ['PAUSED', 'ARCHIVED', 'DELETED'], true);
            case 'microsoft':
                if (! $customer->microsoft_ads_account_id) {
                    return false;
                }
                $microsoft = app(MicrosoftCampaign::class, ['customer' => $customer]);

                return $microsoft->updateStatus($id, 'Paused')
                    && in_array($microsoft->getCampaignStatus($id), ['Paused', 'BudgetAndManualPaused', 'Deleted'], true);
            case 'linkedin':
                if (! $customer->linkedin_ads_account_id) {
                    return false;
                }
                $linkedin = app(LinkedInCampaign::class, ['customer' => $customer]);

                return $linkedin->updateStatus($id, 'PAUSED') !== null
                    && in_array($linkedin->getCampaign($id)['status'] ?? null, ['PAUSED', 'ARCHIVED', 'CANCELED'], true);
            default:
                return false;
        }
    }
}
