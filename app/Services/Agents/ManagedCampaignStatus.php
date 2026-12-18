<?php

namespace App\Services\Agents;

use App\Models\Campaign;
use App\Services\Campaigns\CampaignBudgetService;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\LinkedInAds\CampaignService as LinkedIn;
use App\Services\MicrosoftAds\CampaignService as Microsoft;

/** Status transitions from optimisation and healing require a scoped read on both sides of the write. */
final class ManagedCampaignStatus
{
    public static function linkedIn(Campaign $campaign, LinkedIn $service, string $expected, string $reason): bool
    {
        $id = preg_replace('/^urn:li:sponsoredCampaign:/', '', (string) $campaign->linkedin_campaign_id);
        $account = preg_replace('/^urn:li:sponsoredAccount:/', '', (string) $campaign->customer?->linkedin_ads_account_id);
        if (! ctype_digit($id) || ! ctype_digit($account)) {
            return false;
        }
        $read = static function () use ($service, $account, $id): ?string {
            $row = $service->getCampaign($id);
            if (($row['account'] ?? null) !== 'urn:li:sponsoredAccount:'.$account
                || preg_replace('/^urn:li:sponsoredCampaign:/', '', (string) ($row['id'] ?? '')) !== $id) {
                return null;
            }

            return $row['status'] ?? null;
        };

        return self::transition($campaign, 'linkedin', $id, $expected, $reason, $read,
            static fn () => $service->updateStatus($id, $expected) !== null);
    }

    public static function resumeMicrosoft(Campaign $campaign, Microsoft $service): bool
    {
        $id = (string) $campaign->microsoft_ads_campaign_id;
        if (! ctype_digit($id) || ! $campaign->customer?->microsoft_ads_account_id) {
            return false;
        }
        $read = static function () use ($service, $id): ?string {
            $row = $service->getCampaign($id)['Campaigns']['Campaign'] ?? [];
            $row = array_is_list($row) ? ($row[0] ?? []) : $row;

            return (string) ($row['Id'] ?? '') === $id ? ($row['Status'] ?? null) : null;
        };

        return self::transition($campaign, 'microsoft', $id, 'Active', 'zero_delivery', $read,
            static fn () => $service->updateStatus($id, 'Active'));
    }

    private static function transition(Campaign $campaign, string $platform, string $id, string $expected, string $reason,
        callable $read, callable $submit): bool
    {
        $active = strtoupper($expected) === 'ACTIVE';
        $before = $read();
        $current = $campaign->fresh(['customer']);
        $field = $platform === 'linkedin' ? 'linkedin_campaign_id' : 'microsoft_ads_campaign_id';
        $account = $platform.'_ads_account_id';
        if (! $current || $current->$field !== $campaign->$field || $current->customer_id !== $campaign->customer_id
            || $current->customer?->$account !== $campaign->customer?->$account
            || strtoupper((string) $before) !== ($active ? 'PAUSED' : 'ACTIVE')
            || CampaignSpendGuardrails::automaticChangesSuspended($current)
            || ($active && (! CampaignSpendGuardrails::canEnable($current)
                || app(CampaignBudgetService::class)->automaticHoldReason($current)))) {
            PlatformWrite::record($campaign, $platform, $id, 'campaign_status', 'blocked',
                ['before' => $before, 'expected' => $expected, 'reason' => 'status_or_eligibility_changed']);

            return false;
        }

        return PlatformWrite::confirm($campaign, $platform, $id, 'campaign_status', $expected, $before, $submit, $read, $reason);
    }
}
