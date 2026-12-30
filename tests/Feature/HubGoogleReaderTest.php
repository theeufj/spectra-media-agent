<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleReportingAccess;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Learn\HubSearchAccess;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class HubGoogleReaderTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const INSPECT = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    private const SEARCH = 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Asitetospend.com/searchAnalytics/query';

    private const ANALYTICS = 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport';

    private const URL = 'https://sitetospend.com/learn/faqs/how-do-i-connect';

    private const OTHER = 'https://sitetospend.com/learn/how-to/test';

    private const HEADERS = ['dimensionHeaders' => [['name' => 'landingPage']], 'metricHeaders' => [['name' => 'sessions']]];

    private bool $allowed = true;

    private function grant(string $tool = 'search_console'): AgentToolGrant
    {
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'test-secret']);
        $access = $this->createStub(HubSearchAccess::class);
        $access->method('allows')->willReturnCallback(fn () => $this->allowed);
        $this->instance(HubSearchAccess::class, $access);
        Mail::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['seo_auditor']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);

        return app(AgentTools::class)->grant($owner, $business, $tool, $tool === 'ga4' ? 'properties/123' : 'sc-domain:sitetospend.com', 'SiteToSpend', [
            'scope' => GoogleReportingAccess::SCOPES[$tool], 'refresh_token' => 'private-refresh',
        ]);
    }

    private function token(string $tool = 'search_console'): array
    {
        return [self::TOKEN => Http::response(['access_token' => 'private-token', 'scope' => GoogleReportingAccess::SCOPES[$tool]])];
    }

    public function test_search_uses_final_web_data_and_excludes_other_pages_and_missing_rows(): void
    {
        $grant = $this->grant();
        Http::fake($this->token() + [self::SEARCH => Http::sequence()->push(['rows' => [
            ['keys' => [self::URL], 'clicks' => 2, 'impressions' => 301, 'position' => 9.52],
            ['keys' => [self::OTHER], 'clicks' => 1, 'impressions' => 8, 'position' => 4],
        ]])->push(['responseAggregationType' => 'byPage'])->push(['rows' => [
            ['keys' => [self::URL], 'clicks' => 1],
        ]])]);
        $read = fn () => app(GoogleToolReader::class)->hubSearch($grant, '2026-11-01', '2026-11-07', [self::URL, self::URL.'-missing']);
        $this->assertSame([self::URL => ['clicks' => 2, 'impressions' => 301, 'position' => 9.52]], $read());
        $this->assertSame([], $read());
        Http::assertSent(fn (Request $request) => $request->url() === self::SEARCH && $request['dimensions'] === ['page']
            && $request['aggregationType'] === 'byPage' && $request['dataState'] === 'final' && $request['type'] === 'web'
            && $request['dimensionFilterGroups'][0]['filters'][0]['operator'] === 'includingRegex');
        $this->expectException(WorkUnavailable::class);
        $read();
    }

    public function test_only_organic_landing_paths_are_queried_and_incomplete_results_are_rejected(): void
    {
        $grant = $this->grant('ga4');
        Http::fake($this->token('ga4') + [self::ANALYTICS => Http::sequence()
            ->push(self::HEADERS + ['rowCount' => 1, 'rows' => [[
                'dimensionValues' => [['value' => '/learn/how-to/test']], 'metricValues' => [['value' => '19']],
            ]]])
            ->push(self::HEADERS)->push(self::HEADERS + ['metadata' => ['dataLossFromOtherRow' => true]])]);
        $read = fn () => app(GoogleToolReader::class)->hubOrganic($grant, '2026-11-01', '2026-11-07', [self::URL, self::OTHER]);
        $this->assertSame([self::OTHER => 19], $read());
        $this->assertSame([], $read());
        Http::assertSent(fn (Request $request) => $request->url() === self::ANALYTICS && $request['dimensions'] === [['name' => 'landingPage']]
            && $request['metrics'] === [['name' => 'sessions']] && $request['dimensionFilter']['andGroup']['expressions'] === [
                ['filter' => ['fieldName' => 'hostName', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'sitetospend.com']]],
                ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Organic Search']]],
                ['filter' => ['fieldName' => 'landingPage', 'inListFilter' => ['values' => ['/learn/faqs/how-do-i-connect', '/learn/how-to/test'], 'caseSensitive' => true]]],
            ]);
        $this->expectException(WorkUnavailable::class);
        $read();
    }

    public function test_each_index_verdict_is_distinct_from_a_failed_request_and_no_unrelated_google_data_is_stored(): void
    {
        $grant = $this->grant();
        $status = fn (string $verdict, array $extra = []) => ['inspectionResult' => [
            'indexStatusResult' => ['verdict' => $verdict, 'referringUrls' => ['private-data']] + $extra,
        ]];
        Http::fake($this->token() + [self::INSPECT => Http::sequence()
            ->push($status('PASS', ['coverageState' => 'Submitted and indexed', 'lastCrawlTime' => '2026-11-01T10:12:23Z']))
            ->push(['message' => 'private-error'], 503)->push($status('NEUTRAL'))
            ->push($status('FAIL'))->push($status('VERDICT_UNSPECIFIED'))]);
        $urls = [self::URL, self::OTHER, self::OTHER.'-a', self::OTHER.'-b', self::OTHER.'-c'];
        $checks = app(GoogleToolReader::class)->hubInspections($grant, $urls);
        $this->assertSame($urls, array_keys($checks));
        $this->assertSame(['indexed', 'error', 'excluded', 'excluded', 'unknown'], array_column($checks, 'indexing'));
        $this->assertSame('Submitted and indexed', $checks[self::URL]['reason']);
        $this->assertSame('2026-11-01T10:12:23Z', $checks[self::URL]['crawled']);
        $this->assertStringNotContainsString('private-', json_encode($checks));
        Http::assertSentCount(6);
        Http::assertSent(fn (Request $request) => $request->url() === self::INSPECT && $request['inspectionUrl'] === self::URL
            && $request['siteUrl'] === 'sc-domain:sitetospend.com');
    }

    #[TestWith([['https://example.com/learn/faqs/test']])]
    #[TestWith([[self::URL.'?key=private']])]
    #[TestWith([['https://sitetospend.com/learn/faqs/../admin']])]
    #[TestWith([['https://sitetospend.com/learn/service-faqs/advertising#question']])]
    #[TestWith([['https://sitetospend.com/learn/service-faqs/advertising/preview']])]
    #[TestWith([[self::URL, self::URL]])]
    #[TestWith([[]])]
    #[TestWith([null])]
    public function test_invalid_or_oversize_batches_never_reach_google(?array $urls): void
    {
        $grant = $this->grant();
        Http::fake();
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->hubInspections($grant, $urls ?? array_map(fn ($i) => self::URL.'-'.$i, range(1, 9)));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_inspections_allow_for_google_to_take_longer_than_five_seconds(): void
    {
        $grant = $this->grant();
        $timeouts = [];
        Http::globalMiddleware(function ($next) use (&$timeouts) {
            return function ($request, $options) use ($next, &$timeouts) {
                $timeouts[(string) $request->getUri()] = $options['timeout'];

                return $next($request, $options);
            };
        });
        Http::fake($this->token() + [self::INSPECT => Http::response([])]);
        app(GoogleToolReader::class)->hubInspections($grant, [self::URL]);
        $this->assertSame(15, $timeouts[self::INSPECT]);
        $this->assertSame(5, $timeouts[self::TOKEN]);
    }

    public function test_revoking_approval_mid_batch_stops_future_inspections_and_discards_results(): void
    {
        $grant = $this->grant();
        Http::fake($this->token() + [self::INSPECT => function () {
            $this->allowed = false;

            return Http::response(['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]]);
        }]);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->hubInspections($grant, [self::URL, self::OTHER]);
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_a_changed_approval_during_token_refresh_stops_the_organic_report(): void
    {
        $grant = $this->grant('ga4');
        Http::fake([self::TOKEN => function () {
            $this->allowed = false;

            return Http::response(['access_token' => 'private-token', 'scope' => GoogleReportingAccess::SCOPES['ga4']]);
        }]);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->hubOrganic($grant, '2026-11-01', '2026-11-07', [self::URL]);
        } finally {
            Http::assertSentCount(1);
        }
    }
}
