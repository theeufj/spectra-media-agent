<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\FacebookAdsPerformanceData;
use App\Models\GoogleAdsPerformanceData;
use App\Services\AgentWork\ConversionManager;
use App\Services\AgentWork\PaidMediaManager;
use App\Services\AgentWork\ReportingAnalyst;
use App\Services\AgentWork\RunnableAgent;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentAnalysisReportsTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/home';

    private const PERFORMANCE = "date,spend,clicks,conversions\n";

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 12, 22)->setTime(12, 0));
        Http::fake();
    }

    public function test_weekly_totals_compare_only_matching_weekdays_and_keep_fractional_conversions(): void
    {
        $report = $this->runRole(new ReportingAnalyst, [
            'performance_csv' => self::PERFORMANCE."2026-12-21,90.09,10,0.50\n2026-12-14,41,20,1\n2026-12-20,10.01,4,1",
        ]);

        $this->assertSame(['100.10', '14', '1.5', '66.73'], array_column($report['metrics'], 'value'));
        $this->assertStringContainsString('2026-12-15 to 2026-12-21', $report['summary']);
        $this->assertSame('Incomplete week', $report['findings'][0]['title']);
        $this->assertStringContainsString('1 of 7 matched weekdays', $report['findings'][1]['title']);
        $this->assertStringContainsString('41.00 to 90.09, clicks from 20 to 10 and conversions from 1 to 0.5', $report['findings'][1]['detail']);
        $this->assertSame('warning', $report['findings'][1]['severity']);
    }

    public function test_budget_reviews_use_observed_days_only_and_call_out_a_peak_and_stale_evidence(): void
    {
        $report = $this->runRole(new PaidMediaManager, [
            'performance_csv' => self::PERFORMANCE."2026-12-02,55.51,0,0\n2026-12-04,0.01,5,0",
            'daily_budget' => '25.25',
        ]);

        $this->assertSame(['55.52', '50.50', '109.9%', 'Unavailable'], array_column($report['metrics'], 'value'));
        $this->assertContains('5.02 above plan', array_column($report['findings'], 'title'));
        $this->assertContains('Latest figures are historical', array_column($report['findings'], 'title'));
        $this->assertContains('The highest spend was 55.51 on 2026-12-02.', array_column($report['findings'], 'detail'));
        $this->assertStringContainsString('55.51 was spent on days without clicks and 55.52', $report['findings'][4]['detail']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_saved_campaign_snapshots_stay_business_scoped_and_never_mix_with_a_csv_or_in_progress_day(): void
    {
        $business = Customer::factory()->create(['currency_code' => 'AUD']);
        $campaign = Campaign::factory()->create(['customer_id' => $business->id]);
        $other = Campaign::factory()->create();
        foreach ([[$campaign, '2026-12-21', '0.10'], [$other, '2026-12-21', '999.99'], [$campaign, '2026-12-22', '1234.99']] as [$source, $date, $cost]) {
            GoogleAdsPerformanceData::create([
                'campaign_id' => $source->id, 'date' => $date, 'cost' => $cost, 'impressions' => 100, 'clicks' => 9, 'conversions' => 2,
            ]);
        }
        FacebookAdsPerformanceData::create([
            'campaign_id' => $campaign->id, 'date' => '2026-12-21', 'cost' => '0.20', 'impressions' => 200,
            'facebook_campaign_id' => 'fb_'.$campaign->id, 'clicks' => 11, 'conversions' => 1,
        ]);

        Queue::fake();
        $local = $this->runRole(new ReportingAnalyst, [], $business);
        $this->assertStringContainsString('AUD', $local['summary']);
        $this->assertSame(['0.30', '20', '3', '0.10'], array_column($local['metrics'], 'value'));
        $csv = $this->runRole(new PaidMediaManager, [
            'performance_csv' => self::PERFORMANCE.'2026-12-21,10.20,3,1', 'daily_budget' => '30.00',
        ], $business);
        $this->assertSame('10.20', $csv['metrics'][0]['value']);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_missing_data_is_an_actionable_failure_and_never_a_zero_report(): void
    {
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('Add a daily performance CSV');
        $this->runRole(new ReportingAnalyst, ['performance_csv' => ''], Customer::factory()->create());
    }

    public function test_future_dates_cannot_be_mistaken_for_history(): void
    {
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('Remove dates after today');
        $this->runRole(new PaidMediaManager, ['performance_csv' => self::PERFORMANCE.'2026-12-23,10,3,0', 'daily_budget' => '50']);
    }

    public function test_reconciliation_marks_discrepancies_without_leaking_references_or_counting_duplicates_as_matches(): void
    {
        $report = $this->runRole(new ConversionManager, [
            'events_csv' => "\xEF\xBB\xBFsource,reference\r\nprovider,PA-1\r\nwebsite,PA-1\nprovider,B2\nwebsite,B2\nwebsite,B2\nprovider,003\nwebsite,3\nprovider,B2",
        ]);

        $this->assertSame(['3', '1', '1', '1', '2'], array_column($report['metrics'], 'value'));
        $this->assertStringContainsString('lines 6, 9.', $report['findings'][2]['detail']);
        foreach (['PA-1', 'B2', '003'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($report, JSON_THROW_ON_ERROR));
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_exactly_matched_records_are_distinguished_from_unverified_referrals(): void
    {
        $good = $this->runRole(new ConversionManager, ['events_csv' => "source,reference\nprovider,Test-A\nwebsite,Test-A"]);
        $this->assertSame('good', $good['findings'][0]['severity']);
        $referral = $this->runRole(new ConversionManager, ['events_csv' => "source,reference\nwebsite,Test-B"]);
        $this->assertSame(['0', '0', '0', '1', '0'], array_column($referral['metrics'], 'value'));
        $this->assertSame('warning', $referral['findings'][0]['severity']);
    }

    #[TestWith(['events_csv', "source,reference\nwebsite,test@example.com"])]
    #[TestWith(['events_csv', "source,reference\nbooking,A1"])]
    #[TestWith(['performance_csv', "date,spend,clicks,conversions\n2026-12-21,5,2,3\n2026-12-21,10,3,1"])]
    #[TestWith(['performance_csv', "date,spend,clicks,conversions\n2026-12-21,5,,3"])]
    #[TestWith(['performance_csv', "date,spend,clicks,conversions\n2026-02-29,5,2,3"])]
    #[TestWith(['performance_csv', "date,spend,clicks,conversions\n2026-12-21,5.104,2,3"])]
    #[TestWith(['performance_csv', "day,cost,clicks,conversions\n2026-12-21,5,2,3"])]
    #[TestWith(['daily_budget', '0'])]
    #[TestWith(['daily_budget', '1e3'])]
    #[TestWith(['daily_budget', '9.999'])]
    #[TestWith(['url', 'http://127.0.0.1/'])]
    public function test_invalid_settings_are_rejected_before_work_is_queued(string $field, string $value): void
    {
        $role = $field === 'events_csv' ? new ConversionManager : new PaidMediaManager;
        try {
            $role->settings([$field => $value] + ['url' => self::URL, 'daily_budget' => '50']);
            $this->fail("Invalid {$field} accepted");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    private function runRole(RunnableAgent $role, array $input, ?Customer $business = null): array
    {
        $hire = new AgentHire;
        $hire->customer_id = $business?->id;
        $hire->timezone = 'UTC';
        $hire->settings = $role->settings($input + ['url' => self::URL, 'customer_id' => 7]);
        $this->assertArrayNotHasKey('customer_id', $hire->settings);
        $this->assertSame(self::URL, $role->target($hire->settings));

        return $role->run($hire, new AgentWorkItem);
    }
}
