<?php

namespace App\Services\GoogleAds\CommonServices;

use App\Models\Campaign;
use App\Services\GoogleAds\BaseGoogleAdsService;
use Google\Ads\GoogleAds\V26\Enums\AdGroupCriterionStatusEnum\AdGroupCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignCriterionStatusEnum\CampaignCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V26\Enums\CriterionTypeEnum\CriterionType;

/** A returned mutation ID is only a receipt. Re-read that exact criterion under the same customer and campaign. */
class ReadMinedKeyword extends BaseGoogleAdsService
{
    public function matches(Campaign $campaign, string $target, string $resource, string $keyword, int $matchType, bool $negative): bool
    {
        $account = $this->customer?->cleanGoogleCustomerId();
        $id = $campaign->googleCampaignNumericId();
        if (! $account || ! ctype_digit($account) || ! $id || $this->customer->is_sandbox
            || $campaign->customer_id !== $this->customer->id || $campaign->customer?->cleanGoogleCustomerId() !== $account
            || $campaign->googleAdsResourceName() !== "customers/{$account}/campaigns/{$id}") {
            return false;
        }

        if ($negative) {
            if ($target !== $campaign->googleAdsResourceName()
                || ! preg_match("#^customers/{$account}/campaignCriteria/{$id}~[0-9]+$#D", $resource)) {
                return false;
            }
            $table = 'campaign_criterion';
            $groupFields = '';
        } else {
            if (! preg_match("#^customers/{$account}/adGroups/([0-9]+)$#D", $target, $group)
                || ! preg_match("#^customers/{$account}/adGroupCriteria/{$group[1]}~[0-9]+$#D", $resource)) {
                return false;
            }
            $table = 'ad_group_criterion';
            $groupFields = 'ad_group.resource_name, ad_group.status, ';
        }

        $query = "SELECT campaign.resource_name, campaign.status, {$groupFields}
            {$table}.resource_name, {$table}.type, {$table}.status, {$table}.negative,
            {$table}.keyword.text, {$table}.keyword.match_type
            FROM {$table} WHERE campaign.id = {$id} AND {$table}.resource_name = '{$resource}'";
        $found = false;
        foreach ($this->rows($account, $query) as $row) {
            $criterion = $negative ? $row->getCampaignCriterion() : $row->getAdGroupCriterion();
            if ($found || $row->getCampaign()?->getResourceName() !== $campaign->googleAdsResourceName()
                || $row->getCampaign()->getStatus() !== CampaignStatus::ENABLED
                || (! $negative && ($row->getAdGroup()?->getResourceName() !== $target || $row->getAdGroup()->getStatus() !== AdGroupStatus::ENABLED))
                || $criterion?->getResourceName() !== $resource || $criterion->getType() !== CriterionType::KEYWORD
                || $criterion->getStatus() !== ($negative ? CampaignCriterionStatus::ENABLED : AdGroupCriterionStatus::ENABLED)
                || ! $criterion->hasNegative() || $criterion->getNegative() !== $negative
                || $criterion->getKeyword()?->getMatchType() !== $matchType
                || mb_strtolower(trim($criterion->getKeyword()->getText())) !== mb_strtolower(trim($keyword))) {
                return false;
            }
            $found = true;
        }

        return $found;
    }

    protected function rows(string $customerId, string $query): iterable
    {
        $this->ensureClient();

        return $this->searchQuery($customerId, $query)->iterateAllElements();
    }
}
