<?php

namespace Tests\Feature;

use App\Jobs\FetchGoogleAdsPerformanceData;
use App\Jobs\ProcessDailyAdSpendBilling;
use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\GoogleAdsPerformanceData;
use App\Models\Strategy;
use App\Services\AdSpendBillingService;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\GoogleAds\CommonServices\ReadDailyCampaignPerformance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdSpendSettlementTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;

    private AdSpendCredit $credit;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-05 08:00:00 UTC'));
        config(['services.facebook.system_user_token' => 'test-token']);
        $this->customer = Customer::factory()->create(['timezone' => 'UTC', 'google_ads_customer_id' => '1234567890', 'facebook_ads_account_id' => 'act_123']);
        $this->credit = AdSpendCredit::factory()->create(['customer_id' => $this->customer->id]);
        $this->campaign = Campaign::factory()->create([
            'customer_id' => $this->customer->id,
            'status' => 'active',
            'daily_budget' => 10,
            'google_ads_campaign_id' => '123',
        ]);
    }

    private function recordGoogleSpend(string $date, int $amount): void
    {
        $resources = GoogleCampaignResources::forCampaign($this->campaign);
        foreach ($resources as $index => $resource) {
            DB::table('google_campaign_spend_reports')->insert([
                'campaign_id' => $this->campaign->id, 'resource_name' => $resource, 'spend_date' => $date,
                'reported_at' => now(), 'cost_micros' => $index === 0 ? $amount * 1_000_000 : 0, 'impressions' => 100,
            ]);
            GoogleAdsPerformanceData::create([
                'campaign_id' => $this->campaign->id,
                'google_campaign_id' => basename($resource),
                'google_account_id' => $this->customer->cleanGoogleCustomerId(),
                'currency' => $this->customer->billingCurrency(),
                'date' => $date,
                'cost' => $index === 0 ? $amount : 0,
                'impressions' => 100,
                'clicks' => 1,
                'conversions' => 0,
            ]);
        }
    }

    private function runBilling(?AdSpendBillingService $billing = null): void
    {
        (new ProcessDailyAdSpendBilling)->handle($billing ?? app(AdSpendBillingService::class));
    }

    private function settlements(): array
    {
        return DB::table('ad_spend_billing_runs')->where('customer_id', $this->customer->id)
            ->orderBy('spend_date')->pluck('status', 'spend_date')->all();
    }

    public function test_repeated_declines_and_the_retry_cooldown_keep_every_subsequent_date_pending(): void
    {
        $billing = new class extends AdSpendBillingService
        {
            public array $attempts = [];

            public function processBillingForDate(Customer $customer, string $spendDate): array
            {
                $this->attempts[] = $spendDate;
                if (count($this->attempts) <= 2) {
                    return ['success' => false, 'action_taken' => 'Entered payment failure flow'];
                }

                return parent::processBillingForDate($customer, $spendDate);
            }
        };
        $this->recordGoogleSpend('2026-10-05', 12);
        $this->recordGoogleSpend('2026-10-06', 8);
        $this->recordGoogleSpend('2026-10-07', 2);
        $this->travel(1)->day();
        $this->runBilling($billing);

        // The account's midnight fell within the 20-hour retry cooldown.
        $this->travel(17)->hours();
        $this->runBilling($billing);
        $this->assertSame(['2026-10-05' => 'awaiting_payment', '2026-10-06' => 'pending'], $this->settlements());
        $this->travel(7)->hours();
        $this->runBilling($billing);
        $this->assertSame(['2026-10-05', '2026-10-05'], $billing->attempts);

        $this->travel(1)->day();
        $this->runBilling($billing);
        $this->runBilling($billing);
        $this->assertSame(['2026-10-05', '2026-10-05', '2026-10-05', '2026-10-06', '2026-10-07'], $billing->attempts);
        $this->assertSame('328.00', $this->credit->fresh()->current_balance);
        $this->assertSame(3, $this->credit->transactions()->count());
    }

    public function test_a_missed_run_and_an_interior_gap_are_filled_without_replaying_covered_spend(): void
    {
        $this->customer->update(['timezone' => 'Australia/Sydney']);
        $this->recordGoogleSpend('2026-10-06', 12);
        $this->recordGoogleSpend('2026-10-08', 8);
        $this->credit->deduct(5, 'Partial payment', '2026-10-06');
        foreach (['2026-10-05', '2026-10-07'] as $date) {
            DB::table('ad_spend_billing_runs')->insert([
                'customer_id' => $this->customer->id, 'billing_date' => $date, 'spend_date' => $date,
                'status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->travelTo(Carbon::parse('2026-10-08 21:00:00 UTC'));
        $this->runBilling();
        $this->runBilling();
        $this->assertSame([
            '2026-10-05' => 'completed', '2026-10-06' => 'completed',
            '2026-10-07' => 'completed', '2026-10-08' => 'completed',
        ], $this->settlements());
        $this->assertSame('330.00', $this->credit->fresh()->current_balance);
        $this->assertSame(3, $this->credit->transactions()->count());
    }

    public function test_an_unclaimed_pending_date_remains_eligible_after_the_campaign_pauses(): void
    {
        $this->campaign->update(['status' => 'paused', 'platform_status' => 'PAUSED']);
        $this->recordGoogleSpend('2026-10-05', 10);
        DB::table('ad_spend_billing_runs')->insert([
            'customer_id' => $this->customer->id, 'billing_date' => '2026-10-05', 'spend_date' => '2026-10-05',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame(['2026-10-05' => 'completed'], $this->settlements());
        $this->assertSame('340.00', $this->credit->fresh()->current_balance);
    }

    public function test_legacy_run_dates_do_not_trigger_retroactive_billing(): void
    {
        $this->recordGoogleSpend('2026-10-05', 0);
        DB::table('ad_spend_billing_runs')->insert([
            'customer_id' => $this->customer->id, 'billing_date' => '2025-01-01', 'status' => 'legacy',
        ]);
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame(['2026-10-05', null], DB::table('ad_spend_billing_runs')
            ->where('customer_id', $this->customer->id)->orderBy('spend_date')->pluck('spend_date')->all());
    }

    public function test_self_funded_customers_with_old_credit_are_not_charged(): void
    {
        $this->customer->update(['google_ads_link_status' => 'active']);
        $this->recordGoogleSpend('2026-10-05', 12);
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame([], $this->settlements());
        $this->assertSame(0, $this->credit->transactions()->count());
    }

    public function test_strategy_only_google_ids_include_the_campaign_spend_once(): void
    {
        $this->campaign->update(['google_ads_campaign_id' => null]);
        foreach (['111', '222'] as $googleId) {
            Strategy::factory()->create([
                'campaign_id' => $this->campaign->id, 'platform' => 'Google Ads', 'google_ads_campaign_id' => $googleId,
            ]);
        }
        $this->recordGoogleSpend('2026-10-05', 15);
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame('335.00', $this->credit->fresh()->current_balance);
    }

    public function test_google_rounds_only_after_adding_all_managed_placement_costs(): void
    {
        Strategy::factory()->for($this->campaign)->create(['platform' => 'Google Ads', 'google_ads_campaign_id' => '789']);
        $this->recordGoogleSpend('2026-10-05', 0);
        DB::table('google_campaign_spend_reports')->where('campaign_id', $this->campaign->id)->update(['cost_micros' => 4_000]);
        $this->travel(1)->day();
        $this->runBilling();
        $this->runBilling();
        $this->assertSame('349.99', $this->credit->fresh()->current_balance);
        $this->assertSame(1, $this->credit->transactions()->count());
    }

    public function test_self_funded_google_does_not_exempt_managed_meta_spend(): void
    {
        $this->customer->update(['google_ads_link_status' => 'active']);
        $this->campaign->update(['facebook_ads_campaign_id' => '456']);
        $this->recordGoogleSpend('2026-10-05', 12);
        Http::fake(['graph.facebook.com/*/456/insights*' => Http::response(['data' => [['spend' => '2.55']]])]);
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame('347.45', $this->credit->fresh()->current_balance);
        $this->assertSame(['2026-10-05' => 'completed'], $this->settlements());
    }

    public function test_a_missing_report_is_retried_for_the_exact_date_and_an_empty_closed_report_is_valid(): void
    {
        $this->travel(1)->day();
        try {
            $this->runBilling();
            $this->fail('No Google report was available.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('require retry', $e->getMessage());
        }
        $this->assertSame(['2026-10-05' => 'failed'], $this->settlements());
        $this->assertSame(0, $this->credit->transactions()->count());
        Queue::assertPushed(FetchGoogleAdsPerformanceData::class, fn ($job) => $job->spendDate === '2026-10-05');
        $reader = $this->createMock(ReadDailyCampaignPerformance::class);
        $reader->expects($this->once())->method('rows')
            ->with('1234567890', ['customers/1234567890/campaigns/123'], 0, '2026-10-05')->willReturn([]);
        $this->app->bind(ReadDailyCampaignPerformance::class, fn () => $reader);
        (new FetchGoogleAdsPerformanceData($this->campaign, '2026-10-05'))->handle();
        $this->runBilling();
        $this->assertSame(['2026-10-05' => 'completed'], $this->settlements());
        $this->assertSame(0, $this->credit->transactions()->count());
    }

    public function test_a_new_placement_invalidates_an_earlier_single_campaign_report(): void
    {
        $this->recordGoogleSpend('2026-10-05', 10);
        Strategy::factory()->for($this->campaign)->create(['platform' => 'Google Ads', 'google_ads_campaign_id' => '789']);
        $this->travel(1)->day();
        $result = app(AdSpendBillingService::class)->processDailyBilling($this->customer);
        $this->assertFalse($result['success']);
        $this->assertSame(0, $this->credit->transactions()->count());
        Queue::assertPushed(FetchGoogleAdsPerformanceData::class);
    }

    public static function unavailableInsights(): array
    {
        return [
            'provider failure' => [500, ['error' => ['message' => 'Unavailable']]],
            'invalid envelope' => [200, ['unexpected' => []]],
            'incomplete page' => [200, ['data' => [], 'paging' => ['next' => 'next-page']]],
            'embedded error' => [200, ['data' => [], 'error' => ['message' => 'Unavailable']]],
            'invalid data' => [200, ['data' => null]],
            'missing spend' => [200, ['data' => [['clicks' => 4]]]],
            'invalid amount' => [200, ['data' => [['spend' => 'unknown']]]],
            'unexpected date' => [200, ['data' => [['date_start' => '2026-10-03', 'spend' => '15']]]],
            'ambiguous total' => [200, ['data' => [['spend' => '15'], ['spend' => '10']]]],
        ];
    }

    #[DataProvider('unavailableInsights')]
    public function test_a_failed_meta_read_cannot_settle_a_partial_total_and_retries_once(int $status, array $body): void
    {
        $this->campaign->update(['facebook_ads_campaign_id' => '456']);
        $this->recordGoogleSpend('2026-10-05', 12);
        $this->travel(1)->day();
        Http::fake(['graph.facebook.com/*/456/insights*' => Http::sequence()
            ->push($body, $status)
            ->push(['data' => [['spend' => '2.55']]])]);

        try {
            $this->runBilling();
            $this->fail('Failed Insights reads must be retried.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('require retry', $e->getMessage());
        }
        $this->assertSame(['2026-10-05' => 'failed'], $this->settlements());
        $this->assertSame(0, $this->credit->transactions()->count());
        $this->runBilling();
        $this->runBilling();
        Http::assertSentCount(2);
        $this->assertSame(['2026-10-05' => 'completed'], $this->settlements());
        $this->assertSame('335.45', $this->credit->fresh()->current_balance);
        $this->assertSame(1, $this->credit->transactions()->count());
    }

    public function test_a_valid_empty_meta_response_or_explicit_zero_settles_without_a_deduction(): void
    {
        $this->campaign->update(['facebook_ads_campaign_id' => '456', 'google_ads_campaign_id' => null]);
        Http::fake(['graph.facebook.com/*/456/insights*' => Http::sequence()
            ->push(['data' => []])
            ->push(['data' => [['spend' => '0.00']]])]);
        $this->travel(1)->day();
        $this->runBilling();
        $this->travel(1)->day();
        $this->runBilling();
        $this->assertSame(['2026-10-05' => 'completed', '2026-10-06' => 'completed'], $this->settlements());
        $this->assertSame(0, $this->credit->transactions()->count());
        Http::assertSentCount(2);
    }
}
