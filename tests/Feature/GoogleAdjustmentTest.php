<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\GoogleCampaign;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Common\Metrics;
use Google\Ads\GoogleAds\V26\Common\Segments;
use Google\Ads\GoogleAds\V26\Enums\AdGroupStatusEnum\AdGroupStatus;
use Google\Ads\GoogleAds\V26\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V26\Enums\BiddingStrategyTypeEnum\BiddingStrategyType;
use Google\Ads\GoogleAds\V26\Enums\BudgetPeriodEnum\BudgetPeriod;
use Google\Ads\GoogleAds\V26\Enums\BudgetStatusEnum\BudgetStatus;
use Google\Ads\GoogleAds\V26\Enums\BudgetTypeEnum\BudgetType;
use Google\Ads\GoogleAds\V26\Enums\CampaignExperimentTypeEnum\CampaignExperimentType;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus;
use Google\Ads\GoogleAds\V26\Enums\CustomerStatusEnum\CustomerStatus;
use Google\Ads\GoogleAds\V26\Resources\AdGroup;
use Google\Ads\GoogleAds\V26\Resources\Campaign;
use Google\Ads\GoogleAds\V26\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V26\Resources\Customer as Advertiser;
use Google\Ads\GoogleAds\V26\Services\Client\GoogleAdsServiceClient;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Google\Ads\GoogleAds\V26\Services\MutateAdGroupResult;
use Google\Ads\GoogleAds\V26\Services\MutateCampaignBudgetResult;
use Google\Ads\GoogleAds\V26\Services\MutateGoogleAdsRequest;
use Google\Ads\GoogleAds\V26\Services\MutateGoogleAdsResponse;
use Google\Ads\GoogleAds\V26\Services\MutateOperationResponse;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Google\ApiCore\PagedListResponse;
use Google\Rpc\Status;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class GoogleAdjustmentTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['customer_id' => '1234567890', 'campaign_id' => '97531', 'currency' => 'AUD',
        'budget_limit' => '60.00', 'ad_group_id' => '99', 'bid_limit' => '2.00'];

    private const RESOURCE = 'customers/1234567890/campaigns/97531';

    private const BUDGET = 'customers/1234567890/campaignBudgets/33';

    private const GROUP = 'customers/1234567890/adGroups/99';

    private const CHANGE = ['status' => 'BUDGET', 'daily_budget' => '54.13', 'max_daily_budget' => '55.00'];

    private const BID = ['status' => 'BID', 'bid' => '1.77', 'max_daily_budget' => '50.00'];

    private Customer $business;

    private GoogleCampaign $channel;

    private array $rows = [];

    private array $writes = [];

    private string $outcome = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        config(['googleads.mcc_customer_id' => '9999999999']);
        $this->business = Customer::factory()->create([
            'agent_invite_only' => true, 'advertising_enabled' => false, 'currency_code' => 'AUD',
            'google_ads_customer_id' => '123-456-7890', 'google_ads_manager_customer_id' => '999-999-9999',
            'google_ads_link_status' => 'active', 'google_ads_customer_is_manager' => false,
        ]);
        $this->channel = new GoogleCampaign;
        $service = $this->createMock(GoogleAdsServiceClient::class);
        $service->method('search')->willReturnCallback(function (SearchGoogleAdsRequest $request, array $options) {
            self::assertSame(self::BINDING['customer_id'], $request->getCustomerId());
            self::assertSame(GoogleCampaign::RPC, $options);
            $row = array_shift($this->rows);
            if (! $row) {
                throw new RuntimeException('sensitive provider message');
            }
            $query = $request->getQuery();
            self::assertStringContainsString("campaign.resource_name = '".self::RESOURCE."'", $query);
            if (! is_array($row) && $row->getAdGroup()) {
                self::assertStringContainsString("ad_group.resource_name = '".self::GROUP."'", $query);
            }
            $page = $this->createMock(PagedListResponse::class);
            $page->method('iterateAllElements')->willReturn(new \ArrayIterator(is_array($row) ? $row : [$row]));

            return $page;
        });
        $service->method('mutate')->willReturnCallback(function (MutateGoogleAdsRequest $request, array $options) {
            $this->writes[] = $request;
            self::assertSame(GoogleCampaign::RPC, $options);
            if ($this->outcome === 'timeout') {
                throw new RuntimeException('sensitive provider timeout');
            }
            $budget = $request->getMutateOperations()[0]->getCampaignBudgetOperation();
            $result = new MutateOperationResponse($budget
                ? ['campaign_budget_result' => new MutateCampaignBudgetResult(['resource_name' => self::BUDGET])]
                : ['ad_group_result' => new MutateAdGroupResult(['resource_name' => self::GROUP])]);
            $response = new MutateGoogleAdsResponse(['mutate_operation_responses' => [$result]]);
            if ($this->outcome === 'partial') {
                $response->setPartialFailureError(new Status(['code' => 1, 'message' => 'sensitive']));
            }

            return $response;
        });
        $google = $this->createMock(GoogleAdsClient::class);
        $google->method('getLoginCustomerId')->willReturn(9999999999);
        $google->method('getGoogleAdsServiceClient')->willReturn($service);
        $google->expects(self::never())->method('getCampaignServiceClient');
        $manager = $this->createMock(UpdateCampaignStatus::class);
        $manager->method('getClient')->willReturn($google);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $manager);
    }

    private function row(int $amount = 50000000): GoogleAdsRow
    {
        $budget = self::BUDGET;

        return new GoogleAdsRow([
            'customer' => new Advertiser(['time_zone' => 'Australia/Sydney', 'id' => 1234567890, 'manager' => false, 'currency_code' => 'AUD', 'status' => CustomerStatus::ENABLED]),
            'campaign' => new Campaign([
                'name' => 'Studio leads', 'resource_name' => self::RESOURCE, 'campaign_budget' => $budget, 'status' => CampaignStatus::ENABLED,
                'experiment_type' => CampaignExperimentType::BASE, 'advertising_channel_type' => AdvertisingChannelType::SEARCH,
                'bidding_strategy_type' => BiddingStrategyType::MANUAL_CPC,
            ]),
            'campaign_budget' => new CampaignBudget([
                'resource_name' => $budget, 'amount_micros' => $amount, 'period' => BudgetPeriod::DAILY, 'type' => BudgetType::STANDARD,
                'explicitly_shared' => false, 'reference_count' => 1, 'status' => BudgetStatus::ENABLED,
            ]),
        ]);
    }

    private function group(int $amount = 1000000): GoogleAdsRow
    {
        return new GoogleAdsRow(['ad_group' => new AdGroup([
            'resource_name' => self::GROUP, 'campaign' => self::RESOURCE, 'status' => AdGroupStatus::ENABLED,
            'name' => 'Studio repairs', 'cpc_bid_micros' => $amount,
        ])]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_exact_approved_field_changes_once_and_is_read_back(bool $bid): void
    {
        $this->rows = $bid
            ? [$this->row(), $this->group(), $this->row(), $this->group(), $this->row(), $this->group(1770000)]
            : [$this->row(), $this->row(), $this->row(54130000)];
        $input = ($bid ? self::BID : self::CHANGE) + ['hypothesis' => 'Increase qualified enquiries.'];
        $plan = $this->channel->prepare($this->business, self::BINDING, $input);
        self::assertSame('ENABLED (unchanged)', $plan['preview']['Delivery status']);
        self::assertSame('AUD 60.00', $plan['preview']['Operator daily limit']);
        self::assertSame($input['hypothesis'], $plan['preview']['Hypothesis']);
        self::assertCount(0, $this->writes);
        $checked = 0;
        $result = $this->channel->execute($this->business, self::BINDING, json_decode(json_encode($plan['payload']), true),
            function () use (&$checked, $bid) {
                self::assertCount($bid ? 2 : 1, $this->rows);
                self::assertCount(0, $this->writes);
                $checked++;
            });
        self::assertSame(1, $checked);
        self::assertSame([], $this->rows);
        self::assertCount(1, $this->writes);
        $request = $this->writes[0];
        self::assertSame('1234567890', $request->getCustomerId());
        self::assertFalse($request->getPartialFailure());
        self::assertCount(1, $request->getMutateOperations());
        $operation = $request->getMutateOperations()[0];
        $change = $bid ? $operation->getAdGroupOperation() : $operation->getCampaignBudgetOperation();
        self::assertSame([$bid ? 'cpc_bid_micros' : 'amount_micros'], iterator_to_array($change->getUpdateMask()->getPaths()));
        self::assertSame($bid ? self::GROUP : self::BUDGET, $change->getUpdate()->getResourceName());
        self::assertSame($change->getUpdate()->getResourceName(), $result['reference']);
        self::assertSame($bid ? 1770000 : 54130000, $bid ? $change->getUpdate()->getCpcBidMicros() : $change->getUpdate()->getAmountMicros());
        self::assertStringContainsString($bid ? 'AUD 1.77' : 'AUD 54.13', $result['summary']);
    }

    public function test_limits_and_the_advertiser_link_must_allow_the_exact_amount(): void
    {
        foreach ([
            [['budget_limit' => null], self::CHANGE],
            [['budget_limit' => '54.12'], self::CHANGE],
            [['bid_limit' => null], self::BID],
            [['bid_limit' => '1.76'], self::BID],
            [['budget_limit' => '49.99'], self::BID],
            [['ad_group_id' => null], self::BID],
            [[], ['max_daily_budget' => '54.12'] + self::CHANGE],
            [[], ['max_daily_budget' => '49.99'] + self::BID],
            [[], ['max_daily_budget' => null] + self::CHANGE],
            [[], ['bid' => '1.001'] + self::BID],
            [[], ['bid' => '1.00'] + self::BID],
            [[], ['daily_budget' => '0'] + self::CHANGE],
            [[], ['daily_budget' => '50.00'] + self::CHANGE],
            [[], self::BID + ['daily_budget' => '50.00']],
        ] as [$binding, $input]) {
            $this->rows = [$this->row(), $this->group()];
            $this->blocked(fn () => $this->channel->prepare($this->business, $binding + self::BINDING, $input));
        }
        $this->business->google_ads_link_status = 'managed';
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::CHANGE));
        self::assertCount(0, $this->writes);
    }

    public function test_operator_ceiling_blocks_enabling_but_still_permits_a_safety_pause(): void
    {
        $binding = ['budget_limit' => '49.99'] + self::BINDING;
        $row = $this->row();
        $row->getCampaign()->setStatus(CampaignStatus::PAUSED);
        $this->rows = [$row, $this->row()];
        $this->blocked(fn () => $this->channel->prepare($this->business, $binding, ['status' => 'ENABLED', 'max_daily_budget' => '55.00']));
        $plan = $this->channel->prepare($this->business, $binding, ['status' => 'PAUSED']);
        self::assertSame('PAUSED', $plan['payload']['input']['status']);
        self::assertSame([], $this->rows);
        self::assertCount(0, $this->writes);
    }

    public function test_bound_group_must_be_under_its_limit_and_unchanged_to_activate(): void
    {
        $row = $this->row();
        $row->getCampaign()->setStatus(CampaignStatus::PAUSED);
        $this->rows = [$row, $this->group(2000001), $row, $this->group(), $row, $this->group(1500000)];
        $activate = ['status' => 'ENABLED', 'max_daily_budget' => '55.00'];
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, $activate));
        $plan = $this->channel->prepare($this->business, self::BINDING, $activate);
        self::assertStringContainsString('AUD 1.00', $plan['preview']['Ad group default bid']);
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $plan['payload'], fn () => self::fail()));
        self::assertCount(0, $this->writes);
    }

    public function test_a_new_operator_limit_or_changed_budget_invalidates_the_review_before_writing(): void
    {
        $this->rows = [$this->row(), $this->row(50000001), $this->row()];
        $payload = $this->channel->prepare($this->business, self::BINDING, self::CHANGE)['payload'];
        foreach ([self::BINDING, ['budget_limit' => '58.00'] + self::BINDING] as $binding) {
            $this->blocked(fn () => $this->channel->execute($this->business, $binding, $payload, static fn () => self::fail('Drift reached approval')));
        }
        self::assertCount(0, $this->writes);
    }

    public function test_no_write_on_budget_bid_campaign_or_ad_group_drift_or_withdrawn_approval(): void
    {
        $this->rows = [$this->row(), $this->group()];
        $payload = $this->channel->prepare($this->business, self::BINDING, self::BID)['payload'];
        foreach ([
            fn ($row, $group) => $group->getAdGroup()->setStatus(AdGroupStatus::PAUSED),
            fn ($row, $group) => $group->getAdGroup()->setCampaign('customers/1234567890/campaigns/5'),
            fn ($row, $group) => $group->getAdGroup()->setResourceName('customers/1234567890/adGroups/5'),
            fn ($row, $group) => $group->getAdGroup()->setCpcBidMicros(1000001),
            fn ($row) => $row->getCampaign()->setBiddingStrategyType(BiddingStrategyType::MAXIMIZE_CONVERSIONS),
            fn ($row) => $row->getCampaign()->setAdvertisingChannelType(AdvertisingChannelType::DISPLAY),
            fn ($row) => $row->getCampaignBudget()->setAmountMicros(49999999),
            fn ($row) => $row->getCampaignBudget()->setExplicitlyShared(true),
        ] as $change) {
            $row = $this->row();
            $group = $this->group();
            $change($row, $group);
            $this->rows = [$row, $group];
            $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => self::fail('Drift reached approval')));
        }
        $this->rows = [$this->row(), $this->group()];
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => throw new ExecutionBlocked('Withdrawn')));
        self::assertCount(0, $this->writes);
    }

    #[TestWith(['timeout'])]
    #[TestWith(['partial'])]
    #[TestWith(['unchanged'])]
    public function test_no_retry_or_false_success_after_an_uncertain_provider_response(string $outcome): void
    {
        $this->outcome = $outcome;
        $this->rows = [$this->row(), $this->row(), $this->row()];
        $payload = $this->channel->prepare($this->business, self::BINDING, self::CHANGE)['payload'];
        try {
            $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null);
            self::fail('Unconfirmed change reported as successful.');
        } catch (RuntimeException $e) {
            self::assertNotInstanceOf(ExecutionBlocked::class, $e);
            self::assertStringNotContainsString('sensitive', $e->getMessage());
            self::assertCount(1, $this->writes);
        }
    }

    private function blocked(callable $call): void
    {
        try {
            $call();
            self::fail('Expected to be blocked before mutation.');
        } catch (ExecutionBlocked $e) {
            self::assertStringNotContainsString('sensitive', $e->getMessage());
        }
    }

    private function performanceRow(string $date, int $micros, int $clicks, int $conversions): GoogleAdsRow
    {
        return new GoogleAdsRow([
            'campaign' => new Campaign(['resource_name' => self::RESOURCE]),
            'segments' => new Segments(['date' => $date]),
            'metrics' => new Metrics(['cost_micros' => $micros, 'clicks' => $clicks, 'conversions' => $conversions]),
        ]);
    }

    public function test_bound_owner_can_compare_before_and_after_an_approved_budget_test_once_the_full_window_elapses(): void
    {
        config(['agent_work.enabled' => true]);
        $this->travelTo('2027-01-14 16:00:00 UTC'); // Jan 15 in Sydney
        $this->withoutVite();
        Mail::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['paid_media_manager']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $link = $this->business->only(['currency_code', 'google_ads_customer_id',
            'google_ads_manager_customer_id', 'google_ads_link_status', 'google_ads_customer_is_manager']);
        $this->business->forceFill(['google_ads_customer_id' => null])->save();
        $business->refresh()->forceFill($link)->save();
        app(\App\Services\AgentWork\AgentTools::class)->grant($owner, $business, 'google_ads', '1234567890', 'Studio', []);
        $destinations = app(Destinations::class);
        $url = route('agents.execution.google.performance', $business);
        $this->getJson($url)->assertNotFound();
        $destinations->bind($business, 'google_ads', array_intersect_key(self::BINDING, array_flip(['customer_id', 'campaign_id', 'currency'])));
        $this->getJson($url)->assertUnprocessable();
        $destinations->bind($business, 'google_ads', self::BINDING);
        $props = $this->get(route('agents.execution.index', $business))->assertOk()->viewData('page')['props'];
        self::assertSame($url, $props['paid']['google_ads']['performanceUrl']);
        $this->rows = [$this->row(), [$this->performanceRow('2027-01-14', 23000001, 30, 0)]];
        $this->getJson($url)->assertOk()->assertJsonPath('suggest', '45.00')->assertJsonPath('windows.after.cost', '23.000001')
            ->assertJsonPath('windows.after.to', '2027-01-14');
        $this->rows = [$this->row(), $this->row(), $this->row(54130000)];
        $this->post(route('agents.execution.preview', $business), ['channel' => 'google_ads',
            'input' => self::CHANGE + ['hypothesis' => 'More qualified visitors.']])->assertSessionHasNoErrors();
        $action = MarketingExecution::forCustomer($business)->sole();
        self::assertSame('review', $action->status);
        self::assertCount(0, $this->writes);
        $this->post(route('agents.execution.decide', [$business, $action]), ['decision' => 'approve', 'confirm' => true])->assertSessionHasNoErrors();
        app(MarketingActions::class)->run($business->id, $action->id);
        self::assertSame('succeeded', $action->refresh()->status);
        self::assertCount(1, $this->writes);
        $results = route('agents.execution.google.performance', [$business, $action]);
        $this->rows = [$this->row(54130000)];
        $this->getJson($results)->assertOk()->assertJsonPath('pending', '2027-01-23')->assertJsonMissingPath('windows');
        $this->travel(8)->days();
        $this->rows = [$this->row(54130000), [
            $this->performanceRow('2027-01-14', 70000000, 10, 1),
            $this->performanceRow('2027-01-15', 99999999, 999, 99),
            $this->performanceRow('2027-01-16', 51000000, 55, 2),
        ]];
        $this->getJson($results)->assertOk()->assertJsonPath('windows.before.from', '2027-01-08')
            ->assertJsonPath('windows.before.cost', '70.00')->assertJsonPath('windows.after.from', '2027-01-16')
            ->assertJsonPath('windows.after.clicks', 55)->assertJsonPath('windows.after.conversions', 2)
            ->assertJsonPath('suggest', null);
        $destinations->bind($business, 'google_ads', self::BINDING);
        $this->getJson($results)->assertNotFound();
        self::assertCount(1, $this->writes);
    }
}
