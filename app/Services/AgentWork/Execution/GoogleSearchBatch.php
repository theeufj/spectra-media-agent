<?php

namespace App\Services\AgentWork\Execution;

use App\Services\GoogleAds\SearchServices\CreateSearchCampaign;
use Google\Ads\GoogleAds\V26\Common\AdTextAsset;
use Google\Ads\GoogleAds\V26\Common\KeywordInfo;
use Google\Ads\GoogleAds\V26\Common\LocationInfo;
use Google\Ads\GoogleAds\V26\Common\ResponsiveSearchAdInfo;
use Google\Ads\GoogleAds\V26\Enums\AdGroupAdStatusEnum\AdGroupAdStatus;
use Google\Ads\GoogleAds\V26\Enums\AdGroupCriterionStatusEnum\AdGroupCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V26\Enums\AdGroupTypeEnum\AdGroupType;
use Google\Ads\GoogleAds\V26\Enums\BudgetDeliveryMethodEnum\BudgetDeliveryMethod;
use Google\Ads\GoogleAds\V26\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V26\Enums\ServedAssetFieldTypeEnum\ServedAssetFieldType;
use Google\Ads\GoogleAds\V26\Resources\Ad;
use Google\Ads\GoogleAds\V26\Resources\AdGroup;
use Google\Ads\GoogleAds\V26\Resources\AdGroupAd;
use Google\Ads\GoogleAds\V26\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V26\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V26\Resources\CampaignCriterion;
use Google\Ads\GoogleAds\V26\Services\AdGroupAdOperation;
use Google\Ads\GoogleAds\V26\Services\AdGroupCriterionOperation;
use Google\Ads\GoogleAds\V26\Services\AdGroupOperation;
use Google\Ads\GoogleAds\V26\Services\CampaignBudgetOperation;
use Google\Ads\GoogleAds\V26\Services\CampaignCriterionOperation;
use Google\Ads\GoogleAds\V26\Services\CampaignOperation;
use Google\Ads\GoogleAds\V26\Services\MutateGoogleAdsRequest;
use Google\Ads\GoogleAds\V26\Services\MutateOperation;

/** Negative IDs are transaction-local references. A rejected ad must not leave an orphan campaign or budget. */
final class GoogleSearchBatch
{
    public static function request(array $payload): MutateGoogleAdsRequest
    {
        $input = $payload['input'];
        $root = 'customers/'.$payload['account'];
        $budget = $root.'/campaignBudgets/-1';
        $campaign = $root.'/campaigns/-2';
        $group = $root.'/adGroups/-3';
        $search = CreateSearchCampaign::paused($input['name'], $budget, [
            'startDate' => $input['start'], 'endDate' => $input['end'], 'single_landing_page' => true,
        ])->setResourceName($campaign);
        $operations = [
            new MutateOperation(['campaign_budget_operation' => new CampaignBudgetOperation(['create' => new CampaignBudget([
                'resource_name' => $budget, 'amount_micros' => $payload['daily'], 'explicitly_shared' => false,
                'delivery_method' => BudgetDeliveryMethod::STANDARD,
            ])])]),
            new MutateOperation(['campaign_operation' => new CampaignOperation(['create' => $search])]),
            new MutateOperation(['campaign_criterion_operation' => new CampaignCriterionOperation(['create' => new CampaignCriterion([
                'campaign' => $campaign, 'location' => new LocationInfo(['geo_target_constant' => $payload['geo']]),
            ])])]),
            new MutateOperation(['ad_group_operation' => new AdGroupOperation(['create' => new AdGroup([
                'resource_name' => $group, 'campaign' => $campaign, 'type' => AdGroupType::SEARCH_STANDARD,
                'name' => $input['name'], 'status' => AdGroupStatus::ENABLED, 'cpc_bid_micros' => $payload['bid'],
            ])])]),
        ];
        foreach ($payload['keywords'] as $text) {
            $operations[] = new MutateOperation(['ad_group_criterion_operation' => new AdGroupCriterionOperation(['create' => new AdGroupCriterion([
                'ad_group' => $group, 'status' => AdGroupCriterionStatus::ENABLED,
                'keyword' => new KeywordInfo(['text' => $text, 'match_type' => KeywordMatchType::EXACT]),
            ])])]);
        }
        $textAssets = fn (array $values) => array_map(fn (string $text) => new AdTextAsset(['text' => $text]), $values);
        $headlines = $textAssets($payload['headlines']);
        $headlines[0]->setPinnedField(ServedAssetFieldType::HEADLINE_1);
        $operations[] = new MutateOperation(['ad_group_ad_operation' => new AdGroupAdOperation(['create' => new AdGroupAd([
            'ad_group' => $group, 'status' => AdGroupAdStatus::ENABLED,
            'ad' => new Ad(['final_urls' => [$input['url']], 'responsive_search_ad' => new ResponsiveSearchAdInfo([
                'headlines' => $headlines, 'descriptions' => $textAssets($payload['descriptions']),
            ])]),
        ])])]);

        return new MutateGoogleAdsRequest(['customer_id' => $payload['account'], 'partial_failure' => false, 'mutate_operations' => $operations]);
    }
}
