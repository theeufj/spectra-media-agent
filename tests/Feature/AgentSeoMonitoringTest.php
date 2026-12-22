<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\SeoAuditor;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\SEO\SearchConsoleService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentSeoMonitoringTest extends TestCase
{
    use DatabaseTransactions;

    private const SITE = 'https://www.example.com/';

    private const URL = self::SITE.'repairs/brakes';

    private const PROPERTY = 'sc-domain:example.com';

    private const GOOGLE_SITE = 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aexample.com';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const INSPECTION = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_work.enabled' => true, 'agent_work.customer_ids' => [],
            'services.google.client_id' => 'client', 'services.google.client_secret' => 'secret',
            'services.gtm.platform_refresh_token' => 'refresh',
        ]);
        $this->business = Customer::factory()->createQuietly([
            'website' => self::URL, 'advertising_enabled' => false, 'is_sandbox' => false,
        ]);
    }

    private function inspect(string $head = '', bool $search = false, string $robots = ''): array
    {
        $hire = new AgentHire;
        $hire->customer_id = $this->business->id;
        $hire->settings = ['url' => self::URL, 'monitor' => true, 'search_console' => $search];
        $page = PublicPage::fromHtml("<html><head>{$head}</head><body><h1>Brakes</h1><a href='/'>Visit the workshop</a></body></html>", self::URL, $robots);

        return app(SeoAuditor::class)->inspectPage($hire, $page);
    }

    private function binding(): void
    {
        $this->business->forceFill([
            'search_console_property' => self::PROPERTY,
            'search_console_verified_host' => 'www.example.com',
            'search_console_verified_at' => now(),
        ])->saveQuietly();
    }

    private function google(array $fakes = []): void
    {
        Http::fake($fakes + [
            self::TOKEN => Http::response(['access_token' => 'managed-token']),
            self::GOOGLE_SITE => Http::response(['siteUrl' => self::PROPERTY, 'permissionLevel' => 'siteFullUser']),
            self::INSPECTION => Http::response(['inspectionResult' => ['indexStatusResult' => [
                'verdict' => 'PASS', 'googleCanonical' => self::URL,
            ]]]),
            self::GOOGLE_SITE.'/searchAnalytics/query' => Http::response(['rows' => [
                ['keys' => [self::URL], 'clicks' => 8.0, 'impressions' => 245],
            ]]),
        ]);
    }

    private function args(): array
    {
        return ['business' => $this->business->uuid, 'property' => self::PROPERTY, '--confirm-ownership' => true];
    }

    public function test_monitored_settings_delegate_to_shared_scope_and_skip_unrequested_google_checks(): void
    {
        Http::fake();
        $this->binding();
        $settings = app(SeoAuditor::class)->settings([
            'url' => 'https://1.1.1.1/', 'monitor' => true, 'paths' => "/repairs/*\n/contact",
            'page_limit' => 4, 'rendered' => false,
        ]);
        $this->assertTrue($settings['monitor']);
        $this->assertFalse($settings['search_console']);
        $first = $this->inspect('<meta name="GooGlebOT" content="NOINDEX,follow">');
        $this->assertIsInt($first['score']);
        $this->assertSame('Unknown', $first['indexing']);
        $this->assertNull($first['clicks']);
        $this->assertNotContains('google_indexed', $first['checks']);
        $this->assertContains('page_title', array_column($first['issues'], 'code'));
        $this->assertContains('indexing_restriction', array_column($first['issues'], 'code'));
        $second = $this->inspect('<title>Brake repairs in Melbourne for bicycles</title><link rel="canonical" href="brakes">');
        $this->assertContains('page_title', $second['checks']);
        $this->assertNotContains('page_title', array_column($second['issues'], 'code'));
        $this->assertNotContains('canonical', array_column($second['issues'], 'code'));
        $this->assertNotContains('indexing_restriction', array_column($second['issues'], 'code'));
        $this->assertContains('indexing_restriction', array_column($this->inspect(robots: 'googlebot: none')['issues'], 'code'));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    #[TestWith([''])]
    #[TestWith(['<link rel="canonical" href="">'])]
    #[TestWith(['<link rel="canonical" href="/repairs/brakes"><link rel="canonical" href="/elsewhere">'])]
    #[TestWith(['<link rel="CANONICAL" href="javascript:void(0)">'])]
    #[TestWith(['<link rel="alternate canonical" href="https://other.example/?id=PRIVATE">'])]
    #[TestWith(['<base href="https://other.example/"><link rel="canonical" href="/repairs/brakes">'])]
    public function test_canonical_issues_never_expand_scope_or_publish_sensitive_targets(string $head): void
    {
        Http::fake();
        $result = $this->inspect($head);
        $issues = array_column($result['issues'], 'code');
        $this->assertSame(1, array_count_values($issues)['canonical']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertEmpty(array_diff($issues, $result['checks']));
        Http::assertNothingSent();
    }

    #[TestWith(['<title>Brake repairs in Melbourne for bicycles</title><title>Extra</title>', 'warning'])]
    #[TestWith(['<svg><title>Brake repairs in Melbourne for bicycles</title></svg>', 'critical'])]
    public function test_only_a_single_document_title_counts_as_an_appropriate_title(string $head, string $severity): void
    {
        $titles = collect($this->inspect($head)['issues'])->where('code', 'page_title');
        $this->assertCount(1, $titles);
        $this->assertSame($severity, $titles->first()['severity']);
    }

    public function test_unreadable_body_does_not_close_previous_findings(): void
    {
        $hire = new AgentHire;
        $hire->customer_id = $this->business->id;
        $hire->settings = ['url' => self::URL, 'monitor' => true];
        $this->expectException(WorkUnavailable::class);
        app(SeoAuditor::class)->inspectPage($hire, PublicPage::fromHtml('<body><script>activate()</script></body>', self::URL));
    }

    public function test_verified_property_binding_is_exact_and_does_not_provision_tags_or_issue_remote_writes(): void
    {
        $this->google();
        $this->artisan('agents:bind-search-console', $this->args())->assertSuccessful();
        $this->assertSame(self::PROPERTY, $this->business->refresh()->search_console_property);
        $this->assertSame('www.example.com', $this->business->search_console_verified_host);
        $this->assertNotNull($this->business->search_console_verified_at);
        $this->assertNull($this->business->gtm_container_id);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === self::GOOGLE_SITE && $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer managed-token'));
        Queue::assertNothingPushed();
    }

    public function test_platform_access_alone_is_insufficient_and_other_hosts_are_rejected_before_network_requests(): void
    {
        $this->google();
        $this->artisan('agents:bind-search-console', ['--confirm-ownership' => false] + $this->args())->assertFailed();
        $this->artisan('agents:bind-search-console', ['property' => 'https://example.com/'] + $this->args())->assertFailed();
        $this->artisan('agents:bind-search-console', ['property' => 'sc-domain:other.example'] + $this->args())->assertFailed();
        $this->assertSame('Unknown', $this->inspect(search: true)['indexing']);
        config(['agent_work.enabled' => false]);
        $this->artisan('agents:bind-search-console', $this->args())->assertFailed();
        $this->assertNull($this->business->refresh()->search_console_verified_at);
        Http::assertNothingSent();
    }

    public function test_binding_is_blocked_on_conflicting_customer_even_after_soft_delete(): void
    {
        $this->google();
        $other = Customer::factory()->createQuietly(['website' => self::SITE]);
        $other->forceFill(['search_console_property' => self::PROPERTY, 'search_console_verified_host' => 'www.example.com'])->saveQuietly();
        $other->deleteQuietly();
        $this->artisan('agents:bind-search-console', $this->args())->assertFailed();
        $this->assertNull($this->business->refresh()->search_console_verified_at);
    }

    public function test_a_site_change_during_verification_never_grants_access(): void
    {
        $this->google([self::GOOGLE_SITE => function () {
            $this->business->forceFill(['website' => 'https://other.example'])->saveQuietly();

            return Http::response(['siteUrl' => self::PROPERTY, 'permissionLevel' => 'siteOwner']);
        }]);
        $this->artisan('agents:bind-search-console', $this->args())->assertFailed();
        $this->assertNull($this->business->refresh()->search_console_verified_at);
    }

    public function test_inspection_preserves_live_restrictions_separately_and_only_reads_matching_page_traffic(): void
    {
        $this->binding();
        $this->google();
        $result = $this->inspect('<meta name="robots" content="noindex">', true);
        $this->assertSame('Indexed', $result['indexing']);
        $this->assertSame(8, $result['clicks']);
        $this->assertSame(245, $result['impressions']);
        $this->assertContains('indexing_restriction', array_column($result['issues'], 'code'));
        $this->assertContains('google_indexed', $result['checks']);
        $this->assertContains('google_canonical', $result['checks']);
        $this->assertNotContains('google_indexed', array_column($result['issues'], 'code'));
        Http::assertSentCount(4);
        Http::assertSent(fn ($request) => $request->url() === self::INSPECTION
            && $request['inspectionUrl'] === self::URL && $request['siteUrl'] === self::PROPERTY);
        Http::assertSent(fn ($request) => $request->url() === self::GOOGLE_SITE.'/searchAnalytics/query'
            && $request['dimensionFilterGroups'][0]['filters'][0] === ['dimension' => 'page', 'operator' => 'equals', 'expression' => self::URL]
            && $request['dataState'] === 'final' && $request['dimensions'] === ['page']);
    }

    public function test_a_failed_inspection_and_other_canonical_are_actionable_but_other_page_traffic_is_discarded(): void
    {
        $this->binding();
        $this->google([
            self::INSPECTION => Http::response(['inspectionResult' => ['indexStatusResult' => [
                'verdict' => 'FAIL', 'googleCanonical' => 'https://other.example/?private=SECRET',
            ]]]),
            self::GOOGLE_SITE.'/searchAnalytics/query' => Http::response(['rows' => [
                ['keys' => ['https://other.example/'], 'clicks' => 999],
            ]]),
        ]);
        $result = $this->inspect(search: true);
        $this->assertSame('Not indexed', $result['indexing']);
        $this->assertNull($result['clicks']);
        $this->assertNull($result['impressions']);
        $this->assertContains('google_indexed', array_column($result['issues'], 'code'));
        $this->assertContains('google_canonical', array_column($result['issues'], 'code'));
        $this->assertStringNotContainsString('SECRET', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_unverified_google_permissions_leave_indexing_unknown_without_resolving_google_issues(): void
    {
        $this->google([self::GOOGLE_SITE => Http::response(['siteUrl' => self::PROPERTY, 'permissionLevel' => 'siteUnverifiedUser'])]);
        $this->artisan('agents:bind-search-console', $this->args())->assertFailed();
        $this->binding();
        $result = $this->inspect(search: true);
        $this->assertSame('Unknown', $result['indexing']);
        $this->assertNotContains('google_indexed', $result['checks']);
        $this->assertNotContains('google_canonical', $result['checks']);
        Http::assertNotSent(fn ($request) => $request->url() === self::INSPECTION);
    }

    public function test_rebinding_to_a_sibling_host_during_an_inspection_discards_the_old_result(): void
    {
        $this->binding();
        $this->google([self::INSPECTION => function () {
            $this->business->forceFill(['website' => 'https://example.com/', 'search_console_verified_host' => 'example.com'])->saveQuietly();

            return Http::response(['inspectionResult' => ['indexStatusResult' => ['verdict' => 'PASS']]]);
        }]);
        $result = $this->inspect(search: true);
        $this->assertSame('Unknown', $result['indexing']);
        $this->assertNotContains('google_indexed', $result['checks']);
        Http::assertNotSent(fn ($request) => $request->url() === self::GOOGLE_SITE.'/searchAnalytics/query');
    }

    public function test_the_exact_page_filter_cannot_request_a_sibling_host(): void
    {
        $this->binding();
        $this->google();
        $performance = app(SearchConsoleService::class)->performance($this->business, 'page', 28, 1, 'https://sandbox.example.com/');
        $this->assertFalse($performance['success']);
        Http::assertNothingSent();
    }
}
