<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Services\AgentWork\ClarityExport;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AgentClarityReportTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=3';

    private function grant(string $token, int $business = 1, int $owner = 2, bool $expanded = true): AgentToolGrant
    {
        $grant = new AgentToolGrant;
        $grant->customer_id = $business;
        $grant->user_id = $owner;
        $grant->credentials = ['token' => $token, 'insights' => $expanded];

        return $grant;
    }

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
        $report = app(ClarityExport::class)->read($this->grant('hidden-token'));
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
        $key = 'agent-clarity:v2:'.hash_hmac('sha256', '1:2:hidden-token', config('app.key'));
        $raw = Cache::get($key);
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('Clarity', $raw);
        $data = Crypt::decrypt($raw);
        $this->assertStringNotContainsString('hidden', json_encode($data, JSON_THROW_ON_ERROR));
        $this->assertSame($report['metrics'], $data['report']['metrics']);
        $this->travel(7)->hours();
        $this->assertNull(Cache::get($key));
        $this->assertSame(['collected_at' => $report['collected_at'], 'sessions' => 100], Crypt::decrypt(Cache::get($key.':history')));
        $this->travel(18)->hours();
        $this->assertNull(Cache::get($key.':history'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->url() === self::URL && $r->hasHeader('Authorization', 'Bearer hidden-token'));
    }

    public function test_snapshot_is_bound_to_owner_business_and_credential_and_cannot_validate_a_reconnect(): void
    {
        $responses = Http::sequence();
        foreach ([15, 16, 17, 18, 19] as $n) {
            $responses->push([$this->block('Traffic', ['totalSessionCount' => $n])]);
        }
        Http::fake([self::URL => $responses]);
        $reader = app(ClarityExport::class);
        $grant = $this->grant('token-a');
        $reader->validate('token-a', 1, 2, true);
        $first = $reader->read($grant);
        $this->assertSame('15', $first['metrics'][0]['value']);
        $this->assertSame($first, $reader->read($grant));
        $this->assertSame('16', $reader->read($this->grant('token-b'))['metrics'][0]['value']);
        $this->assertSame('17', $reader->read($this->grant('token-a', business: 8))['metrics'][0]['value']);
        $this->assertSame('18', $reader->read($this->grant('token-a', owner: 9))['metrics'][0]['value']);
        $reader->validate('token-a', 1, 2, true);
        $this->assertSame('19', $reader->read($grant)['metrics'][0]['value']);
        Http::assertSentCount(5);
    }

    public function test_rate_limit_is_shared_across_modes_and_only_dated_session_history_survives(): void
    {
        $this->freezeSecond();
        Http::fake([self::URL => Http::sequence()
            ->push([$this->block('Traffic', ['totalSessionCount' => 42]), $this->block('DeadClickCount', ['subTotal' => 14])])
            ->push('secret body', 429, ['Retry-After' => '7200'])
            ->push([$this->block('Traffic', ['totalSessionCount' => 61])])]);
        $reader = app(ClarityExport::class);
        $grant = $this->grant('private-token');
        $first = $reader->read($grant);
        $standard = $this->grant('private-token', expanded: false);
        $this->assertCount(1, $reader->read($standard)['metrics']);
        $this->assertSame([], $reader->read($standard)['findings']);
        $this->travel(6)->hours();
        $deferred = $reader->read($grant);
        $this->assertSame([], $deferred['metrics']);
        $this->assertSame(now()->utc()->addHours(2)->toIso8601ZuluString(), $deferred['retry_at']);
        $detail = $deferred['findings'][0]['detail'];
        $this->assertStringContainsString('42 sessions', $detail);
        $this->assertStringContainsString('historical', $detail);
        $this->assertStringContainsString($first['collected_at'], $detail);
        $this->assertStringNotContainsString('secret', $detail);
        $this->assertStringNotContainsString('click', $detail);
        try {
            $reader->validate('private-token', 1, 2, false);
            $this->fail('A throttled token must not be accepted');
        } catch (WorkUnavailable $e) {
            $this->assertStringContainsString('export limit', $e->getMessage());
        }
        $this->travel(119)->minutes();
        $this->assertSame($deferred, $reader->read($standard));
        Http::assertSentCount(2);
        $this->travel(2)->minutes();
        $this->assertSame('61', $reader->read($grant)['metrics'][0]['value']);
        Http::assertSentCount(3);
    }

    public function test_cold_rate_limit_respects_an_http_date_or_uses_the_six_hour_default_and_never_fakes_zero(): void
    {
        $this->freezeSecond();
        $until = now()->utc()->addHours(10);
        Http::fake([self::URL => Http::sequence()
            ->push('hidden', 429, ['Retry-After' => $until->format(DATE_RFC7231)])
            ->push('hidden', 429)]);
        $reader = app(ClarityExport::class);
        foreach (['first' => $until, 'second' => now()->utc()->addHours(6)] as $token => $retry) {
            $grant = $this->grant($token);
            $report = $reader->read($grant);
            $this->assertSame($retry->toIso8601ZuluString(), $report['retry_at']);
            $this->assertSame([], $report['metrics']);
            $this->assertSame($report, $reader->read($grant));
            $this->assertStringNotContainsString('sessions', $report['findings'][0]['detail']);
        }
        Http::assertSentCount(2);
    }

    public function test_revoked_token_does_not_fall_back_to_a_cached_observation(): void
    {
        Http::fake([self::URL => Http::sequence()->push([$this->block('Traffic', ['totalSessionCount' => 10])])
            ->push('private', 403)->push('private', 429)]);
        $reader = app(ClarityExport::class);
        $grant = $this->grant('token');
        $reader->read($grant);
        try {
            $reader->validate('token', 1, 2, true);
            $this->fail('The revoked token was accepted');
        } catch (WorkUnavailable $e) {
            $this->assertStringNotContainsString('private', $e->getMessage());
        }
        $this->assertStringNotContainsString('10 sessions', $reader->read($grant)['findings'][0]['detail']);
        Http::assertSentCount(3);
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
        $report = app(ClarityExport::class)->read($this->grant('token'));
        $this->assertSame(['10', '8', '1.5', '0'], array_column($report['metrics'], 'value'));
        $this->assertSame(['info'], array_column($report['findings'], 'severity'));
        $this->assertStringNotContainsString('hidden', json_encode($report));
    }

    public function test_error_and_grouped_responses_are_never_cached_or_repeated_in_the_error_message(): void
    {
        Http::fake([self::URL => Http::sequence()->push('hidden-response', 500)
            ->push([['metricName' => 'Traffic', 'information' => [['totalSessionCount' => 15], ['totalSessionCount' => 5]]]])
            ->push([$this->block('Traffic', ['totalSessionCount' => 0])])]);
        $reader = app(ClarityExport::class);
        for ($i = 0; $i < 2; $i++) {
            try {
                $reader->read($this->grant('hidden-token'));
                $this->fail('An invalid dashboard was accepted');
            } catch (WorkUnavailable $e) {
                $this->assertStringNotContainsString('hidden', $e->getMessage());
            }
        }
        $this->assertSame('0', $reader->read($this->grant('hidden-token'))['metrics'][0]['value']);
        Http::assertSentCount(3);
    }
}
