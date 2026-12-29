<?php

namespace Tests\Unit;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\ClarityDashboard;
use App\Services\AgentWork\GoogleFunnel;
use App\Services\AgentWork\Outcomes\OutcomeMeasurement;
use App\Services\AgentWork\Outcomes\PerformanceInvestigations;
use App\Services\AgentWork\Outcomes\Proposal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class PerformanceInvestigationsTest extends TestCase
{
    private function report(array $values): array
    {
        $metrics = [];
        foreach ($values as $label => $value) {
            $metrics[] = ['label' => $label, 'value' => (string) $value];
        }

        return ['metrics' => $metrics, 'findings' => []];
    }

    /** @return array<string,Proposal> */
    private function inspect(string $role, array $report, ?array $previous = null): array
    {
        $actions = (new PerformanceInvestigations)->investigate($role, $report, $previous);
        $this->assertCount(count($actions), array_unique(array_column($actions, 'key')));
        foreach ($actions as $action) {
            if ($action->metric !== null) {
                $this->assertNotNull(Proposal::number(Proposal::metrics($report)[$action->metric] ?? null));
            }
        }

        return array_column($actions, null, 'key');
    }

    public function test_zero_events_with_tag_inventory_and_won_deals_prompt_verification_not_an_inferred_sales_loss(): void
    {
        $report = $this->report(['GA4 sessions' => 52, 'GA4 key events' => 0, 'GTM tags' => 4, 'HubSpot won deals' => 3,
            'Missing website event' => 1, 'Website only' => 1, 'Duplicate rows' => 1]);
        $actions = $this->inspect('conversion_manager', $report, $this->report(['GA4 key events' => 7]));
        $first = $actions['verify_key_event'];
        $this->assertSame(1, $first->priority);
        foreach (['52 sessions', '4 tags', '3 won deals', '7 key events'] as $fact) {
            $this->assertStringContainsString($fact, $first->evidence);
        }
        $this->assertStringContainsString('DebugView', $first->action);
        $this->assertSame('up', $first->direction);
        $this->assertSame('down', $actions['missing_website_event']->direction);
        $this->assertCount(4, $actions);

        $connected = $this->inspect('conversion_manager', $this->report(['Extra confirmations' => '1,204', 'Missing website confirmation' => 0]));
        $this->assertSame(['extra_confirmations'], array_keys($connected));
        $this->assertStringContainsString('1204', $connected['extra_confirmations']->evidence);
    }

    public function test_ordered_funnel_and_site_wide_clarity_are_kept_distinct_and_sampled_data_lowers_confidence(): void
    {
        $rows = [];
        foreach (GoogleFunnel::STEPS['shop'] as $index => $event) {
            $rows[] = [
                'dimensionValues' => [['value' => ($index + 1).'. '.$event], ['value' => 'current']],
                'metricValues' => [['value' => ['120', '110', '70', '65'][$index]]],
            ];
        }
        $funnel = (new GoogleFunnel('shop', '2026-12-19', '2026-12-25'))->report(['funnelTable' => [
            'dimensionHeaders' => [['name' => 'funnelStepName'], ['name' => 'dateRange']],
            'metricHeaders' => [['name' => 'activeUsers']], 'rows' => $rows, 'metadata' => ['samplingMetadatas' => [[]]],
        ]]);
        $clarity = (new ClarityDashboard([
            ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => 50]]],
            ['metricName' => 'DeadClickCount', 'information' => [['sessionsWithMetricPercentage' => 12]]],
            ['metricName' => 'RageClickCount', 'information' => [['sessionsWithMetricPercentage' => 2]]],
        ]))->report();
        $report = ['metrics' => [...$funnel['metrics'], ...$clarity['metrics']], 'findings' => [...$funnel['findings'], ...$clarity['findings']]];
        $drop = $this->inspect('conversion_manager', $report)['funnel_begin_checkout'];
        $this->assertSame('GA4 funnel completion', $drop->metric);
        $this->assertSame('low', $drop->confidence);
        $this->assertStringContainsString('40 of 110', $drop->evidence);
        $this->assertStringContainsString('dead clicks in 12% of sessions site-wide', $drop->evidence);
        $this->assertSame(['clarity_dead_clicks'], array_keys($this->inspect('conversion_manager', $clarity)));
        $report['metrics'][1]['value'] = '200';
        $this->assertArrayNotHasKey('funnel_begin_checkout', $this->inspect('conversion_manager', $report));
    }

    public function test_clarity_outcomes_require_the_whole_collected_window_to_follow_implementation(): void
    {
        $hire = (new AgentHire)->setRawAttributes(['timezone' => 'Australia/Sydney']);
        $measure = static function (string $stamp, bool $complete = true) use ($hire): array {
            // The work starts five hours after the threshold, across the Sydney DST change.
            $item = (new AgentWorkItem)->setRawAttributes([
                'started_at' => CarbonImmutable::parse('2026-10-05T17:00:00Z'),
                'finished_at' => CarbonImmutable::parse('2026-10-05T17:00:10Z'),
                'period_start' => '2026-10-04',
                'input_coverage' => json_encode(['clarity' => ['collected_at' => $stamp, 'complete' => $complete]], JSON_THROW_ON_ERROR),
            ]);
            $row = ['key' => 'clarity_dead_clicks', 'metric' => 'Clarity sessions with dead clicks (72h)', 'direction' => 'down',
                'status' => 'implemented', 'baseline' => '10%', 'implemented_at' => '2026-10-02T12:00:00Z'];
            (new OutcomeMeasurement($hire, $item, [$row['metric'] => '5%'], [], false))->update($row);

            return $row;
        };
        foreach (['2026-10-05T11:59:59Z', 'invalid', '2026-10-05T17:01:00Z'] as $stamp) {
            $row = $measure($stamp);
            $this->assertSame('awaiting_data', $row['outcome']);
            $this->assertNull($row['current']);
        }
        $this->assertSame('awaiting_data', $measure('2026-10-05T12:00:00Z', false)['outcome']);
        $this->assertSame('improved', $measure('2026-10-05T12:00:00Z')['outcome']);
        $this->assertSame('improved', $measure('2026-10-05T12:00:00+00:00')['outcome']);
    }

    public function test_missing_ambiguous_and_non_numeric_values_do_not_become_zero_or_a_drop(): void
    {
        $report = $this->report(['GA4 sessions' => 52, 'GA4 key events' => 0, 'Missing website event' => '1X']);
        $report['metrics'][] = ['label' => 'GA4 key events', 'value' => '35'];
        $report['findings'][] = ['title' => 'GA4 funnel unavailable', 'detail' => 'sample-private'];
        $this->assertSame(['restore_funnel'], array_keys($this->inspect('conversion_manager', $report)));
        $this->assertSame([], $this->inspect('conversion_manager', $this->report(['GA4 sessions' => 52])));
    }

    private function onboarding(array $counts): array
    {
        $report = $this->report(['GA4 funnel' => 'onboarding', 'GA4 sessions' => 25, 'GA4 key events' => 0]);
        $rows = [];
        foreach ($counts as $index => $count) {
            $rows[] = [
                'dimensionValues' => [['value' => ($index + 1).'. '.GoogleFunnel::STEPS['onboarding'][$index]], ['value' => 'current']],
                'metricValues' => [['value' => (string) $count]],
            ];
        }
        $funnel = (new GoogleFunnel('onboarding', '2026-12-19', '2026-12-25'))->report(['funnelTable' => [
            'dimensionHeaders' => [['name' => 'funnelStepName'], ['name' => 'dateRange']],
            'metricHeaders' => [['name' => 'activeUsers']], 'rows' => $rows,
        ]]);

        return ['metrics' => [...$report['metrics'], ...$funnel['metrics']], 'findings' => $funnel['findings']];
    }

    public function test_onboarding_prioritises_the_largest_absolute_gap_and_recommends_a_specific_check(): void
    {
        foreach ([
            [[50, 15, 10, 3], 'business_setup_complete', '35 of 50', 'medium'],
            [[50, 40, 12, 1], 'source_connected', '28 of 40', 'medium'],
            [[11, 8, 7, 2], 'report_viewed', '5 of 7', 'low'],
            [[40, 39, 0, 0], 'source_connected', '39 of 39', 'low'],
        ] as [$counts, $event, $loss, $confidence]) {
            $actions = $this->inspect('conversion_manager', $this->onboarding($counts));
            $this->assertSame(['funnel_'.$event], array_keys($actions));
            $action = $actions['funnel_'.$event];
            $this->assertSame(GoogleFunnel::checkFor($event), $action->action);
            $this->assertStringContainsString($loss.' active users', $action->evidence);
            $this->assertSame($confidence, $action->confidence);
        }
    }

    public function test_onboarding_does_not_infer_a_loss_from_missing_steps_or_a_single_completed_test(): void
    {
        foreach ([[], [0, 0, 0, 0], [6, 4, 7, 2], [4, 3, 2]] as $counts) {
            $actions = $this->inspect('conversion_manager', $this->onboarding($counts));
            $this->assertSame(['verify_onboarding'], array_keys($actions));
            $this->assertStringContainsString('consent', $actions['verify_onboarding']->action);
            $this->assertNull($actions['verify_onboarding']->metric);
        }
        $monitor = $this->inspect('conversion_manager', $this->onboarding([1, 1, 1, 1]));
        $this->assertSame(['monitor_onboarding'], array_keys($monitor));
        $this->assertSame('low', $monitor['monitor_onboarding']->confidence);
    }

    public function test_onboarding_outcomes_require_comparable_unsampled_steps_with_enough_entrants(): void
    {
        $hire = (new AgentHire)->setRawAttributes(['timezone' => 'UTC']);
        $item = (new AgentWorkItem)->setRawAttributes(['started_at' => CarbonImmutable::parse('2026-12-26', 'UTC')]);
        $check = static function (array $report, string $key = 'funnel_source_connected') use ($hire, $item): array {
            $row = ['key' => $key, 'metric' => 'GA4 funnel completion', 'direction' => 'up', 'status' => 'implemented',
                'baseline' => '25.0%', 'implemented_at' => '2026-12-17T15:00:00Z'];
            (new OutcomeMeasurement($hire, $item, Proposal::metrics($report), $report, false))->update($row);

            return $row;
        };
        $good = $this->onboarding([20, 15, 11, 10]);
        $this->assertSame('improved', $check($good)['outcome']);
        $this->assertSame('awaiting_data', $check($good, 'funnel_purchase')['outcome']);
        $sampled = $good;
        $sampled['findings'][] = ['title' => 'GA4 sampling'];
        $other = $this->report(['GA4 funnel completion' => '90%', 'GA4 active users at session_start' => 100, 'GA4 active users at sign_up' => 90]);
        foreach ([$other, $sampled, $this->onboarding([20, 9, 7, 7]), $this->onboarding([20, 18, 0, 0])] as $unreliable) {
            $row = $check($unreliable);
            $this->assertSame('awaiting_data', $row['outcome']);
            $this->assertNull($row['current']);
        }
    }

    public function test_reporting_separates_channel_coverage_and_trends_without_summing_credit(): void
    {
        $report = $this->report(['Google Ads activity' => 'No recorded activity', 'Microsoft Advertising activity' => 'No recorded activity',
            'GA4 sessions' => 52, 'GA4 key events' => 2]);
        $report['findings'][] = ['title' => 'More sessions without more GA4 key events'];
        $this->assertSame(['check_journey'], array_keys($this->inspect('conversion_manager', $report)));
        $actions = $this->inspect('reporting_analyst', $report);
        $this->assertSame(1, $actions['traffic_without_lift']->priority);
        $this->assertStringContainsString('week over week', $actions['traffic_without_lift']->evidence);
        $this->assertStringContainsString('Google Ads and Microsoft Advertising', $actions['report_ad_coverage']->evidence);

        $live = $this->report(['Google Ads attributed conversions' => 7, 'Microsoft Advertising attributed conversions' => 3.5]);
        $attribution = $this->inspect('reporting_analyst', $live)['attribute_outcomes'];
        $this->assertStringContainsString('Microsoft Advertising recorded 3.5', $attribution->evidence);
        $this->assertStringNotContainsString('10.5', $attribution->evidence);
        $historical = $this->report(['Conversions' => 15]);
        $historical['findings'][] = ['title' => 'Latest figures are historical'];
        $this->assertSame(['refresh_ad_period'], array_keys($this->inspect('reporting_analyst', $historical)));

        $sales = $this->inspect('reporting_analyst', $this->report(['Confirmed sales' => 2]), $this->report(['Confirmed sales' => 11]));
        $this->assertSame(1, $sales['sales_reconciliation']->priority);
    }

    public function test_reporting_excludes_only_the_incomplete_account_from_attribution(): void
    {
        $report = $this->report(['Google Ads attributed conversions' => 7, 'Microsoft Advertising attributed conversions' => 3.5]);
        $report['findings'][] = ['title' => 'Google Ads · Incomplete week'];
        $actions = $this->inspect('reporting_analyst', $report);
        $this->assertStringContainsString('Google Ads', $actions['refresh_ad_period']->evidence);
        $this->assertStringNotContainsString('Google Ads', $actions['attribute_outcomes']->evidence);
        $this->assertStringContainsString('Microsoft Advertising recorded 3.5', $actions['attribute_outcomes']->evidence);

        $report['findings'][] = ['title' => 'Microsoft Advertising · Latest figures are historical'];
        $this->assertSame(['refresh_ad_period'], array_keys($this->inspect('reporting_analyst', $report)));
    }

    public function test_creative_asks_for_review_and_variant_results_without_exposing_private_copy_or_claiming_a_winner(): void
    {
        $report = $this->report(['Headlines' => 5, 'Descriptions' => 3, 'Visual concepts' => 2, 'Clarity sessions with quick backs (72h)' => '5%',
            'Ad conversions' => 50, 'Google Ads activity' => 'No recorded activity', 'sample-private' => 123]);
        $report['knowledge_guidance'] = 'sample-private';
        $report['title'] = 'sample-private';
        $report['findings'][] = ['title' => 'Headline 1', 'detail' => 'sample-private'];
        $actions = $this->inspect('ad_creative_producer', $report, $report);
        $this->assertStringContainsString('previous draft', $actions['review_draft']->action);
        $this->assertStringContainsString('quick backs site-wide', $actions['test_headlines']->action);
        $this->assertSame('low', $actions['review_draft']->effort);
        $this->assertSame('high', $actions['test_headlines']->effort);
        $this->assertNull($actions['test_headlines']->metric);
        $this->assertNull($actions['test_headlines']->direction);
        $this->assertStringNotContainsString('sample-private', json_encode($actions, JSON_THROW_ON_ERROR));
    }
}
