<?php

namespace Tests\Feature;

use App\Models\Campaign as LocalCampaign;
use App\Models\Customer;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\GoogleCampaign;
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
use Google\Ads\GoogleAds\V26\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V26\Resources\Customer as Advertiser;
use Google\Ads\GoogleAds\V26\Services\Client\CampaignServiceClient;
use Google\Ads\GoogleAds\V26\Services\Client\GoogleAdsServiceClient;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Google\Ads\GoogleAds\V26\Services\MutateCampaignResult;
use Google\Ads\GoogleAds\V26\Services\MutateCampaignsRequest;
use Google\Ads\GoogleAds\V26\Services\MutateCampaignsResponse;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Google\ApiCore\PagedListResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use RuntimeException;
use Tests\TestCase;

final class GoogleCampaignExecutionTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['customer_id' => '1234567890', 'campaign_id' => '97531', 'currency' => 'AUD'];

    private const ENABLE = ['status' => 'ENABLED', 'max_daily_budget' => '50.00'];

    private const RESOURCE = 'customers/1234567890/campaigns/97531';

    private Customer $business;

    private GoogleCampaign $channel;

    private array $rows = [];

    private array $writes = [];

    private bool $timeout = false;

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
        $reader = $this->createMock(GoogleAdsServiceClient::class);
        $reader->method('search')->willReturnCallback(function (SearchGoogleAdsRequest $request, array $options) {
            self::assertSame(self::BINDING['customer_id'], $request->getCustomerId());
            self::assertStringContainsString("WHERE campaign.resource_name = '".self::RESOURCE."'", $request->getQuery());
            self::assertFalse($options['retrySettings']['retriesEnabled']);
            $next = array_shift($this->rows);
            if (! $next) {
                throw new RuntimeException('sensitive read failure');
            }
            $page = $this->createMock(PagedListResponse::class);
            $page->method('iterateAllElements')->willReturn(new \ArrayIterator([$next]));

            return $page;
        });
        $writer = $this->createMock(CampaignServiceClient::class);
        $writer->method('mutateCampaigns')->willReturnCallback(function (MutateCampaignsRequest $request, array $options) {
            $this->writes[] = $request;
            self::assertFalse($options['retrySettings']['retriesEnabled']);
            if ($this->timeout) {
                throw new RuntimeException('sensitive provider timeout');
            }

            return new MutateCampaignsResponse(['results' => [new MutateCampaignResult(['resource_name' => self::RESOURCE])]]);
        });
        $google = $this->createMock(GoogleAdsClient::class);
        $google->method('getLoginCustomerId')->willReturn(9999999999);
        $google->method('getGoogleAdsServiceClient')->willReturn($reader);
        $google->method('getCampaignServiceClient')->willReturn($writer);
        $manager = $this->createMock(UpdateCampaignStatus::class);
        $manager->method('getClient')->willReturn($google);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $manager);
    }

    private function row(int $status = CampaignStatus::PAUSED): GoogleAdsRow
    {
        $budget = 'customers/1234567890/campaignBudgets/33';

        return new GoogleAdsRow([
            'customer' => new Advertiser(['id' => 1234567890, 'manager' => false, 'currency_code' => 'AUD', 'status' => CustomerStatus::ENABLED]),
            'campaign' => new Campaign([
                'name' => 'Studio leads', 'resource_name' => self::RESOURCE, 'campaign_budget' => $budget, 'status' => $status,
                'experiment_type' => CampaignExperimentType::BASE, 'advertising_channel_type' => AdvertisingChannelType::SEARCH,
                'bidding_strategy_type' => BiddingStrategyType::MANUAL_CPC,
            ]),
            'campaign_budget' => new CampaignBudget([
                'resource_name' => $budget, 'amount_micros' => 50000000, 'period' => BudgetPeriod::DAILY, 'type' => BudgetType::STANDARD,
                'explicitly_shared' => false, 'reference_count' => 1, 'status' => BudgetStatus::ENABLED,
            ]),
        ]);
    }

    public function test_preview_is_read_only_and_shows_exact_micros(): void
    {
        $row = $this->row();
        $row->getCampaignBudget()->setAmountMicros(49999999);
        $this->rows = [$row];
        $plan = $this->channel->prepare($this->business, self::BINDING, self::ENABLE);
        self::assertSame([], $this->writes);
        self::assertSame('AUD 49.999999', $plan['preview']['Current average daily budget']);
    }

    public function test_enabling_changes_only_status_and_checks_the_readback(): void
    {
        $this->rows = [$this->row(), $this->row(), $this->row(CampaignStatus::ENABLED)];
        $plan = $this->channel->prepare($this->business, self::BINDING, self::ENABLE);
        self::assertContains('AUD 50.00', $plan['preview']);
        self::assertStringContainsString('individual day', $plan['preview']['Spend risk']);
        $result = $this->channel->execute($this->business, self::BINDING, json_decode(json_encode($plan['payload']), true), static fn () => null);
        self::assertSame(self::RESOURCE, $result['reference']);
        self::assertSame([], $this->rows);
        self::assertCount(1, $this->writes);
        $request = $this->writes[0];
        self::assertSame('1234567890', $request->getCustomerId());
        self::assertCount(1, $request->getOperations());
        $operation = $request->getOperations()[0];
        self::assertSame(['status'], iterator_to_array($operation->getUpdateMask()->getPaths()));
        self::assertSame(self::RESOURCE, $operation->getUpdate()->getResourceName());
        self::assertSame(CampaignStatus::ENABLED, $operation->getUpdate()->getStatus());
        self::assertFalse($operation->getUpdate()->hasCampaignBudget());
    }

    public function test_pause_is_a_single_operation_and_a_repeat_is_blocked(): void
    {
        $enabled = $this->row(CampaignStatus::ENABLED);
        $this->rows = [$enabled, $enabled, $this->row(), $this->row()];
        $payload = $this->channel->prepare($this->business, self::BINDING, ['status' => 'PAUSED'])['payload'];
        $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null);
        self::assertSame(CampaignStatus::PAUSED, $this->writes[0]->getOperations()[0]->getUpdate()->getStatus());
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null));
        self::assertCount(1, $this->writes);
    }

    public function test_standing_permission_can_be_withdrawn_during_the_last_google_read(): void
    {
        $enabled = $this->row(CampaignStatus::ENABLED);
        $this->rows = [$enabled, $enabled];
        $payload = $this->channel->prepare($this->business, self::BINDING, ['status' => 'PAUSED'])['payload'];
        $checked = false;
        $this->blocked(function () use ($payload, &$checked) {
            $this->channel->execute($this->business, self::BINDING, $payload, function () use (&$checked) {
                self::assertSame([], $this->rows);
                $checked = true;
                throw new ExecutionBlocked('The plan was paused.');
            });
        });
        self::assertTrue($checked);
        self::assertSame([], $this->writes);
    }

    public function test_unsafe_or_incomplete_approvals_cannot_start_spend(): void
    {
        foreach ([null, '', '0', '-20', '5e1', '50.001', 50.0, '49.99'] as $bad) {
            $this->rows = [$this->row()];
            $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, ['status' => 'ENABLED', 'max_daily_budget' => $bad]));
        }
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, ['status' => 'REMOVED']));
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::ENABLE + ['campaign_id' => '777']));
        foreach (['customer_id' => '1234567891', 'campaign_id' => '1 OR 1', 'currency' => 'USD'] as $key => $value) {
            $this->blocked(fn () => $this->channel->prepare($this->business, [$key => $value] + self::BINDING, self::ENABLE));
        }
        foreach (['managed', null] as $status) {
            $this->business->google_ads_link_status = $status;
            $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::ENABLE));
        }
        self::assertSame([], $this->writes);
    }

    public function test_rereads_and_blocks_changed_or_unsafe_state_before_any_write(): void
    {
        $this->rows = [$this->row()];
        $payload = $this->channel->prepare($this->business, self::BINDING, self::ENABLE)['payload'];
        foreach ([
            fn ($row) => $row->getCampaign()->setName('Changed'),
            fn ($row) => $row->getCampaign()->setStatus(CampaignStatus::ENABLED),
            fn ($row) => $row->getCustomer()->setId(9876543210),
            fn ($row) => $row->getCustomer()->setCurrencyCode('USD'),
            fn ($row) => $row->getCustomer()->setManager(true),
            fn ($row) => $row->getCampaignBudget()->setAmountMicros(50000001),
            fn ($row) => $row->getCampaignBudget()->setAmountMicros(49999999),
            fn ($row) => $row->getCampaignBudget()->setExplicitlyShared(true),
            fn ($row) => $row->getCampaignBudget()->setReferenceCount(2),
            fn ($row) => $row->getCampaignBudget()->setPeriod(BudgetPeriod::CUSTOM_PERIOD),
        ] as $change) {
            $row = $this->row();
            $change($row);
            $this->rows = [$row];
            $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null));
        }
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null));
        self::assertSame([], $this->writes);
    }

    public function test_lost_advertiser_link_blocks_a_stale_approved_snapshot(): void
    {
        $this->rows = [$this->row(), $this->row()];
        $payload = $this->channel->prepare($this->business, self::BINDING, self::ENABLE)['payload'];
        Customer::whereKey($this->business->id)->update(['google_ads_link_status' => null]);
        $this->blocked(fn () => $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null));
        self::assertSame([], $this->writes);
    }

    public function test_campaigns_governed_by_legacy_spend_controls_are_excluded(): void
    {
        LocalCampaign::factory()->create(['customer_id' => $this->business->id, 'google_ads_campaign_id' => '97531']);
        $this->rows = [$this->row()];
        $this->blocked(fn () => $this->channel->prepare($this->business, self::BINDING, self::ENABLE));
        self::assertCount(1, $this->rows);
        self::assertSame([], $this->writes);
    }

    public function test_timeout_and_unverified_readback_are_ambiguous_and_never_retried(): void
    {
        foreach ([true, false] as $timeout) {
            $this->timeout = $timeout;
            $this->writes = [];
            $this->rows = [$this->row(), $this->row(), $this->row()];
            $payload = $this->channel->prepare($this->business, self::BINDING, self::ENABLE)['payload'];
            try {
                $this->channel->execute($this->business, self::BINDING, $payload, static fn () => null);
                self::fail('An unconfirmed write was marked successful.');
            } catch (RuntimeException $e) {
                self::assertNotInstanceOf(ExecutionBlocked::class, $e);
                self::assertStringNotContainsString('sensitive', $e->getMessage());
                self::assertCount(1, $this->writes);
            }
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
}
