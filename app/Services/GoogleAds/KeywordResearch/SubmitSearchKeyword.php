<?php

namespace App\Services\GoogleAds\KeywordResearch;

use App\Services\GoogleAds\BaseGoogleAdsService;
use Google\Ads\GoogleAds\V26\Common\KeywordInfo;
use Google\Ads\GoogleAds\V26\Enums\AdGroupCriterionStatusEnum\AdGroupCriterionStatus;
use Google\Ads\GoogleAds\V26\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V26\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V26\Services\AdGroupCriterionOperation;
use Google\Ads\GoogleAds\V26\Services\MutateAdGroupCriteriaRequest;

/** Submit a single approved addition. Google validates exactly the same operation first. */
class SubmitSearchKeyword extends BaseGoogleAdsService
{
    public function add(array $candidate, int $cap): ?string
    {
        $customerId = $this->customer?->cleanGoogleCustomerId();
        if (! $customerId || $cap < 1 || ! preg_match('#^customers/'.preg_quote($customerId, '#').'/adGroups/[0-9]+$#D', $candidate['ad_group_resource'] ?? '')) {
            throw new \InvalidArgumentException('Keyword creation requires the verified customer, ad group and bid ceiling.');
        }
        $criterion = new AdGroupCriterion(['ad_group' => $candidate['ad_group_resource'],
            'keyword' => new KeywordInfo(['text' => $candidate['text'], 'match_type' => match ($candidate['match_type']) {
                'EXACT' => KeywordMatchType::EXACT,
                'PHRASE' => KeywordMatchType::PHRASE,
                default => throw new \InvalidArgumentException('Only exact or phrase matches are supported.'),
            }]),
            'status' => AdGroupCriterionStatus::ENABLED]);
        if ($candidate['set_keyword_bid'] ?? false) {
            $bid = $candidate['cpc_bid_micros'] ?? $cap;
            if (! is_int($bid) || $bid <= 0 || $bid > $cap) {
                throw new \InvalidArgumentException('The researched keyword bid exceeds the verified ceiling.');
            }
            $criterion->setCpcBidMicros($bid);
        }
        $request = new MutateAdGroupCriteriaRequest(['validate_only' => $this->dryRun, 'customer_id' => $customerId,
            'operations' => [new AdGroupCriterionOperation(['create' => $criterion])]]);
        $validation = clone $request;
        $validation->setValidateOnly(true);
        $this->sendRequest($validation);

        return $request->getValidateOnly() ? null : $this->sendRequest($request);
    }

    protected function sendRequest(MutateAdGroupCriteriaRequest $request): ?string
    {
        $this->ensureClient();
        $result = $this->client->getAdGroupCriterionServiceClient()->mutateAdGroupCriteria($request,
            ['retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 30000]]);

        return count($result->getResults()) > 0 ? $result->getResults()[0]->getResourceName() : null;
    }
}
