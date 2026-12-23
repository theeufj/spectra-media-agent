<?php

namespace Tests\Feature;

use App\Services\AgentWork\ToolInsights;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AgentClarityReportTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=3';

    private function block(string $name, array $values): array
    {
        return ['metricName' => $name, 'information' => [$values]];
    }

    public function test_one_export_returns_aggregate_evidence_and_prioritises_recommendations_by_session_percentage(): void
    {
        $dashboard = [
            $this->block('Traffic', ['totalSessionCount' => '100', 'totalBotSessionCount' => '4', 'distinctUserCount' => '79',
                'pagesPerSessionPercentage' => 1.735, 'Url' => 'https://hidden.example/private']),
            $this->block('EngagementTime', ['activeTime' => '84', 'totalTime' => '302']),
            $this->block('ScrollDepth', ['averageScrollDepth' => 48.24]),
            $this->block('DeadClickCount', ['subTotal' => '38', 'sessionsCount' => '100', 'sessionsWithMetricPercentage' => 16.25]),
            $this->block('RageClickCount', ['subTotal' => '121', 'sessionsCount' => '100', 'sessionsWithMetricPercentage' => 4]),
            $this->block('QuickbackClick', ['subTotal' => 10, 'sessionsWithMetricPercentage' => 7]),
            $this->block('ExcessiveScroll', ['subTotal' => '22']),
            $this->block('ScriptErrorCount', ['subTotal' => '1', 'sessionsWithMetricPercentage' => 0.003]),
            $this->block('ErrorClickCount', ['subTotal' => '34', 'sessionsWithMetricPercentage' => '20']),
            ['metricName' => 'Device', 'information' => [
                ['name' => 'Mobile', 'sessionsCount' => '49'], ['name' => 'PC', 'sessionsCount' => 51],
                ['name' => 'hidden-name', 'sessionsCount' => 1],
            ]],
            $this->block('ReferrerUrl', ['name' => 'https://hidden.example/secret', 'sessionsCount' => 1]),
            $this->block('PageTitle', ['name' => 'hidden-title']),
        ];
        Http::fake([self::URL => Http::response($dashboard)]);
        $report = app(ToolInsights::class)->clarityReport('hidden-token', 7);
        $this->assertSame(['label' => 'Clarity sessions (72h)', 'value' => '100'], $report['metrics'][0]);
        $metrics = array_column($report['metrics'], 'value', 'label');
        foreach ([
            'bot sessions' => '4', 'distinct users' => '79', 'pages per session' => '1.74', 'active time' => '84 s',
            'total time' => '302 s', 'average scroll depth' => '48.24%', 'desktop sessions' => '51', 'mobile sessions' => '49',
            'dead clicks' => '38', 'sessions with dead clicks' => '16.25%', 'rage clicks' => '121', 'quick backs' => '10',
            'excessive scrolling' => '22', 'script errors' => '1', 'sessions with error clicks' => '20%',
            'sessions with script errors' => 'less than 0.01%',
        ] as $label => $value) {
            $this->assertSame($value, $metrics["Clarity {$label} (72h)"]);
        }
        $this->assertCount(3, $report['findings']);
        $this->assertStringContainsString('20% of sessions', $report['findings'][0]['detail']);
        $this->assertStringContainsString('JavaScript', $report['findings'][0]['recommendation']);
        $this->assertStringContainsString('click heatmap', $report['findings'][1]['recommendation']);
        $this->assertStringContainsString('cannot identify a funnel exit', $report['findings'][2]['detail']);
        $this->assertStringNotContainsString('hidden', json_encode($report));
        $this->assertSame($report, Cache::get('agent-clarity:72h:7'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::URL && $r->hasHeader('Authorization', 'Bearer hidden-token'));
    }

    public function test_quota_cache_is_isolated_per_grant_expires_and_never_supplies_token_validation(): void
    {
        $responses = Http::sequence();
        foreach ([15, 16, 17, 18] as $n) {
            $responses->push([$this->block('Traffic', ['totalSessionCount' => $n])]);
        }
        Http::fake([self::URL => $responses]);
        $reader = app(ToolInsights::class);
        $first = $reader->clarityReport('token-a', 1);
        $this->assertSame('15', $first['metrics'][0]['value']);
        $this->assertSame($first, $reader->clarityReport('token-a', 1));
        $this->assertSame('16', $reader->clarityReport('token-b', 2)['metrics'][0]['value']);
        $this->assertSame(17, $reader->clarity('token-a'));
        $this->travel(31)->minutes();
        $this->assertSame('18', $reader->clarityReport('token-a', 1)['metrics'][0]['value']);
        Http::assertSentCount(4);
    }

    public function test_invalid_optional_metrics_are_omitted_instead_of_reporting_zeros_or_false_friction(): void
    {
        Http::fake([self::URL => Http::response([
            $this->block('Traffic', ['totalSessionCount' => '10', 'totalBotSessionCount' => -5,
                'distantUserCount' => '8', 'PagesPerSessionPercentage' => 1.5]),
            $this->block('DeadClickCount', ['subTotal' => 'hidden', 'sessionsWithMetricPercentage' => 105]),
            $this->block('RageClickCount', ['sessionsCount' => '10']),
            $this->block('ErrorClickCount', ['subTotal' => 0]),
            $this->block('ScrollDepth', ['averageScrollDepth' => -1]),
            ['metricName' => 'EngagementTime', 'information' => [['totalTime' => 14], ['totalTime' => 1]]],
        ])]);
        $report = app(ToolInsights::class)->clarityReport('token');
        $this->assertSame(['10', '8', '1.5', '0'], array_column($report['metrics'], 'value'));
        $this->assertSame(['info'], array_column($report['findings'], 'severity'));
        $this->assertStringNotContainsString('hidden', json_encode($report));
    }

    public function test_error_and_grouped_responses_are_never_cached_or_repeated_in_the_error_message(): void
    {
        Http::fake([self::URL => Http::sequence()->push('hidden-response', 429)
            ->push([['metricName' => 'Traffic', 'information' => [['totalSessionCount' => 15], ['totalSessionCount' => 5]]]])
            ->push([$this->block('Traffic', ['totalSessionCount' => 0])])]);
        $reader = app(ToolInsights::class);
        for ($i = 0; $i < 2; $i++) {
            try {
                $reader->clarityReport('hidden-token', 3);
                $this->fail('An invalid dashboard was accepted');
            } catch (WorkUnavailable $e) {
                $this->assertStringNotContainsString('hidden', $e->getMessage());
            }
        }
        $this->assertSame('0', $reader->clarityReport('hidden-token', 3)['metrics'][0]['value']);
        Http::assertSentCount(3);
    }
}
