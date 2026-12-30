<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\GoogleSearchLaunch;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\WorkspaceInvitations;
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
use Google\Ads\GoogleAds\V26\Enums\GeoTargetConstantStatusEnum\GeoTargetConstantStatus;
use Google\Ads\GoogleAds\V26\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V26\Enums\PositiveGeoTargetTypeEnum\PositiveGeoTargetType;
use Google\Ads\GoogleAds\V26\Enums\ServedAssetFieldTypeEnum\ServedAssetFieldType;
use Google\Ads\GoogleAds\V26\Resources\Campaign;
use Google\Ads\GoogleAds\V26\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V26\Resources\Customer as Advertiser;
use Google\Ads\GoogleAds\V26\Resources\GeoTargetConstant;
use Google\Ads\GoogleAds\V26\Services as Ads;
use Google\Ads\GoogleAds\V26\Services\Client\GoogleAdsServiceClient;
use Google\ApiCore\PagedListResponse;
use Google\Rpc\Status;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

final class GoogleSearchLaunchTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['customer_id' => '1234567890', 'currency' => 'AUD', 'location_id' => '2036', 'budget_limit' => '50', 'bid_limit' => '2.50'];

    private const ROOT = 'customers/1234567890/';

    private Customer $business;

    private GoogleSearchLaunch $launch;

    private array $input;

    private array $calls = [];

    private string $fault = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['googleads.mcc_customer_id' => '9999999999']);
        $this->business = Customer::factory()->create([
            'website' => 'https://studio.example.com', 'agent_invite_only' => true, 'advertising_enabled' => false, 'currency_code' => 'AUD',
            'google_ads_customer_id' => '123-456-7890', 'google_ads_manager_customer_id' => '999-999-9999',
            'google_ads_link_status' => 'active', 'google_ads_customer_is_manager' => false,
        ]);
        $this->input = [
            'name' => 'Studio leads', 'url' => 'https://studio.example.com/book', 'start' => now()->addDays(2)->toDateString(),
            'end' => now()->addDays(16)->toDateString(), 'daily_budget' => '49.99', 'bid' => '2.50',
            'keywords' => "book studio\nstudio hire", 'headlines' => "Book a studio\nStudio hire\nReserve your space",
            'descriptions' => "Find a convenient date.\nCheck availability.", 'non_political' => true,
        ];
        $this->launch = new GoogleSearchLaunch;
        $service = $this->createMock(GoogleAdsServiceClient::class);
        $service->method('search')->willReturnCallback(function (Ads\SearchGoogleAdsRequest $request, array $options) {
            self::assertSame(self::BINDING['customer_id'], $request->getCustomerId());
            self::assertFalse($options['retrySettings']['retriesEnabled']);
            $query = $request->getQuery();
            $rows = match (true) {
                str_contains($query, 'FROM customer LIMIT') => [new Ads\GoogleAdsRow(['customer' => $this->advertiser()])],
                str_contains($query, "geo_target_constant.resource_name = 'geoTargetConstants/2036'") => [new Ads\GoogleAdsRow([
                    'geo_target_constant' => new GeoTargetConstant(['resource_name' => 'geoTargetConstants/2036',
                        'canonical_name' => 'Australia', 'status' => $this->fault === 'geo' ? GeoTargetConstantStatus::REMOVAL_PLANNED : GeoTargetConstantStatus::ENABLED]),
                ])],
                str_contains($query, "WHERE campaign.name = 'Studio leads'") => $this->fault === 'duplicate' ? [new Ads\GoogleAdsRow] : [],
                str_contains($query, "campaign.resource_name = '".self::ROOT."campaigns/42'") => [$this->readback()],
                default => throw new RuntimeException('Unexpected Google read.'),
            };
            $page = $this->createMock(PagedListResponse::class);
            $page->method('iterateAllElements')->willReturn(new \ArrayIterator($rows));

            return $page;
        });
        $service->method('mutate')->willReturnCallback(function (Ads\MutateGoogleAdsRequest $request, array $options) {
            $this->calls[] = $request;
            self::assertFalse($options['retrySettings']['retriesEnabled']);
            if ($request->getValidateOnly()) {
                if ($this->fault === 'invalid') {
                    throw new RuntimeException('Sensitive failure.');
                }
                if ($this->fault === 'partial_validate') {
                    return (new Ads\MutateGoogleAdsResponse)->setPartialFailureError(new Status(['code' => 3]));
                }

                return new Ads\MutateGoogleAdsResponse;
            }
            if ($this->fault === 'timeout') {
                throw new RuntimeException('Sensitive timeout.');
            }

            return $this->response();
        });
        $google = $this->createMock(GoogleAdsClient::class);
        $google->method('getLoginCustomerId')->willReturn(9999999999);
        $google->method('getGoogleAdsServiceClient')->willReturn($service);
        $manager = $this->createMock(UpdateCampaignStatus::class);
        $manager->method('getClient')->willReturn($google);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $manager);
    }

    private function advertiser(): Advertiser
    {
        return new Advertiser(['id' => 1234567890, 'manager' => false, 'currency_code' => 'AUD',
            'status' => CustomerStatus::ENABLED, 'time_zone' => 'Australia/Sydney']);
    }

    private function readback(): Ads\GoogleAdsRow
    {
        $budget = self::ROOT.'campaignBudgets/33';

        return new Ads\GoogleAdsRow([
            'customer' => $this->advertiser(),
            'campaign' => new Campaign([
                'name' => 'Studio leads', 'resource_name' => self::ROOT.'campaigns/42', 'campaign_budget' => $budget,
                'start_date_time' => $this->input['start'].' 00:00:00', 'end_date_time' => $this->input['end'].' 23:59:59',
                'status' => $this->fault === 'enabled' ? CampaignStatus::ENABLED : CampaignStatus::PAUSED,
                'experiment_type' => CampaignExperimentType::BASE, 'advertising_channel_type' => AdvertisingChannelType::SEARCH,
                'bidding_strategy_type' => BiddingStrategyType::MANUAL_CPC,
            ]),
            'campaign_budget' => new CampaignBudget([
                'resource_name' => $budget, 'amount_micros' => $this->fault === 'budget' ? 50000000 : 49990000,
                'period' => BudgetPeriod::DAILY, 'type' => BudgetType::STANDARD,
                'explicitly_shared' => false, 'reference_count' => 1, 'status' => BudgetStatus::ENABLED,
            ]),
        ]);
    }

    private function response(): Ads\MutateGoogleAdsResponse
    {
        $results = [
            new Ads\MutateOperationResponse(['campaign_budget_result' => new Ads\MutateCampaignBudgetResult(['resource_name' => self::ROOT.'campaignBudgets/33'])]),
            new Ads\MutateOperationResponse(['campaign_result' => new Ads\MutateCampaignResult(['resource_name' => self::ROOT.'campaigns/42'])]),
            new Ads\MutateOperationResponse(['campaign_criterion_result' => new Ads\MutateCampaignCriterionResult(['resource_name' => self::ROOT.'campaignCriteria/42~2036'])]),
            new Ads\MutateOperationResponse(['ad_group_result' => new Ads\MutateAdGroupResult(['resource_name' => self::ROOT.'adGroups/57'])]),
            new Ads\MutateOperationResponse(['ad_group_criterion_result' => new Ads\MutateAdGroupCriterionResult(['resource_name' => self::ROOT.'adGroupCriteria/57~88'])]),
            new Ads\MutateOperationResponse(['ad_group_criterion_result' => new Ads\MutateAdGroupCriterionResult(['resource_name' => self::ROOT.'adGroupCriteria/57~89'])]),
            new Ads\MutateOperationResponse(['ad_group_ad_result' => new Ads\MutateAdGroupAdResult(['resource_name' => self::ROOT.'adGroupAds/57~99'])]),
        ];
        if ($this->fault === 'missing') {
            array_pop($results);
        }
        if ($this->fault === 'mislinked') {
            $results[6]->getAdGroupAdResult()->setResourceName(self::ROOT.'adGroupAds/56~99');
        }
        if ($this->fault === 'duplicate_child') {
            $results[5] = $results[4];
        }
        if ($this->fault === 'malformed_child') {
            $results[6]->getAdGroupAdResult()->setResourceName(self::ROOT.'adGroupAds/57~');
        }
        $result = new Ads\MutateGoogleAdsResponse(['mutate_operation_responses' => $results]);
        if ($this->fault === 'partial') {
            $result->setPartialFailureError(new Status(['code' => 3]));
        }

        return $result;
    }

    public function test_preview_is_read_only_then_validates_and_creates_exactly_one_paused_atomic_batch(): void
    {
        $plan = $this->launch->prepare($this->business, self::BINDING, $this->input);
        self::assertCount(0, $this->calls);
        self::assertStringContainsString('Australia (#2036)', $plan['preview']['Network and location']);
        self::assertStringContainsString('AUD 49.99', $plan['preview']['Average daily budget']);
        $checkpoints = [];
        $receipt = $this->launch->execute($this->business, self::BINDING, json_decode(json_encode($plan['payload']), true),
            function () use (&$checkpoints) {
                $checkpoints[] = count($this->calls);
            });
        self::assertSame([1], $checkpoints);
        self::assertSame(self::ROOT.'campaigns/42', $receipt['reference']);
        self::assertCount(2, $this->calls);
        [$dry, $write] = $this->calls;
        self::assertTrue($dry->getValidateOnly());
        self::assertFalse($write->getValidateOnly());
        self::assertFalse($write->getPartialFailure());
        self::assertSame('1234567890', $write->getCustomerId());
        self::assertSame($write->serializeToString(), (clone $dry)->setValidateOnly(false)->serializeToString());
        $operations = $write->getMutateOperations();
        self::assertCount(7, $operations);
        $budget = $operations[0]->getCampaignBudgetOperation()->getCreate();
        self::assertSame(49990000, $budget->getAmountMicros());
        self::assertFalse($budget->getExplicitlyShared());
        $campaign = $operations[1]->getCampaignOperation()->getCreate();
        self::assertSame(CampaignStatus::PAUSED, $campaign->getStatus());
        self::assertSame($budget->getResourceName(), $campaign->getCampaignBudget());
        self::assertTrue($campaign->getNetworkSettings()->getTargetGoogleSearch());
        self::assertFalse($campaign->getNetworkSettings()->getTargetSearchNetwork());
        self::assertFalse($campaign->getNetworkSettings()->getTargetContentNetwork());
        self::assertSame(PositiveGeoTargetType::PRESENCE, $campaign->getGeoTargetTypeSetting()->getPositiveGeoTargetType());
        self::assertSame('geoTargetConstants/2036', $operations[2]->getCampaignCriterionOperation()->getCreate()->getLocation()->getGeoTargetConstant());
        $group = $operations[3]->getAdGroupOperation()->getCreate();
        self::assertSame($campaign->getResourceName(), $group->getCampaign());
        self::assertSame(2500000, $group->getCpcBidMicros());
        foreach ([4 => 'book studio', 5 => 'studio hire'] as $position => $text) {
            $keyword = $operations[$position]->getAdGroupCriterionOperation()->getCreate();
            self::assertSame($group->getResourceName(), $keyword->getAdGroup());
            self::assertSame($text, $keyword->getKeyword()->getText());
            self::assertSame(KeywordMatchType::EXACT, $keyword->getKeyword()->getMatchType());
        }
        $ad = $operations[6]->getAdGroupAdOperation()->getCreate();
        self::assertSame($group->getResourceName(), $ad->getAdGroup());
        self::assertSame([$this->input['url']], iterator_to_array($ad->getAd()->getFinalUrls()));
        self::assertSame(ServedAssetFieldType::HEADLINE_1, $ad->getAd()->getResponsiveSearchAd()->getHeadlines()[0]->getPinnedField());
    }

    #[TestWith(['url', 'https://other.example.com/book'])]
    #[TestWith(['url', 'https://user@studio.example.com/book'])]
    #[TestWith(['url', 'http://studio.example.com/book'])]
    #[TestWith(['url', []])]
    #[TestWith(['daily_budget', '50.01'])]
    #[TestWith(['bid', '2.51'])]
    #[TestWith(['daily_budget', '1.00'])]
    #[TestWith(['keywords', "lead\nLead"])]
    #[TestWith(['headlines', "Only\nTwo"])]
    #[TestWith(['non_political', false])]
    #[TestWith(['name', "A'B"])]
    public function test_blocks_ineligible_inputs_before_validation(string $field, mixed $value): void
    {
        $this->expectException(ExecutionBlocked::class);
        $this->launch->prepare($this->business, self::BINDING, [$field => $value] + $this->input);
    }

    #[TestWith(['duplicate'])]
    #[TestWith(['geo'])]
    #[TestWith(['unlinked'])]
    #[TestWith(['manager'])]
    #[TestWith(['invalid'])]
    #[TestWith(['partial_validate'])]
    #[TestWith(['revoked'])]
    public function test_changes_and_rejected_validation_stop_before_any_write(string $fault): void
    {
        $plan = $this->launch->prepare($this->business, self::BINDING, $this->input);
        $this->fault = $fault;
        if ($fault === 'unlinked') {
            $this->business->google_ads_link_status = 'pending';
        } elseif ($fault === 'manager') {
            $this->business->google_ads_manager_customer_id = '8888888888';
        }
        try {
            $this->launch->execute($this->business, self::BINDING, $plan['payload'], static function () {
                throw new ExecutionBlocked('Revoked at the last check.');
            });
            self::fail('A stale, invalid or revoked launch must stop.');
        } catch (ExecutionBlocked $error) {
            self::assertStringNotContainsString('Sensitive', $error->getMessage());
            self::assertCount(in_array($fault, ['invalid', 'partial_validate', 'revoked'], true) ? 1 : 0, $this->calls);
            foreach ($this->calls as $call) {
                self::assertTrue($call->getValidateOnly());
            }
        }
    }

    #[TestWith(['timeout'])]
    #[TestWith(['partial'])]
    #[TestWith(['missing'])]
    #[TestWith(['mislinked'])]
    #[TestWith(['duplicate_child'])]
    #[TestWith(['malformed_child'])]
    #[TestWith(['enabled'])]
    #[TestWith(['budget'])]
    public function test_ambiguous_result_is_unconfirmed_and_never_retried(string $fault): void
    {
        $plan = $this->launch->prepare($this->business, self::BINDING, $this->input);
        $this->fault = $fault;
        try {
            $this->launch->execute($this->business, self::BINDING, $plan['payload'], static fn () => null);
            self::fail('A provider mismatch cannot return a verified receipt.');
        } catch (RuntimeException $error) {
            self::assertNotInstanceOf(ExecutionBlocked::class, $error);
            self::assertStringNotContainsString('Sensitive', $error->getMessage());
            self::assertCount(2, $this->calls);
        }
    }

    public function test_portal_requires_operator_binding_checks_all_copy_and_blocks_a_queued_launch_after_brand_rules_change(): void
    {
        config(['agent_work.enabled' => true]);
        $this->withoutVite();
        Mail::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['paid_media_manager']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $link = $this->business->only('website', 'currency_code', 'google_ads_customer_id', 'google_ads_manager_customer_id', 'google_ads_link_status', 'google_ads_customer_is_manager');
        $this->business->forceFill(['google_ads_customer_id' => null])->save();
        $business->refresh()->forceFill($link)->save();
        app(AgentTools::class)->grant($owner, $business, 'google_ads', '1234567890', 'Studio', []);
        $url = route('agents.execution.preview', $business);
        $request = ['channel' => 'google_search', 'input' => $this->input];
        $this->post($url, $request)->assertSessionHasErrors('preview');
        app(Destinations::class)->bind($business, 'google_search', self::BINDING);
        $plan = MarketingPlan::create([
            'customer_id' => $business->id, 'user_id' => $owner->id, 'revision' => 1,
            'status' => 'active', 'timezone' => 'Australia/Sydney', 'team' => [],
            'settings' => ['automation' => ['required_terms' => ['Studio hire']]]]);
        // A required phrase only in an optional headline is insufficient.
        $this->post($url, $request)->assertSessionHasErrors('preview');
        $plan->update(['settings' => ['automation' => ['blocked_terms' => ['Check availability']]]]);
        $this->post($url, $request)->assertSessionHasErrors('preview');
        self::assertFalse(MarketingExecution::forCustomer($business)->exists());
        $plan->update(['settings' => ['automation' => ['required_terms' => ['Book a studio']]]]);
        $this->post($url, $request)->assertSessionHasNoErrors();
        $action = MarketingExecution::forCustomer($business)->sole();
        $this->post(route('agents.execution.decide', [$business, $action]), ['decision' => 'approve', 'confirm' => true])->assertSessionHasNoErrors();
        self::assertSame('queued', $action->refresh()->status);
        $plan->update(['settings' => ['automation' => ['blocked_terms' => ['reserve']]]]);
        app(MarketingActions::class)->run($business->id, $action->id);
        self::assertSame('blocked', $action->refresh()->status);
        self::assertCount(0, $this->calls);
    }
}
