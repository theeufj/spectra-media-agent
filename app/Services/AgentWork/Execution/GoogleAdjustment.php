<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V26\Resources\AdGroup;
use Google\Ads\GoogleAds\V26\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V26\Services\AdGroupOperation;
use Google\Ads\GoogleAds\V26\Services\CampaignBudgetOperation;
use Google\Ads\GoogleAds\V26\Services\MutateGoogleAdsRequest;
use Google\Ads\GoogleAds\V26\Services\MutateOperation;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Google\Protobuf\FieldMask;

/** One variable per change. No bidding strategy, keyword, audience or delivery status edits. */
final readonly class GoogleAdjustment implements ExecutionChannel
{
    public function __construct(private GoogleCampaign $campaign) {}

    public function prepare(Customer $business, array $binding, array $input): array
    {
        [, $payload] = $this->preflight($business, $binding, $input);
        $state = $payload['snapshot'];
        $currency = $state['currency'].' ';
        $preview = [
            'Google Ads account' => $state['account'],
            'Campaign' => $state['name'].' (#'.$state['campaign'].')',
            'Delivery status' => $state['status'].' (unchanged)',
            'Current average daily budget' => $currency.PaidLimits::display($state['micros']),
            'Approved budget ceiling' => $currency.$input['max_daily_budget'],
            'Operator daily limit' => $currency.$binding['budget_limit'],
        ];
        if ($input['status'] === 'BUDGET') {
            $preview['New average daily budget'] = $currency.$input['daily_budget'];
        } else {
            $preview['Ad group'] = $state['group_name'].' (#'.$binding['ad_group_id'].')';
            $preview['Default CPC bid'] = $currency.PaidLimits::display($state['bid']).' → '.$currency.$input['bid'];
            $preview['Operator bid limit'] = $currency.$binding['bid_limit'];
            $preview['Scope'] = 'The default manual bid changes. Keyword overrides and bid modifiers still apply.';
        }
        if (isset($input['hypothesis'])) {
            $preview['Hypothesis'] = $input['hypothesis'];
            $preview['Measurement'] = 'Compare seven complete days before and after the change, excluding the change day. Other changes can affect the comparison.';
        }
        $preview['Spend risk'] = 'An active campaign can spend at the new setting immediately. The daily budget is an average. Individual days can cost more.';

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
    {
        [$client, $current] = $this->preflight($business, $binding, $payload['input']);
        if ($current !== $payload) {
            throw new ExecutionBlocked('The campaign or bid changed. Preview it again.');
        }
        $state = $payload['snapshot'];
        $budget = $payload['input']['status'] === 'BUDGET';
        $resource = $budget ? $state['budget'] : $state['group'];
        $state[$budget ? 'micros' : 'bid'] = $payload['amount'];
        try {
            $update = $budget ? ['campaign_budget_operation' => new CampaignBudgetOperation([
                'update' => new CampaignBudget(['resource_name' => $resource, 'amount_micros' => $payload['amount']]),
                'update_mask' => new FieldMask(['paths' => ['amount_micros']]),
            ])] : ['ad_group_operation' => new AdGroupOperation([
                'update' => new AdGroup(['resource_name' => $resource, 'cpc_bid_micros' => $payload['amount']]),
                'update_mask' => new FieldMask(['paths' => ['cpc_bid_micros']]),
            ])];
            $writer = $client->getGoogleAdsServiceClient();
            $request = new MutateGoogleAdsRequest(['customer_id' => $state['account'], 'mutate_operations' => [new MutateOperation($update)]]);
        } catch (\Throwable) {
            throw new ExecutionBlocked('The campaign change could not be prepared.');
        }
        $beforeWrite();
        try {
            $response = $writer->mutate($request, GoogleCampaign::RPC);
            $results = $response->getMutateOperationResponses();
            if ($response->hasPartialFailureError() || count($results) !== 1
                || ($budget ? $results[0]->getCampaignBudgetResult() : $results[0]->getAdGroupResult())?->getResourceName() !== $resource
                || $this->snapshot($business, $binding, ! $budget)[1] !== $state) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            throw new \RuntimeException('Check the campaign in Google Ads before making another change.');
        }

        return ['reference' => $resource, 'summary' => 'Google Ads confirmed the '.($budget ? 'budget' : 'default CPC bid').' of '.$state['currency'].' '.PaidLimits::display($payload['amount']).'.'];
    }

    private function preflight(Customer $business, array $binding, array $input): array
    {
        $bid = ($input['status'] ?? '') === 'BID';
        $field = $bid ? 'bid' : 'daily_budget';
        if ($business->google_ads_link_status !== 'active' || ! isset($binding['budget_limit']) || ($bid && ! isset($binding['bid_limit']))
            || ! in_array($input['status'] ?? '', ['BID', 'BUDGET'], true) || array_diff(array_keys($input), ['status', $field, 'max_daily_budget', 'hypothesis'])) {
            throw new ExecutionBlocked('This change requires an active advertiser-funded account and separate operator limits.');
        }
        $amount = PaidLimits::micros($input[$field] ?? null);
        $maximum = PaidLimits::micros($input['max_daily_budget'] ?? null);
        [$client, $state] = $this->snapshot($business, $binding, $bid);
        $daily = $bid ? $state['micros'] : $amount;
        PaidLimits::check($daily, $binding, $bid ? $amount : null);
        if ($daily > $maximum || $amount === $state[$bid ? 'bid' : 'micros']) {
            throw new ExecutionBlocked('Choose a different amount within your approved daily limit.');
        }

        // Recheck the exact operator ceilings shown on the owner's preview, even if both limits still allow the amount.
        $limits = array_intersect_key($binding, $bid ? ['budget_limit' => true, 'bid_limit' => true] : ['budget_limit' => true]);

        return [$client, ['input' => $input, 'snapshot' => $state, 'amount' => $amount, 'limits' => $limits]];
    }

    /** @return array{GoogleAdsClient, array} */
    private function snapshot(Customer $business, array $binding, bool $bid): array
    {
        [$client, $state] = $this->campaign->read($business, $binding);
        if (! $bid) {
            return [$client, $state];
        }

        return [$client, self::withGroup($client, $binding, $state)];
    }

    public static function withGroup(GoogleAdsClient $client, array $binding, array $state): array
    {
        if ($state['channel'] !== 'SEARCH' || $state['bidding'] !== 'MANUAL_CPC'
            || ! preg_match('/^[1-9]\d{0,17}$/D', $binding['ad_group_id'] ?? '')) {
            throw new ExecutionBlocked('Only a verified manual CPC Search ad group can be adjusted.');
        }
        $group = "customers/{$state['account']}/adGroups/{$binding['ad_group_id']}";
        try {
            $rows = iterator_to_array($client->getGoogleAdsServiceClient()->search(new SearchGoogleAdsRequest([
                'customer_id' => $state['account'],
                'query' => "SELECT ad_group.resource_name, ad_group.name, ad_group.status, ad_group.campaign, ad_group.cpc_bid_micros
                    FROM ad_group WHERE ad_group.resource_name = '{$group}' AND campaign.resource_name = '{$state['resource']}' LIMIT 2",
            ]), GoogleCampaign::RPC)->iterateAllElements(), false);
            $ad = count($rows) === 1 ? $rows[0]->getAdGroup() : null;
            if ($ad && $ad->getResourceName() === $group && $ad->getCampaign() === $state['resource'] && $ad->getStatus() === AdGroupStatus::ENABLED
                && $ad->getCpcBidMicros() > 0 && trim($ad->getName()) && ! preg_match('/\p{C}/u', $ad->getName())) {
                return $state + ['group' => $group, 'group_name' => $ad->getName(), 'bid' => (int) $ad->getCpcBidMicros()];
            }
        } catch (\Throwable) {
            // Provider details can contain account data.
        }
        throw new ExecutionBlocked('The active ad group and bid could not be verified.');
    }
}
