<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Customer;
use App\Services\Billing\BillablePerformance;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class BillablePerformanceGoogleHistoryTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_resource_import_only_replaces_the_matching_billable_campaign_day_in_reports(): void
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => '123-456-7890', 'currency_code' => 'AUD',
            'service_type' => 'managed', 'google_ads_link_status' => 'managed']);
        $campaign = Campaign::factory()->for($customer)->create(['google_ads_campaign_id' => '101']);
        $other = Campaign::factory()->for($customer)->create(['google_ads_campaign_id' => '102']);
        $metrics = ['impressions' => 10, 'clicks' => 1, 'conversions' => 0];
        $day = ['date' => '2026-10-01', ...$metrics];
        $campaign->googleAdsPerformanceData()->create($day + ['cost' => '12.00']);
        $campaign->googleAdsPerformanceData()->create($day + ['cost' => '10.50', 'google_campaign_id' => '101',
            'google_account_id' => '1234567890', 'currency' => 'AUD']);
        $campaign->googleAdsPerformanceData()->create($metrics + ['date' => '2026-09-30', 'cost' => '3.00']);
        $other->googleAdsPerformanceData()->create($day + ['cost' => '4.00']);
        $other->googleAdsPerformanceData()->create($day + ['cost' => '99.00', 'google_campaign_id' => '102',
            'google_account_id' => '9999999999', 'currency' => 'AUD']);

        $report = app(BillablePerformance::class)->query($customer, 'Google Ads');
        $this->assertSame('17.50', $report->sum('cost'));
        $this->assertSame('14.50', $report->whereDate('date', '2026-10-01')->sum('cost'));
        $this->assertSame(3, $campaign->googleAdsPerformanceData()->count());
    }
}
