<?php

namespace Tests\Unit;

use App\Services\AgentWork\Analysis\PerformanceReport;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Analysis\WebsiteReconciliation;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class ConnectedAgentReportsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_both_agents_preserve_exact_net_sales_and_only_match_distinct_confirmations(): void
    {
        $provider = [
            $this->sale('private-booking', 10000, 2500),
            $this->sale('free-lead', 0),
            $this->sale('cancelled-booking', 15000, 5000, 'cancelled'),
            $this->sale('pending-booking', 5000, 0, 'pending'),
            $this->sale('refunded-booking', 1000, 1000),
            $this->sale('003', 2000),
        ];
        $website = [
            $this->event('private-booking', 1),
            $this->event('private-booking', 2),
            $this->event('free-lead', 3),
            $this->event('cancelled-booking', 4),
            $this->event('pending-booking', 5),
            $this->event('refunded-booking', 6),
            $this->event('3', 7),
            $this->event('003', 8, 'referral'),
        ];
        $daily = WebsiteReconciliation::build($this->daily($provider, $website));
        $weekly = PerformanceReport::build($this->period('2026-12-07', 7, $provider, ['Search' => []]));
        foreach ([$daily, $weekly] as $report) {
            $this->assertSame(3, $report['totals']['confirmed']);
            $this->assertSame(13000, $report['totals']['gross_cents']);
            $this->assertSame(3500, $report['totals']['refunded_cents']);
            $this->assertSame(9500, $report['totals']['net_cents']);
            $this->assertSame('AUD 95.00', array_column($report['metrics'], 'value', 'label')['Net sales']);
            $json = json_encode($report, JSON_THROW_ON_ERROR);
            foreach (['private-booking', 'cancelled-booking', 'pending-booking', 'refunded-booking', 'free-lead', 'private-event-', 'private-source-'] as $id) {
                $this->assertStringNotContainsString($id, $json);
            }
        }

        $this->assertSame(2, $daily['totals']['matched']);
        $this->assertSame(1, $daily['totals']['missing_website']);
        $this->assertSame(1, $daily['totals']['website_only']);
        $this->assertSame(1, $daily['totals']['website_pending']);
        $this->assertSame(2, $daily['totals']['website_reversed']);
        $this->assertSame(1, $daily['totals']['duplicates']);
        $this->assertSame(1, $daily['totals']['referrals']);
        $details = array_column($daily['findings'], 'detail');
        $this->assertContains('Check row 6 in the Bookings daily feed.', $details);
        $this->assertContains('Check rows 4, 6 in the Store daily feed.', $details);
        $this->assertContains('Check row 2 in the Store daily feed.', $details);
    }

    public function test_referrals_without_a_booking_are_never_counted_as_website_confirmations(): void
    {
        $report = WebsiteReconciliation::build($this->daily([], [$this->event('unverified', 1, 'referral')]));

        $this->assertSame(1, $report['totals']['referrals']);
        $this->assertSame(0, $report['totals']['confirmed']);
        $this->assertSame(0, $report['totals']['net_cents']);
        $this->assertSame(0, $report['totals']['website_only']);
        $this->assertSame('good', $report['findings'][0]['severity']);
    }

    public function test_monthly_comparison_rolls_up_multiple_accounts_without_claiming_ad_credit_for_bookings(): void
    {
        $window = $this->period('2026-12-01', 31, [$this->sale('sale', 10000, 2500)], [
            'Search' => [$this->performance(10020, 10, 0.50), $this->performance(2530, 5, 1)],
            'Social' => [$this->performance(5500, 7, 12.625001)],
        ]);
        $window['previous'] = $this->period('2026-11-01', 30, [$this->sale('prior-sale', 20000)], [
            'Social' => [$this->performance(5025, 2, 1)],
            'Search' => [$this->performance(10000, 10, 1.5)],
        ]);
        $report = PerformanceReport::build($window);

        $this->assertSame('Monthly performance report', $report['title']);
        $this->assertSame(['1', 'AUD 75.00', 'AUD 180.50', '22', '14.125001', 'AUD 12.78'], array_column($report['metrics'], 'value'));
        $this->assertSame([12550, 5500], array_column($report['accounts'], 'spend_cents'));
        $this->assertSame(18050, $report['totals']['spend_cents']);
        $comparison = $report['findings'][0];
        $this->assertSame('warning', $comparison['severity']);
        $this->assertStringContainsString('net sales from AUD 200.00 to AUD 75.00', $comparison['detail']);
        $this->assertStringContainsString('Search had the largest change in spend, from AUD 100.00 to AUD 125.50', $comparison['detail']);
        $this->assertStringContainsString('Social had the largest change in attributed conversions, from 1 to 12.625001', $comparison['detail']);
        $this->assertStringContainsString('30 days and this one had 31', $comparison['detail']);
    }

    public function test_zero_account_is_retained_and_missing_history_never_becomes_a_zero_baseline(): void
    {
        $report = PerformanceReport::build($this->period('2026-12-07', 7, [], [
            'Search' => [$this->performance(101, 0, 0)], 'Social' => [],
        ]));

        $this->assertSame('Weekly performance report', $report['title']);
        $this->assertSame('No complete comparison period', $report['findings'][0]['title']);
        $this->assertSame([101, 0], array_column($report['accounts'], 'spend_cents'));
        $this->assertSame('Unavailable', array_column($report['metrics'], 'value', 'label')['Cost per attributed conversion']);
        $this->assertSame('warning', array_column($report['findings'], 'severity', 'title')['Search']);
        $this->assertSame('info', array_column($report['findings'], 'severity', 'title')['Social']);
    }

    public function test_repeated_provider_reference_cannot_inflate_sales(): void
    {
        $this->expectException(WorkUnavailable::class);
        WebsiteReconciliation::build($this->daily([$this->sale('repeat', 100), $this->sale('repeat', 100)], []));
    }

    public function test_large_amounts_keep_the_last_cent(): void
    {
        $this->assertSame('90,071,992,547,409.93', PerformanceWindow::money(9007199254740993));
        $this->assertSame('-0.01', PerformanceWindow::money(-1));
    }

    private function daily(array $provider, array $website): array
    {
        $window = $this->period('2026-12-07', 1, $provider, []);
        $window['sources'][] = ['kind' => 'website', 'name' => 'Store', 'days' => [$window['start'] => $website]];

        return $window;
    }

    private function period(string $start, int $length, array $provider, array $accounts): array
    {
        $days = [];
        $date = CarbonImmutable::parse($start);
        for ($i = 0; $i < $length; $i++) {
            $days[$date->addDays($i)->toDateString()] = [];
        }
        $sources = [['kind' => 'provider', 'name' => 'Bookings', 'days' => [$start => $provider] + $days]];
        foreach ($accounts as $name => $rows) {
            $data = $days;
            foreach ($rows as $i => $row) {
                $data[$date->addDays($i)->toDateString()] = [$row];
            }
            $sources[] = ['kind' => 'performance', 'uuid' => 'private-source-'.$name, 'name' => $name, 'days' => $data];
        }

        return ['start' => $start, 'end' => array_key_last($days), 'currency' => 'AUD', 'sources' => $sources, 'previous' => null];
    }

    private function sale(string $reference, int $amount, int $refunded = 0, string $status = 'confirmed'): array
    {
        return ['reference' => $reference, 'status' => $status, 'amount_cents' => $amount, 'refunded_cents' => $refunded];
    }

    private function event(string $reference, int $number, string $kind = 'confirmation'): array
    {
        return ['reference' => $reference, 'event_id' => 'private-event-'.$number, 'kind' => $kind];
    }

    private function performance(int $cents, int $clicks, float $conversions): array
    {
        return ['spend_cents' => $cents, 'clicks' => $clicks, 'conversions' => $conversions];
    }
}
