<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V26\Enums\BiddingStrategyTypeEnum\BiddingStrategyType;
use Google\Ads\GoogleAds\V26\Enums\BudgetPeriodEnum\BudgetPeriod;
use Google\Ads\GoogleAds\V26\Enums\BudgetStatusEnum\BudgetStatus;
use Google\Ads\GoogleAds\V26\Enums\BudgetTypeEnum\BudgetType;
use Google\Ads\GoogleAds\V26\Enums\CampaignExperimentTypeEnum\CampaignExperimentType;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V26\Enums\CustomerStatusEnum\CustomerStatus;
use Google\Ads\GoogleAds\V26\Resources\Campaign;
use Google\Ads\GoogleAds\V26\Services\CampaignOperation;
use Google\Ads\GoogleAds\V26\Services\MutateCampaignsRequest;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Google\Protobuf\FieldMask;
use RuntimeException;
use Throwable;

/** All existing-campaign writes and reads use the same operator-bound advertiser checks. */
final class GoogleCampaign implements ExecutionChannel
{
    public const ALREADY_PAUSED = 1;

    public const RPC = ['retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 12000]];

    public function prepare(Customer $business, array $binding, array $input): array
    {
        if (in_array($input['status'] ?? null, ['BID', 'BUDGET'], true)) {
            return (new GoogleAdjustment($this))->prepare($business, $binding, $input);
        }
        [, $payload] = $this->preflight($business, $binding, $input);
        $state = $payload['snapshot'];
        $preview = [
            'Google Ads account' => $state['account'],
            'Campaign' => $state['name'].' (#'.$state['campaign'].')',
            'Channel and bidding' => $state['channel'].' / '.$state['bidding'],
            'Status change' => $state['status'].' → '.$payload['input']['status'],
            'Current average daily budget' => $this->amount($state['currency'], $state['micros']),
            'Campaign schedule' => ($state['start'] ?: 'Existing start').' to '.($state['end'] ?: 'No end date returned').' (account time)',
        ];
        if ($payload['input']['status'] === 'ENABLED') {
            if (isset($state['bid'])) {
                $preview['Ad group default bid'] = $state['group_name'].' (#'.$binding['ad_group_id'].') · '.$this->amount($state['currency'], $state['bid']);
                $preview['Operator bid limit'] = $state['currency'].' '.$binding['bid_limit'].' for the default bid only. Keyword overrides and modifiers still apply.';
            }
            $preview['Approved budget ceiling'] = $state['currency'].' '.$payload['input']['max_daily_budget'];
            $preview['Spend risk'] = 'Enabling can start paid delivery immediately. The ceiling checks the current average daily budget only. Google can spend more on an individual day. The budget and schedule stay unchanged.';
        } else {
            $preview['Effect'] = 'Pause this campaign only. Charges for earlier delivery can still appear.';
        }

        return compact('preview', 'payload');
    }

    public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
    {
        if (in_array($payload['input']['status'] ?? null, ['BID', 'BUDGET'], true)) {
            return (new GoogleAdjustment($this))->execute($business, $binding, $payload, $beforeWrite);
        }
        [$client, $current] = $this->preflight($business, $binding, is_array($payload['input'] ?? null) ? $payload['input'] : []);
        if ($payload !== $current) {
            throw new ExecutionBlocked('The Google Ads campaign changed. Review a new preview.');
        }

        $state = $current['snapshot'];
        $status = $current['input']['status'];
        $resource = $state['resource'];
        try {
            $writer = $client->getCampaignServiceClient();
            $request = new MutateCampaignsRequest([
                'customer_id' => $state['account'],
                'operations' => [new CampaignOperation([
                    'update' => new Campaign(['resource_name' => $resource, 'status' => CampaignStatus::value($status)]),
                    'update_mask' => new FieldMask(['paths' => ['status']]),
                ])],
            ]);
        } catch (Throwable) {
            throw new ExecutionBlocked('The Google Ads status update could not be prepared.');
        }

        $beforeWrite();

        // From this point a timeout or mismatch is an unknown outcome, never a safe retry.
        try {
            $response = $writer->mutateCampaigns($request, self::RPC);
            $results = $response->getResults();
            $state['status'] = $status;
            $confirmed = $this->snapshot($client, $business, $binding);
            if (isset($state['bid'])) {
                $confirmed = GoogleAdjustment::withGroup($client, $binding, $confirmed);
            }
            if ($response->hasPartialFailureError() || count($results) !== 1 || $results[0]->getResourceName() !== $resource
                || $confirmed !== $state) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            throw new RuntimeException('Google Ads could not confirm the outcome. Check the campaign in Google Ads before taking any further action.');
        }

        return ['reference' => $resource, 'summary' => "Google Ads confirmed campaign #{$state['campaign']} is {$status}. Its budget was unchanged."];
    }

    /** @return array{GoogleAdsClient, array} */
    private function preflight(Customer $business, array $binding, array $input): array
    {
        $status = $input['status'] ?? null;
        if (! in_array($status, ['PAUSED', 'ENABLED'], true) || array_diff(array_keys($input), ['status', 'max_daily_budget'])) {
            throw new ExecutionBlocked('Choose only pause or enable for the bound campaign.');
        }
        $approved = ['status' => $status];
        $limit = $input['max_daily_budget'] ?? '';
        if ($status === 'ENABLED') {
            if (! is_string($limit) || ! preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,2}))?$/D', $limit, $parts)) {
                throw new ExecutionBlocked('Enter a positive budget ceiling with up to two decimal places.');
            }
            $cents = str_pad($parts[2] ?? '', 2, '0');
            $maximum = (int) $parts[1] * 1000000 + (int) $cents * 10000;
            if ($maximum < 1 || $business->google_ads_link_status !== 'active') {
                throw new ExecutionBlocked('Enabling requires a positive budget ceiling and an active advertiser-funded account link.');
            }
            $approved['max_daily_budget'] = $parts[1].'.'.$cents;
        } elseif ($limit !== '') {
            throw new ExecutionBlocked('A pause does not accept budget changes.');
        }

        [$client, $state] = $this->read($business, $binding);
        if ($status === 'ENABLED' && isset($binding['budget_limit'])) {
            PaidLimits::check($state['micros'], $binding);
            if (isset($binding['bid_limit'])) {
                $state = GoogleAdjustment::withGroup($client, $binding, $state);
                PaidLimits::check($state['micros'], $binding, $state['bid']);
            }
        }
        if ($state['status'] === $status) {
            throw new ExecutionBlocked('The campaign already has this status.', $status === 'PAUSED' ? self::ALREADY_PAUSED : 0);
        }
        if (isset($maximum) && $state['micros'] > $maximum) {
            throw new ExecutionBlocked('The existing average daily budget exceeds the approved ceiling.');
        }

        return [$client, ['input' => $approved, 'snapshot' => $state]];
    }

    /** @return array{GoogleAdsClient, array} */
    public function read(Customer $business, array $binding): array
    {
        try {
            // Reuse the platform MCC client. The reporting OAuth grant is never consulted.
            $client = app(UpdateCampaignStatus::class, ['customer' => $business])->getClient();
            if (! $client) {
                throw new ExecutionBlocked('The Google Ads manager connection is unavailable.');
            }
            $state = $this->snapshot($client, $business, $binding);
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (Throwable) {
            throw new ExecutionBlocked('Could not verify the bound campaign in Google Ads.');
        }

        return [$client, $state];
    }

    public static function account(GoogleAdsClient $client, Customer $business, array $binding): array
    {
        $account = $binding['customer_id'] ?? null;
        $currency = $binding['currency'] ?? null;
        $manager = (string) $client->getLoginCustomerId();
        if (! is_string($account) || ! preg_match('/^[1-9][0-9]{9}$/D', $account) || $account !== AgentTools::managedAccount($business)
            || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency) || $currency !== $business->billingCurrency()
            || ! preg_match('/^[1-9][0-9]{9}$/D', $manager) || $manager === $account
            || ($business->google_ads_manager_customer_id && str_replace('-', '', $business->google_ads_manager_customer_id) !== $manager)) {
            throw new ExecutionBlocked('The campaign binding, advertiser currency or manager link is invalid.');
        }

        return [$account, $currency, $manager];
    }

    private function snapshot(GoogleAdsClient $client, Customer $business, array $binding): array
    {
        [$account, $currency, $manager] = self::account($client, $business, $binding);
        $id = $binding['campaign_id'] ?? null;
        if (! is_string($id) || ! preg_match('/^[1-9][0-9]{0,18}$/D', $id) || (string) (int) $id !== $id) {
            throw new ExecutionBlocked('Invalid campaign.');
        }
        $resource = "customers/{$account}/campaigns/{$id}";
        // Never bypass legacy campaign-specific funding, launch and spend checks.
        if (CampaignSpendGuardrails::forGoogleResource($account, $resource)) {
            throw new ExecutionBlocked('This campaign has separate management controls. Use its existing approval process.');
        }

        $rows = $client->getGoogleAdsServiceClient()->search(new SearchGoogleAdsRequest([
            'customer_id' => $account,
            'query' => "SELECT customer.id, customer.manager, customer.status, customer.currency_code, customer.time_zone,
                campaign.resource_name, campaign.name, campaign.status, campaign.experiment_type,
                campaign.advertising_channel_type, campaign.bidding_strategy_type, campaign.campaign_budget,
                campaign.start_date_time, campaign.end_date_time, campaign_budget.resource_name,
                campaign_budget.period, campaign_budget.type, campaign_budget.status, campaign_budget.amount_micros,
                campaign_budget.total_amount_micros, campaign_budget.explicitly_shared, campaign_budget.reference_count
                FROM campaign WHERE campaign.resource_name = '{$resource}' LIMIT 2",
        ]), self::RPC)->iterateAllElements();
        $rows = iterator_to_array($rows, false);
        if (count($rows) !== 1) {
            throw new ExecutionBlocked('The bound campaign could not be identified uniquely.');
        }
        $advertiser = $rows[0]->getCustomer();
        $campaign = $rows[0]->getCampaign();
        $budget = $rows[0]->getCampaignBudget();
        if (! $advertiser || (string) $advertiser->getId() !== $account || ! $advertiser->hasManager() || $advertiser->getManager()
            || $advertiser->getStatus() !== CustomerStatus::ENABLED || $advertiser->getCurrencyCode() !== $currency
            || ! $campaign || $campaign->getResourceName() !== $resource || $campaign->getExperimentType() !== CampaignExperimentType::BASE
            || ! in_array($campaign->getStatus(), [CampaignStatus::PAUSED, CampaignStatus::ENABLED], true)
            || ! trim($campaign->getName()) || preg_match('/\p{C}/u', $campaign->getName())) {
            throw new ExecutionBlocked('The advertiser or campaign does not match an eligible Google Ads campaign.');
        }
        if (! $budget || ! preg_match("~^customers/{$account}/campaignBudgets/[1-9][0-9]*$~D", $budget->getResourceName())
            || $campaign->getCampaignBudget() !== $budget->getResourceName() || $budget->getStatus() !== BudgetStatus::ENABLED
            || $budget->getPeriod() !== BudgetPeriod::DAILY || $budget->getType() !== BudgetType::STANDARD
            || ! $budget->hasExplicitlyShared() || $budget->getExplicitlyShared() || (int) $budget->getReferenceCount() !== 1
            || (int) $budget->getTotalAmountMicros() !== 0 || (int) $budget->getAmountMicros() < 1) {
            throw new ExecutionBlocked('This action needs one verified, unshared standard daily budget.');
        }

        // The operator can unlink or replace the account while the remote read is in flight.
        $current = Customer::agentBusinesses()->where('agent_invite_only', true)->find($business->id);
        if (! $current || $current->uuid !== $business->uuid || AgentTools::managedAccount($current) !== $account
            || $current->google_ads_link_status !== $business->google_ads_link_status || $current->billingCurrency() !== $currency
            || $current->google_ads_manager_customer_id !== $business->google_ads_manager_customer_id) {
            throw new ExecutionBlocked('The workspace account link changed. Review the Google Ads destination.');
        }

        return [
            'business' => $business->uuid, 'account' => $account, 'manager' => $manager, 'link' => $business->google_ads_link_status,
            'resource' => $resource, 'campaign' => $id, 'name' => $campaign->getName(), 'status' => CampaignStatus::name($campaign->getStatus()),
            'channel' => AdvertisingChannelType::name($campaign->getAdvertisingChannelType()), 'bidding' => BiddingStrategyType::name($campaign->getBiddingStrategyType()),
            'start' => $campaign->getStartDateTime(), 'end' => $campaign->getEndDateTime(),
            'timezone' => $advertiser->getTimeZone(), 'budget' => $budget->getResourceName(), 'micros' => (int) $budget->getAmountMicros(), 'currency' => $currency,
        ];
    }

    private function amount(string $currency, int $micros): string
    {
        return $currency.' '.PaidLimits::display($micros);
    }
}
