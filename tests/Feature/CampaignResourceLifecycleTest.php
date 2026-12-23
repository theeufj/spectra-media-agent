<?php

namespace Tests\Feature;

use App\Enums\CampaignStatus;
use App\Jobs\CheckGoogleCampaignSpendSafety;
use App\Jobs\FetchGoogleAdsPerformanceData;
use App\Jobs\MonitorCampaignStatus;
use App\Jobs\ReconcileAdSpend;
use App\Jobs\RecordSiteConversion;
use App\Jobs\Scheduled\DispatchCampaignSpendSafetyChecks;
use App\Jobs\Scheduled\FetchPlatformPerformanceData;
use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\User;
use App\Notifications\AdSpendReconciliationAlert;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\Campaigns\GoogleCampaignSpendSafety;
use App\Services\Campaigns\SettleDeployedCampaign;
use App\Services\Customers\DeactivateCustomerService;
use App\Services\Deployment\CampaignLaunchIntent;
use App\Services\GoogleAds\CommonServices\GetCampaignPerformance;
use App\Services\GoogleAds\CommonServices\GetCampaignSpendSafety;
use App\Services\GoogleAds\CommonServices\GetCampaignStatus;
use App\Services\GoogleAds\CommonServices\ReadDailyCampaignPerformance;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use App\Services\GoogleAds\RecommendationGenerationService;
use App\Services\LinkedInAds\CampaignService as LinkedInCampaign;
use App\Services\MicrosoftAds\CampaignService as MicrosoftCampaign;
use Google\Ads\GoogleAds\V26\Common\Metrics;
use Google\Ads\GoogleAds\V26\Common\Segments;
use Google\Ads\GoogleAds\V26\Enums\CampaignPrimaryStatusEnum\CampaignPrimaryStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus as GoogleStatus;
use Google\Ads\GoogleAds\V26\Resources\Campaign as GoogleCampaign;
use Google\Ads\GoogleAds\V26\Resources\Customer as GoogleCustomer;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Google\ApiCore\PagedListResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\LegacyTestCase;

class CampaignResourceLifecycleTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const FIRST = 'customers/1234567890/campaigns/100';

    private const SECOND = 'customers/1234567890/campaigns/200';

    private function twoGooglePlacements(): Campaign
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => '123-456-7890']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'google_ads_campaign_id' => self::FIRST,
            'status' => 'active', 'platform_status' => 'ENABLED']);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Google Ads', 'google_ads_campaign_id' => '100',
            'deployment_status' => 'active', 'daily_budget' => '20.00']);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Google Ads', 'google_ads_campaign_id' => self::SECOND,
            'deployment_status' => 'active', 'daily_budget' => '30.00']);

        return $campaign;
    }

    public function test_google_shutdown_deduplicates_ids_and_checks_each_pause_even_after_a_rejection(): void
    {
        $campaign = $this->twoGooglePlacements();
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $reader = $this->createMock(GetCampaignStatus::class);
        $writes = [];
        $writer->expects($this->exactly(2))->method('pause')->willReturnCallback(function ($account, $id) use (&$writes) {
            $writes[] = [$account, $id];

            return ['success' => $id !== self::FIRST];
        });
        $reader->expects($this->once())->method('__invoke')->with('1234567890', self::SECOND)->willReturn(['status' => GoogleStatus::PAUSED]);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);

        $result = app(DeactivateCustomerService::class)->pauseAllCampaigns($campaign->customer);
        $this->assertSame([['1234567890', self::FIRST], ['1234567890', self::SECOND]], $writes);
        $this->assertSame(1, $result['failed']);
        $this->assertSame(0, $result['paused']);
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
    }

    public function test_a_mismatched_account_never_receives_a_write_and_blocks_a_clean_shutdown(): void
    {
        $campaign = $this->twoGooglePlacements();
        $campaign->strategies()->orderByDesc('id')->firstOrFail()->forceFill(['google_ads_campaign_id' => 'customers/888/campaigns/200'])->save();
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $writer->expects($this->once())->method('pause')->with('1234567890', self::FIRST)->willReturn(['success' => true]);
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->method('__invoke')->willReturn(['status' => GoogleStatus::PAUSED]);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);

        $this->assertSame(1, app(DeactivateCustomerService::class)->pauseAllCampaigns($campaign->customer)['failed']);
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
        $this->expectException(\RuntimeException::class);
        GoogleCampaignResources::forCampaign($campaign);
    }

    public function test_a_relinked_account_cannot_reuse_campaign_ids_from_the_old_launch(): void
    {
        $campaign = $this->twoGooglePlacements();
        $campaign->customer->forceFill(['facebook_ads_account_id' => 'act_222'])->save();
        $campaign->update(['facebook_ads_campaign_id' => '901']);
        $campaign->strategies()->orderBy('id')->firstOrFail()->forceFill([
            'launch_intent' => ['accounts' => ['google_ads_customer_id' => '1111111111']],
        ])->save();
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Facebook Ads', 'facebook_campaign_id' => '901',
            'launch_intent' => ['staged_accounts' => ['facebook_ads_account_id' => 'act_111']]]);

        $result = app(DeactivateCustomerService::class)->targets($campaign->customer, $campaign);

        $this->assertSame([self::SECOND], $result['targets']['google']);
        $this->assertSame([], $result['targets']['facebook']);
        $this->assertCount(2, $result['errors']);
    }

    public function test_setup_only_handover_requires_a_confirmed_pause_for_every_resource(): void
    {
        $campaign = $this->twoGooglePlacements();
        $campaign->customer->forceFill(['service_type' => 'setup_only'])->save();
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $writer->expects($this->exactly(4))->method('pause')->willReturn(['success' => true]);
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->expects($this->exactly(4))->method('__invoke')->willReturn(['status' => GoogleStatus::PAUSED], null,
            ['status' => GoogleStatus::PAUSED], ['status' => GoogleStatus::PAUSED]);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);

        app(SettleDeployedCampaign::class)->settle($campaign->fresh());
        $this->assertSame('UNKNOWN', $campaign->fresh()->platform_status);
        $this->assertSame('setup_only_pause_unverified', $campaign->fresh()->spend_safety_hold['reason']);

        app(SettleDeployedCampaign::class)->settle($campaign->fresh());
        $this->assertSame('PAUSED', $campaign->fresh()->platform_status);
        $this->assertNull($campaign->fresh()->spend_safety_hold);
    }

    public function test_a_rejected_meta_pause_blocks_admin_deletion(): void
    {
        config(['services.facebook.system_user_token' => 'fake-system-token']);
        EnabledPlatform::updateOrCreate(['slug' => 'facebook'], ['name' => 'Facebook', 'is_enabled' => true]);
        Http::fake(['graph.facebook.com/*/900' => Http::response(['success' => false])]);
        $customer = Customer::factory()->create(['facebook_ads_account_id' => '111']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'facebook_ads_campaign_id' => '900', 'status' => 'active']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));

        $this->actingAs($admin)->delete(route('admin.customers.delete', $customer), ['confirm_name' => $customer->name])
            ->assertSessionHas('flash.type', 'error');

        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['status'] === 'PAUSED');
        $this->assertNotSoftDeleted($customer);
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
    }

    public function test_a_refused_microsoft_pause_and_missing_linkedin_readback_are_both_reported(): void
    {
        $customer = Customer::factory()->create(['microsoft_ads_account_id' => '111', 'linkedin_ads_account_id' => '222']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'microsoft_ads_campaign_id' => '900',
            'linkedin_campaign_id' => '901', 'status' => 'active']);
        $microsoft = $this->createMock(MicrosoftCampaign::class);
        $microsoft->expects($this->once())->method('updateStatus')->with('900', 'Paused')->willReturn(false);
        $linkedIn = $this->createMock(LinkedInCampaign::class);
        $linkedIn->expects($this->once())->method('updateStatus')->with('901', 'PAUSED')->willReturn(['success' => true]);
        $linkedIn->expects($this->once())->method('getCampaign')->willReturn(null);
        $this->app->bind(MicrosoftCampaign::class, fn () => $microsoft);
        $this->app->bind(LinkedInCampaign::class, fn () => $linkedIn);

        $result = app(DeactivateCustomerService::class)->pauseAllCampaigns($customer);

        $this->assertStringContainsString('microsoft', $result['errors'][0]);
        $this->assertStringContainsString('linkedin', $result['errors'][0]);
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
    }

    public function test_a_legacy_id_on_a_failed_strategy_still_requires_monitoring_and_reporting(): void
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => '123-456-7890']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Google Ads',
            'deployment_status' => 'failed', 'execution_result' => ['platform_ids' => ['campaign_id' => '100']]]);
        EnabledPlatform::updateOrCreate(['slug' => 'google'], ['name' => 'Google', 'is_enabled' => true]);

        $this->assertTrue(Campaign::withDeployedPlatforms()->whereKey($campaign)->exists());
        $this->assertSame([self::FIRST], GoogleCampaignResources::forCampaign($campaign));
        (new FetchPlatformPerformanceData)->handle();
        Queue::assertPushed(FetchGoogleAdsPerformanceData::class);
    }

    public function test_strategy_only_campaigns_are_scheduled_and_daily_metrics_are_summed_before_rounding(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 12));
        $campaign = $this->twoGooglePlacements();
        $campaign->update(['google_ads_campaign_id' => null]);
        EnabledPlatform::updateOrCreate(['slug' => 'google'], ['name' => 'Google', 'is_enabled' => true]);
        (new FetchPlatformPerformanceData)->handle();
        Queue::assertPushed(FetchGoogleAdsPerformanceData::class);
        $row = static fn (int $id, int $cost, int $clicks) => new GoogleAdsRow([
            'customer' => new GoogleCustomer(['id' => 1234567890, 'currency_code' => 'AUD']),
            'campaign' => new GoogleCampaign(['id' => $id]),
            'segments' => new Segments(['date' => '2026-10-10']),
            'metrics' => new Metrics(['impressions' => 100, 'clicks' => $clicks, 'cost_micros' => $cost, 'conversions' => 1.5]),
        ]);
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->expects($this->exactly(4))->method('rows')->with('1234567890', $this->anything(), $this->anything())
            ->willReturnCallback(fn ($account, $resources) => match ($resources) {
                [self::FIRST] => [$row(100, 6_004_000, 1)],
                [self::SECOND] => [$row(200, 9_004_000, 5)],
                default => $this->fail('A routine import must read only its assigned placement.'),
            });
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        $recommendations = $this->createMock(RecommendationGenerationService::class);
        $recommendations->expects($this->exactly(4))->method('__invoke')->willReturnCallback(function (array $rows, array $config) {
            $this->assertSame($config['campaignId'] === self::FIRST ? '6.004000' : '9.004000', $rows[0]['cost']);

            return [];
        });
        $this->app->instance(RecommendationGenerationService::class, $recommendations);

        (new FetchGoogleAdsPerformanceData($campaign))->handle();
        Queue::assertPushed(FetchGoogleAdsPerformanceData::class, 3);
        foreach (['100', '200'] as $id) {
            (new FetchGoogleAdsPerformanceData($campaign, resourceId: $id))->handle();
            (new FetchGoogleAdsPerformanceData($campaign, resourceId: $id))->handle();
        }

        $this->assertSame([self::FIRST => 6_004_000, self::SECOND => 9_004_000],
            DB::table('google_campaign_spend_reports')->where('campaign_id', $campaign->id)
                ->where('spend_date', '2026-10-10')->orderBy('resource_name')->pluck('cost_micros', 'resource_name')->all());
        $day = $campaign->googleAdsPerformanceData()->orderBy('google_campaign_id')->get();
        $this->assertSame(['100', '200'], $day->pluck('google_campaign_id')->all());
        $this->assertSame($campaign->strategies()->orderBy('id')->pluck('id')->all(), $day->pluck('strategy_id')->all());
        $this->assertSame(['1234567890'], $day->pluck('google_account_id')->unique()->values()->all());
        $this->assertSame(['AUD'], $day->pluck('currency')->unique()->values()->all());
        $this->assertSame(200, $day->sum('impressions'));
        $this->assertSame(6, $day->sum('clicks'));
        $this->assertSame([1.0, 5.0], $day->pluck('ctr')->all());
        $this->assertSame(3.0, $day->sum('conversions'));
    }

    public function test_weekly_reconciliation_detects_an_entirely_missing_local_report_without_debiting(): void
    {
        Notification::fake();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $campaign = $this->twoGooglePlacements();
        $credit = AdSpendCredit::factory()->create(['customer_id' => $campaign->customer_id]);
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->expects($this->once())->method('windowMicros')->with('1234567890', [self::FIRST, self::SECOND],
            now()->subDays(8)->toDateString(), now()->subDays(2)->toDateString())->willReturn(72_000_000);
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        (new ReconcileAdSpend)->handle();
        Notification::assertSentTo($admin, AdSpendReconciliationAlert::class, function ($notification) use ($admin) {
            return str_contains(implode(' ', $notification->toMail($admin)->introLines), '72.00');
        });
        $this->assertSame(0, $credit->transactions()->count());
    }

    public function test_a_complete_empty_report_corrects_a_stale_provisional_day(): void
    {
        $campaign = $this->twoGooglePlacements();
        $date = now()->subDays(3)->toDateString();
        $campaign->googleAdsPerformanceData()->create(['google_campaign_id' => '100', 'google_account_id' => '1234567890', 'currency' => 'AUD', 'date' => $date, 'cost' => 5, 'impressions' => 100, 'clicks' => 1, 'conversions' => 0]);
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->method('rows')->willReturn([]);
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        (new FetchGoogleAdsPerformanceData($campaign, $date))->handle();
        $this->assertSame(0.0, $campaign->googleAdsPerformanceData()->sole()->cost);
        $this->assertSame(2, DB::table('google_campaign_spend_reports')->where('campaign_id', $campaign->id)->where('cost_micros', 0)->count());
    }

    public function test_a_foreign_account_response_cannot_confirm_a_day_of_spend(): void
    {
        $campaign = $this->twoGooglePlacements();
        $date = now()->subDays(3)->toDateString();
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->method('rows')->willReturn([new GoogleAdsRow([
            'customer' => new GoogleCustomer(['id' => 1111111111, 'currency_code' => 'AUD']),
            'campaign' => new GoogleCampaign(['id' => 100]),
            'segments' => new Segments(['date' => $date]),
            'metrics' => new Metrics(['cost_micros' => 3_000_000]),
        ])]);
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        try {
            (new FetchGoogleAdsPerformanceData($campaign, $date))->handle();
            $this->fail('A mismatched account must not produce a report.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('requested account', $e->getMessage());
        }
        $this->assertDatabaseMissing('google_campaign_spend_reports', ['campaign_id' => $campaign->id]);
        $this->assertSame(0, $campaign->googleAdsPerformanceData()->count());
    }

    public function test_a_late_google_page_failure_cannot_publish_a_partial_day(): void
    {
        $campaign = $this->twoGooglePlacements();
        $date = now()->subDays(3)->toDateString();
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->method('rows')->willReturnCallback(static function () use ($date) {
            yield new GoogleAdsRow([
                'customer' => new GoogleCustomer(['id' => 1234567890, 'currency_code' => 'AUD']),
                'campaign' => new GoogleCampaign(['id' => 100]),
                'segments' => new Segments(['date' => $date]),
                'metrics' => new Metrics(['impressions' => 100, 'cost_micros' => 5_000_000]),
            ]);
            throw new \RuntimeException('second page unavailable');
        });
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        try {
            (new FetchGoogleAdsPerformanceData($campaign, $date))->handle();
            $this->fail('A partial page must be retried.');
        } catch (\RuntimeException $e) {
            $this->assertSame('second page unavailable', $e->getMessage());
        }
        $this->assertSame(0, $campaign->googleAdsPerformanceData()->count());
        $this->assertDatabaseMissing('google_campaign_spend_reports', ['campaign_id' => $campaign->id]);
    }

    public function test_google_reports_read_both_placements_and_weight_rates_by_counts(): void
    {
        $campaign = $this->twoGooglePlacements();
        $rows = $this->createMock(PagedListResponse::class);
        $rows->method('getIterator')->willReturnCallback(static function (): \Generator {
            yield new GoogleAdsRow(['metrics' => new Metrics(['impressions' => 50, 'clicks' => 5, 'cost_micros' => 4_000_000, 'conversions' => 1])]);
            yield new GoogleAdsRow(['metrics' => new Metrics(['impressions' => 150, 'clicks' => 3, 'cost_micros' => 8_000_000, 'conversions' => 2])]);
        });
        $reader = new class($campaign->customer, $rows) extends GetCampaignPerformance
        {
            public string $query;

            public function __construct(Customer $customer, private PagedListResponse $rows)
            {
                $this->customer = $customer;
            }

            protected function ensureClient(): void {}

            protected function searchQuery(string $customerId, string $query): PagedListResponse
            {
                $this->query = $query;

                return $this->rows;
            }
        };
        $metrics = $reader->forCampaign($campaign, '2026-11-03', '2026-11-09');
        $this->assertStringContainsString("campaign.id IN (100,200) AND segments.date BETWEEN '2026-11-03' AND '2026-11-09'", $reader->query);
        $this->assertSame(12_000_000, $metrics['cost_micros']);
        $this->assertSame(0.04, $metrics['ctr']);
        $this->assertEquals(1_500_000, $metrics['average_cpc']);
        $this->assertEquals(4_000_000, $metrics['cost_per_conversion']);
    }

    public function test_spend_safety_counts_each_placement_once_and_schedules_strategy_only_campaigns(): void
    {
        config(['optimization.campaign_spend_safety.zero_conversion_spend_micros' => 50_000_000]);
        $campaign = $this->twoGooglePlacements();
        $safety = $this->createMock(GetCampaignSpendSafety::class);
        $reads = [];
        $safety->expects($this->exactly(4))->method('forCampaign')->willReturnCallback(function ($placement) use (&$reads) {
            $reads[] = $placement->googleAdsResourceName();

            return ['status' => GoogleStatus::ENABLED, 'cost_micros' => 30_000_000, 'window_matured_cost_micros' => 30_000_000,
                'window_conversions' => count($reads) === 2 ? 1 : 0];
        });
        $this->app->bind(GetCampaignSpendSafety::class, fn () => $safety);
        $service = app(GoogleCampaignSpendSafety::class);
        $this->assertSame(['action' => 'observed', 'cost_micros' => 60_000_000], $service->check($campaign));
        $this->assertSame(self::FIRST, $campaign->fresh()->google_ads_campaign_id);
        $campaign->update(['google_ads_campaign_id' => null]);
        (new DispatchCampaignSpendSafetyChecks)->handle();
        Queue::assertPushed(CheckGoogleCampaignSpendSafety::class, fn ($job) => $job->campaignId === $campaign->id);
        $this->expectTwoVerifiedPauses();
        $this->assertSame('no_conversions_after_matured_spend', $service->check($campaign->fresh())['reason']);
        $this->assertSame([self::FIRST, self::SECOND, self::FIRST, self::SECOND], $reads);
        $this->assertNull($campaign->fresh()->google_ads_campaign_id);
    }

    public function test_a_trial_cannot_cover_new_placements_and_stops_before_reading_an_invalid_baseline(): void
    {
        $campaign = $this->twoGooglePlacements();
        $service = app(GoogleCampaignSpendSafety::class);
        $safety = $this->createMock(GetCampaignSpendSafety::class);
        $safety->expects($this->never())->method('forCampaign');
        $this->app->bind(GetCampaignSpendSafety::class, fn () => $safety);
        try {
            $service->configureBoundedTrial($campaign, 100, 100, 100, 100, 'operator');
            $this->fail('Cannot approve a combined trial.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('exactly one', $error->getMessage());
        }
        $campaign->update(['spend_guardrails' => ['enabled' => true, 'campaign_resource' => self::FIRST]]);
        $this->expectTwoVerifiedPauses();
        $this->assertSame('trial_targets_changed', $service->check($campaign)['reason']);
        $this->assertNotEmpty($campaign->fresh()->spend_safety_hold['verified_at']);
        $this->expectExceptionMessage('exactly one');
        $service->releaseForApprovedRestart($campaign, 'operator');
    }

    private function expectTwoVerifiedPauses(): void
    {
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $writer->expects($this->exactly(2))->method('pause')->willReturn(['success' => true]);
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->expects($this->exactly(2))->method('__invoke')->willReturn(['status' => GoogleStatus::PAUSED]);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);
    }

    public function test_a_spend_safety_stop_covers_siblings_even_when_the_primary_is_already_paused(): void
    {
        $campaign = $this->twoGooglePlacements();
        $campaign->update(['spend_safety_hold' => ['reason' => 'manual_pause']]);
        $safety = $this->createMock(GetCampaignSpendSafety::class);
        $safety->method('forCampaign')->willReturn(['status' => GoogleStatus::PAUSED, 'window_matured_cost_micros' => 40_000_000]);
        $this->app->bind(GetCampaignSpendSafety::class, fn () => $safety);
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $writer->expects($this->exactly(2))->method('pause')->willReturn(['success' => true]);
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->expects($this->exactly(2))->method('__invoke')->willReturn(['status' => GoogleStatus::PAUSED]);
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);

        $this->assertSame('paused', app(GoogleCampaignSpendSafety::class)->check($campaign)['action']);
        $this->assertSame([self::FIRST, self::SECOND], $campaign->fresh()->spend_safety_hold['verified_targets']['google']);
        $this->assertSame('held', app(GoogleCampaignSpendSafety::class)->check($campaign)['action']);
    }

    public function test_a_paused_primary_cannot_hide_an_enabled_secondary_google_campaign(): void
    {
        $campaign = $this->twoGooglePlacements();
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->expects($this->exactly(2))->method('__invoke')->willReturnCallback(fn ($account, $id) => $id === self::FIRST
            ? ['status' => GoogleStatus::PAUSED, 'primary_status' => CampaignPrimaryStatus::PAUSED]
            : ['status' => GoogleStatus::ENABLED, 'primary_status' => CampaignPrimaryStatus::ELIGIBLE]);

        (new MonitorCampaignStatus)->handle($reader);

        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
        $this->assertSame('ENABLED', $campaign->fresh()->platform_status);
        $this->assertSame('ELIGIBLE', $campaign->fresh()->primary_status);
        $placements = $campaign->fresh()->placement_statuses;
        $this->assertNotEmpty($placements['checked_at']);
        $this->assertSame('PAUSED', $placements['google'][self::FIRST]['platform_status']);
        $this->assertSame('ENABLED', $placements['google'][self::SECOND]['platform_status']);
    }

    public function test_a_missing_read_replaces_old_delivery_evidence_without_declaring_a_pause(): void
    {
        $campaign = $this->twoGooglePlacements();
        $campaign->forceFill(['placement_statuses' => [
            'checked_at' => now()->subDay()->toIso8601String(),
            'google' => [self::SECOND => ['platform_status' => 'ENABLED']],
        ]])->save();
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->expects($this->exactly(2))->method('__invoke')->willReturn(
            ['status' => GoogleStatus::PAUSED, 'primary_status' => CampaignPrimaryStatus::PAUSED],
            null
        );

        (new MonitorCampaignStatus)->handle($reader);

        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
        $this->assertSame('UNKNOWN', $campaign->fresh()->platform_status);
        $this->assertSame('UNKNOWN', $campaign->fresh()->placement_statuses['google'][self::SECOND]['platform_status']);
    }

    public function test_a_pause_requested_while_a_build_was_in_flight_wins_over_settlement(): void
    {
        $campaign = Campaign::factory()->create(['status' => 'draft']);
        $campaign->fresh()->update(['status' => 'paused', 'platform_status' => 'PAUSED']);
        $this->assertFalse(app(SettleDeployedCampaign::class)->settle($campaign));
        $this->assertSame(CampaignStatus::Paused, $campaign->fresh()->status);
        Queue::assertNotPushed(RecordSiteConversion::class);
    }

    public function test_monitor_does_not_cancel_a_staged_linkedin_launch_or_send_a_live_conversion_before_readback(): void
    {
        config(['campaigns.testing_mode_default' => false]);
        Setting::where('key', 'campaign_testing_mode')->delete();
        $customer = Customer::factory()->create(['linkedin_ads_account_id' => '777', 'service_type' => 'managed']);
        AdSpendCredit::factory()->create(['customer_id' => $customer->id]);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'linkedin_campaign_id' => '800']);
        $strategy = Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'LinkedIn Ads', 'deployment_status' => 'verified']);
        $strategy->forceFill(['launch_intent' => ['id' => 'launch']])->save();
        $this->mock(CampaignLaunchIntent::class)->shouldReceive('canPublish')->andReturn(true);
        $linkedIn = $this->createMock(LinkedInCampaign::class);
        $linkedIn->expects($this->exactly(2))->method('getCampaign')->with('800')->willReturn(['status' => 'PAUSED'], ['status' => 'ACTIVE']);
        $linkedIn->expects($this->once())->method('updateStatus')->with('800', 'ACTIVE')->willReturn(['success' => true]);
        $this->app->bind(LinkedInCampaign::class, fn () => $linkedIn);

        app(SettleDeployedCampaign::class)->settle($campaign->fresh());
        $this->travel(4)->minutes();
        (new MonitorCampaignStatus)->handle($this->createMock(GetCampaignStatus::class));
        $this->assertSame(CampaignStatus::Active, $campaign->fresh()->status);
        $this->assertSame('PAUSED', $campaign->fresh()->platform_status);
        $this->assertSame('PAUSED', $campaign->fresh()->placement_statuses['linkedin']['800']['platform_status']);
        Queue::assertNotPushed(RecordSiteConversion::class);

        $this->travel(15)->minutes();
        $this->artisan('campaigns:activate')->assertSuccessful();
        $this->assertSame('active', $strategy->fresh()->deployment_status);
        Queue::assertPushed(RecordSiteConversion::class, 1);
    }
}
