<?php

namespace Tests\Unit;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\ConversionManager;
use App\Services\AgentWork\Knowledge\PerformanceTargets;
use App\Services\AgentWork\PaidMediaManager;
use App\Services\AgentWork\ReportingAnalyst;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PerformanceTargetsTest extends TestCase
{
    use DatabaseTransactions;

    private function note(string $excerpt): array
    {
        return ['category' => 'targets', 'method' => 'direct', 'excerpt' => $excerpt];
    }

    private function performance(int $first = 15, int $last = 21): AgentHire
    {
        $this->travelTo(now('UTC')->setDate(2026, 12, 22)->setTime(12, 0));
        $csv = "date,spend,clicks,conversions\n";
        foreach (range($first, $last) as $day) {
            $csv .= "2026-12-{$day},".($day === $first ? '180.01' : '180.00').",10,0.5\n";
        }
        $hire = new AgentHire;
        $hire->timezone = 'UTC';
        $hire->settings = ['daily_budget' => '200.00', 'performance_csv' => $csv];

        return $hire;
    }

    public function test_weekly_counts_keep_sources_separate_and_prioritise_missed_goals(): void
    {
        $report = (new ReportingAnalyst)->run($this->performance(), new AgentWorkItem);
        $report['metrics'][] = ['label' => 'GA4 key events', 'value' => '20'];
        $report['metrics'][] = ['label' => 'HubSpot won deals', 'value' => '3'];
        $results = [
            $this->note("Weekly GA4 key events target: 20\nWeekly HubSpot won deals target: 5"),
            $this->note('Weekly conversions target: 4'),
            $this->note('Weekly conversions target: 4'),
        ];

        $checks = (new PerformanceTargets)->compare('reporting_analyst', $report, $results);

        $this->assertSame(['Conversions below target', 'HubSpot won deals below target'], array_column($checks, 'title'));
        $this->assertSame([[1, 2], [0]], array_column($checks, 'indexes'));
        $this->assertStringContainsString('3.5', $checks[0]['detail']);
    }

    #[TestWith([16, 21])]
    #[TestWith([16, 22])]
    #[TestWith([14, 20])]
    public function test_partial_or_stale_exports_do_not_prove_a_weekly_result(int $first, int $last): void
    {
        $hire = $this->performance($first, $last);
        $report = (new ReportingAnalyst)->run($hire, new AgentWorkItem);
        $report['metrics'][] = ['label' => 'GA4 key events', 'value' => '15'];
        $budget = (new PaidMediaManager)->run($hire, new AgentWorkItem);
        $results = [$this->note("Weekly conversions target: 2\nWeekly GA4 key events target: 15\nMaximum weekly budget used: 90%")];
        $targets = new PerformanceTargets;

        $this->assertSame(['GA4 key events target reached'], array_column($targets->compare('reporting_analyst', $report, $results), 'title'));
        $this->assertSame([], $targets->compare('paid_media_manager', $budget, $results));
    }

    public function test_paid_media_uses_spend_in_cents_even_when_displayed_pacing_rounds_down_to_limit(): void
    {
        $report = (new PaidMediaManager)->run($this->performance(), new AgentWorkItem);
        $this->assertSame('90.0%', array_column($report['metrics'], 'value', 'label')['Budget used']);

        $checks = (new PerformanceTargets)->compare('paid_media_manager', $report, [$this->note('Maximum weekly budget used: 90%')]);

        $this->assertSame('Budget used above limit', $checks[0]['title']);
        $this->assertStringContainsString('1,260.01', $checks[0]['detail']);
        foreach (['90', '101%', 'AUD 90', '9.5%', '-1%', '90% on weekdays'] as $value) {
            $this->assertSame([], (new PerformanceTargets)->compare('paid_media_manager', $report, [$this->note("Maximum weekly budget used: {$value}")]));
        }
    }

    public function test_conversion_thresholds_compare_only_anonymous_counts_in_this_export(): void
    {
        $hire = new AgentHire;
        $hire->settings = ['events_csv' => "source,reference\nprovider,private-ref\nprovider,private-ref"];
        $report = (new ConversionManager)->run($hire, new AgentWorkItem);
        $results = [$this->note("Maximum missing website events: 1\nMaximum duplicate rows: 0")];

        $checks = (new PerformanceTargets)->compare('conversion_manager', $report, $results);

        $this->assertSame(['Duplicate rows above limit', 'Missing website events within limit'], array_column($checks, 'title'));
        $this->assertStringNotContainsString('private-ref', json_encode($checks, JSON_THROW_ON_ERROR));
    }

    public function test_conflicting_or_qualified_goals_prices_and_partial_passages_cannot_establish_targets(): void
    {
        $report = (new ReportingAnalyst)->run($this->performance(), new AgentWorkItem);
        $targets = new PerformanceTargets;
        $valid = $this->note('Weekly conversions target: 5');
        foreach ([
            [$valid, $this->note('Weekly conversions target: 7')],
            [$valid, $this->note('Weekly conversions target: 7 in the summer')],
            [$this->note('Winter only
Weekly conversions target: 4'), $valid],
            [['method' => 'semantic'] + $valid],
            [['category' => 'profile'] + $valid],
            [$this->note('Weekly conversions target: 5%')],
            [$this->note("Last year only\nWeekly conversions target: 5")],
            [$this->note('Weekly conversions target: 5 or 6')],
            [$this->note('Maximum CPA: AUD 50')],
        ] as $results) {
            $this->assertSame([], $targets->compare('reporting_analyst', $report, $results));
        }
        $this->assertSame([], $targets->compare('conversion_manager', $report, [$valid]));
        $this->assertCount(1, $targets->compare('reporting_analyst', $report, [$valid, $this->note('Weekly GA4 key events target: 5 in June')]));
        $report['metrics'][] = ['label' => 'Conversions', 'value' => '6'];
        $this->assertSame([], $targets->compare('reporting_analyst', $report, [$valid]));
    }
}
