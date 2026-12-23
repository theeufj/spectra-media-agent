<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Services\AgentWork\Analysis\ManagedAdSignals;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentManagedAdSignalsTest extends TestCase
{
    use DatabaseTransactions;

    private const HEADER = "date,spend,clicks,conversions\n";

    private AgentHire $hire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 1, 15)->setTime(12, 0));
        $this->hire = new AgentHire;
        $this->hire->timezone = 'UTC';
        $this->hire->settings = [
            'daily_budget' => '9999',
            'performance_source' => 'google_ads',
            'performance_csv' => self::HEADER.'2026-01-14,9999.00,1,1',
        ];
    }

    private function weeks(string $before, string $after): string
    {
        $csv = self::HEADER;
        for ($i = 1; $i <= 14; $i++) {
            $csv .= sprintf("2026-01-%02d,%s\n", $i, $i <= 7 ? $before : $after);
        }

        return $csv;
    }

    public function test_accounts_keep_independent_metrics_and_dates_without_mutating_the_hire_or_applying_its_budget(): void
    {
        $original = $this->hire->settings;
        $google = ManagedAdSignals::forHire($this->hire, 'google_ads', $this->weeks('8.00,10,1.50', '10.01,20,1.50'));
        $microsoft = ManagedAdSignals::forHire($this->hire, 'microsoft_ads', $this->weeks('2.00,20,1', '2.00,30,2'));
        $metrics = array_column([...$google['metrics'], ...$microsoft['metrics']], 'value', 'label');
        $this->assertSame([
            'Google Ads period' => '2026-01-08 to 2026-01-14',
            'Google Ads spend' => '70.07',
            'Google Ads clicks' => '140',
            'Google Ads attributed conversions' => '10.5',
            'Google Ads CPA' => '6.67',
            'Microsoft Advertising period' => '2026-01-08 to 2026-01-14',
            'Microsoft Advertising spend' => '14.00',
            'Microsoft Advertising clicks' => '210',
            'Microsoft Advertising attributed conversions' => '14',
            'Microsoft Advertising CPA' => '1.00',
        ], $metrics);
        $finding = $google['findings'][0];
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame('Google Ads · More clicks without more conversions', $finding['title']);
        $this->assertStringContainsString('2026-01-01 to 2026-01-07', $finding['detail']);
        $this->assertStringContainsString('clicks from 70 to 140', $finding['detail']);
        $this->assertStringContainsString('Prior CPA was 5.33', $finding['detail']);
        $this->assertStringContainsString('landing pages', $finding['recommendation']);
        $this->assertSame('info', $microsoft['findings'][0]['severity']);
        $this->assertStringContainsString('Reporting days use UTC', $microsoft['findings'][0]['detail']);
        $this->assertStringNotContainsString('9999', json_encode([$google, $microsoft]));
        $this->assertSame($original, $this->hire->settings);
        Http::assertNothingSent();
    }

    #[TestWith(['1.00,20,0', '1.00,20,0', 'Activity without recorded conversions', 'consent', 'Unavailable'])]
    #[TestWith(['1.00,20,0', '1.00,30,0', 'More clicks without more conversions', 'conversion fires', 'Unavailable'])]
    #[TestWith(['1.00,20,1', '2.00,20,1', 'Higher spend without more conversions', 'click costs', '2.00'])]
    #[TestWith(['2.00,20,2', '1.00,10,1', 'Fewer attributed conversions', 'lost clicks', '1.00'])]
    public function test_diagnostic_compares_only_this_accounts_attributed_results(string $before, string $after, string $issue, string $action, string $cpa): void
    {
        $report = ManagedAdSignals::forHire($this->hire, 'microsoft_ads', $this->weeks($before, $after));
        $this->assertSame($cpa, $report['metrics'][4]['value']);
        $finding = $report['findings'][0];
        $this->assertSame('warning', $finding['severity']);
        $this->assertSame("Microsoft Advertising · {$issue}", $finding['title']);
        $this->assertStringContainsString($action, $finding['recommendation']);
    }

    public function test_partial_and_old_windows_preserve_warnings_without_inferring_a_trend_or_padding_missing_days(): void
    {
        $report = ManagedAdSignals::forHire($this->hire, 'google_ads', self::HEADER."2026-01-05,5,10,2\n2026-01-12,4,40,1");
        $this->assertSame(['2026-01-06 to 2026-01-12', '4.00', '40', '1', '4.00'], array_column($report['metrics'], 'value'));
        $this->assertSame([
            'Google Ads · Incomplete week', 'Google Ads · Latest figures are historical', 'Google Ads · Account performance',
        ], array_column($report['findings'], 'title'));
        $this->assertStringContainsString('1 of 7 days', $report['findings'][0]['detail']);
        $this->assertStringContainsString('two complete weeks', $report['findings'][2]['detail']);
    }

    public function test_no_comparison_when_latest_date_is_today_in_hire_timezone(): void
    {
        $this->hire->timezone = 'Pacific/Pago_Pago';
        $this->travelTo(now('UTC')->setTime(1, 0));
        $report = ManagedAdSignals::forHire($this->hire, 'google_ads', $this->weeks('5,1,1', '10,20,1'));
        $this->assertSame(['Google Ads · Today is still in progress', 'Google Ads · Account performance'], array_column($report['findings'], 'title'));
    }

    #[TestWith(['google_ads', ''])]
    #[TestWith(['google_ads', '0'])]
    #[TestWith(['microsoft_ads', self::HEADER.'2026-01-15,private,1,2'])]
    #[TestWith(['microsoft_ads', self::HEADER.'2026-01-16,1,1,2'])]
    #[TestWith(['unknown', self::HEADER.'2026-01-14,1,1,2'])]
    public function test_invalid_live_source_never_falls_back_to_saved_data(string $provider, string $csv): void
    {
        $this->expectException(WorkUnavailable::class);
        ManagedAdSignals::forHire($this->hire, $provider, $csv);
    }
}
