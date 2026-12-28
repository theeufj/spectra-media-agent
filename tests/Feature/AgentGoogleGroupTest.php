<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentGoogleAuthorization;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\DirectAdAccess;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentGoogleGroupTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPES = [
        'ga4' => 'https://www.googleapis.com/auth/analytics.readonly',
        'search_console' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'gtm' => 'https://www.googleapis.com/auth/tagmanager.readonly',
        'google_ads' => 'https://www.googleapis.com/auth/adwords',
    ];

    private const RESOURCES = [
        'ga4' => 'properties/456',
        'search_console' => 'sc-domain:example.test',
        'gtm' => 'accounts/1/containers/2',
        'google_ads' => '1234567890',
    ];

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const PROPERTIES = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries';

    private const GA4_REPORT = 'https://analyticsdata.googleapis.com/v1beta/properties/456:runReport';

    private const SITES = 'https://www.googleapis.com/webmasters/v3/sites';

    private const CONTAINERS = 'https://tagmanager.googleapis.com/tagmanager/v2/accounts';

    private const ADS = 'https://googleads.googleapis.com/v26/customers';

    private const ADVERTISER = ['id' => '1234567890', 'manager' => false, 'testAccount' => false, 'status' => 'ENABLED', 'descriptiveName' => 'Shop'];

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 06:00 UTC'));
        Mail::fake();
        $this->owner = User::factory()->create();
        config([
            'agent_work.enabled' => true,
            'services.google.client_id' => 'legacy-client', 'services.google.ads_api_version' => 'V26',
            'services.agent_google_login' => ['client_id' => 'identity-client', 'client_secret' => 'identity-secret'],
            'services.agent_google' => ['client_id' => 'tools-client', 'client_secret' => 'tools-secret'],
            'services.agent_ads.google_ads' => [
                'client_id' => 'ads-client', 'client_secret' => 'ads-secret', 'reporting_enabled' => true,
                'test_owner_id' => (string) $this->owner->id,
            ],
            'googleads.mcc_customer_id' => null, 'googleads.mcc_refresh_token' => null,
        ]);
        $this->business = $this->workspace();
        $this->actingAs($this->owner);
        $this->post(route('agents.setup', $this->business), ['website' => '1.1.1.1', 'timezone' => 'UTC'])->assertSessionHasNoErrors();
        $this->business->refresh()->forceFill(['currency_code' => 'AUD'])->saveQuietly();
    }

    private function workspace(): Customer
    {
        $business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'tag_manager', 'paid_media_manager']);
        $business->users()->attach($this->owner, ['role' => 'owner']);

        return $business;
    }

    private function permissions(string ...$tools): array
    {
        $access = [];
        foreach ($tools as $tool) {
            $access[$tool] = ['recipientIds' => app(AgentTools::class)->recipientIds($this->business, $tool)];
        }

        return $access;
    }

    private function begin(array $tools): array
    {
        $response = $this->post(route('agents.google.group.start', $this->business), ['tools' => $tools, 'consent' => true])
            ->assertSessionHasNoErrors()->assertRedirect();
        $url = $response->headers->get('Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $auth);
        $ads = isset($tools['google_ads']);
        $this->assertSame('accounts.google.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame($ads ? 'ads-client' : 'tools-client', $auth['client_id']);
        $this->assertSame($ads ? route('agents.ads.callback', 'google_ads') : route('google.callback'), $auth['redirect_uri']);
        $this->assertSame('false', $auth['include_granted_scopes']);
        $this->assertSame('offline', $auth['access_type']);
        $this->assertSame('S256', $auth['code_challenge_method']);
        $this->assertEqualsCanonicalizing(array_values(array_intersect_key(self::SCOPES, $tools)), explode(' ', $auth['scope']));
        $this->assertStringNotContainsString('secret', $url);

        return $auth;
    }

    private function groupCallback(array $auth): TestResponse
    {
        return $this->get($auth['redirect_uri'].'?'.http_build_query(['state' => $auth['state'], 'code' => 'provider-code']));
    }

    private function discover(array $tools): array
    {
        $auth = $this->begin($tools);
        $this->groupCallback($auth)->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business))
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::TOKEN));
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'authorization_code'
            && $r['code'] === 'provider-code' && $r['redirect_uri'] === $auth['redirect_uri'] && $r['client_id'] === $auth['client_id']
            && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $auth['code_challenge']);
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()
            ->assertDontSee('private-refresh')->assertDontSee('private-access')->assertDontSee('ads-secret')
            ->assertDontSee('tools-secret')->viewData('page');
        $choices = $page['props']['choices'];
        $this->assertSame('google_group', $choices['tool']);
        $this->assertEqualsCanonicalizing(array_keys($tools), array_column($choices['sources'], 'tool'));
        $this->assertStringNotContainsString('credentials', json_encode($choices, JSON_THROW_ON_ERROR));

        return $choices;
    }

    private function select(array $choices, array $resources, ?Customer $workspace = null): TestResponse
    {
        return $this->post(route('agents.google.group.select', $workspace ?? $this->business), [
            'selection' => $choices['selection'], 'resources' => $resources,
        ]);
    }

    /** Consent and refresh responses deliberately return scopes in different orders. */
    private function google(array $approved, array $overrides = []): void
    {
        $scopes = array_intersect_key(self::SCOPES, array_flip($approved));
        Http::fake($overrides + [
            self::TOKEN => Http::sequence()->push([
                'refresh_token' => 'private-refresh', 'access_token' => 'private-access', 'scope' => implode(' ', array_reverse($scopes)),
            ])->push(['access_token' => 'fresh-access', 'refresh_token' => 'rotated-refresh', 'scope' => implode(' ', $scopes)])
                ->whenEmpty(Http::response(['access_token' => 'fresh-access', 'scope' => implode(' ', $scopes)])),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [
                ['property' => 'properties/456', 'displayName' => 'Shop'],
            ]]]]),
            self::GA4_REPORT => Http::response(['rows' => [['metricValues' => [['value' => '42'], ['value' => '37'], ['value' => '3']]]]]),
            self::SITES => Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:example.test', 'permissionLevel' => 'siteOwner']]]),
            self::SITES.'/sc-domain%3Aexample.test/searchAnalytics/query' => Http::response(['rows' => [[
                'clicks' => 6, 'impressions' => 100, 'ctr' => 0.06, 'position' => 5,
            ]]]),
            self::CONTAINERS => Http::response(['account' => [['path' => 'accounts/1']]]),
            self::CONTAINERS.'/1/containers' => Http::response(['container' => [['path' => 'accounts/1/containers/2', 'name' => 'Shop']]]),
            self::CONTAINERS.'/1/containers/2/versions:live' => Http::response([
                'container' => ['path' => 'accounts/1/containers/2'], 'containerVersionId' => '9', 'tag' => [['paused' => false]],
            ]),
            self::ADS.':listAccessibleCustomers' => Http::response(['resourceNames' => ['customers/1234567890']]),
            self::ADS.'/1234567890/googleAds:search' => Http::sequence()->push(['results' => [['customer' => self::ADVERTISER]]])
                ->push(['results' => [[
                    'customer' => self::ADVERTISER + ['currencyCode' => 'AUD', 'timeZone' => 'UTC'],
                    'segments' => ['date' => '2026-12-22'], 'metrics' => ['costMicros' => '9850000', 'clicks' => '31', 'conversions' => 2],
                ]]]),
        ]);
    }

    public function test_one_authorisation_connects_all_four_tools_and_preserves_each_recipient_list_during_reads(): void
    {
        $tools = $this->permissions('ga4', 'gtm', 'google_ads');
        $hires = $this->business->agentHires()->orderBy('id')->get()->keyBy('role');
        $tools['search_console'] = ['insights' => true, 'insightIds' => $hires->pluck('uuid')->all()];
        $this->google(array_keys($tools));
        $choices = $this->discover($tools);
        foreach ($choices['sources'] as $source) {
            $this->assertNull($source['error']);
            $this->assertSame([self::RESOURCES[$source['tool']]], array_column($source['resources'], 'id'));
            $this->assertSame($source['tool'] === 'search_console', $source['insights']);
        }
        $this->assertFalse(AgentToolGrant::exists());
        $this->select($choices, self::RESOURCES)->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
        $grants = AgentToolGrant::forCustomer($this->business)->get()->keyBy('tool');
        $this->assertCount(4, $grants);
        $authorization = AgentGoogleAuthorization::forCustomer($this->business)->sole();
        $this->assertSame($this->owner->id, $authorization->user_id);
        $this->assertStringNotContainsString('private-refresh', $authorization->getRawOriginal('credentials'));
        foreach (self::RESOURCES as $tool => $id) {
            $this->assertSame($id, $grants[$tool]->resource_id);
            $this->assertSame($authorization->id, $grants[$tool]->google_authorization_id);
            $this->assertArrayNotHasKey('refresh_token', $grants[$tool]->credentials);
            $this->assertStringNotContainsString('private-refresh', $grants[$tool]->getRawOriginal('credentials'));
        }
        $this->assertSame([$hires['paid_media_manager']->id], $grants['google_ads']->hire_ids);
        $this->assertSame([$hires['tag_manager']->id], $grants['gtm']->hire_ids);
        $this->assertSame($hires->values()->modelKeys(), $grants['search_console']->hire_ids);
        $this->assertSame($hires->values()->modelKeys(), $grants['ga4']->hire_ids);
        $reader = app(GoogleToolReader::class);
        $this->assertSame(42, $reader->ga4($grants['ga4'], '2026-12-16', '2026-12-22')['sessions']);
        $this->assertSame(6, $reader->searchConsole($grants['search_console'], '2026-12-16', '2026-12-22')['clicks']);
        $this->assertSame(1, $reader->gtm($grants['gtm'])['tags']);
        $csv = app(DirectAdAccess::class)->export($this->business, $hires['paid_media_manager'], $grants['google_ads'], 'current');
        $this->assertStringContainsString('2026-12-22,9.85,31,2.00', $csv);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token'
            && $r['refresh_token'] === 'private-refresh');
        $this->assertCount(3, Http::recorded(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token'
            && $r['refresh_token'] === 'rotated-refresh'));
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TOKEN && ($r['client_id'] !== 'ads-client' || $r['client_secret'] !== 'ads-secret'));
        Http::assertSent(fn (Request $r) => $r->url() === self::GA4_REPORT && $r->hasHeader('Authorization', 'Bearer fresh-access'));
        Http::assertSent(fn (Request $r) => $r->url() === self::ADS.'/1234567890/googleAds:search' && $r->hasHeader('Authorization', 'Bearer fresh-access'));
    }

    public function test_one_review_triggers_one_paid_media_report_with_analytics_and_direct_ads(): void
    {
        $this->google(['ga4', 'google_ads']);
        $choices = $this->discover($this->permissions('ga4', 'google_ads'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'google_ads' => self::RESOURCES['google_ads']])
            ->assertSessionHasNoErrors();
        $hire = $this->business->agentHires()->where('role', 'paid_media_manager')->sole();
        $this->assertSame(['ga4', 'google_ads'], array_keys($hire->settings['tool_ids']));
        $item = $hire->workItems()->sole();
        $this->assertSame('queued', $item->status);
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status);
        $report = json_encode($item->events()->where('event', 'completed')->sole()->evidence, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('GA4 sessions', $report);
        $this->assertStringContainsString('9.85', $report);
        $this->assertStringNotContainsString('private-', $report);
        $this->assertStringNotContainsString('rotated-refresh', $report);
        Http::assertNotSent(fn (Request $r) => $r->hasHeader('login-customer-id') || str_contains($r->url(), 'mutate'));
    }

    private function runPaidMediaWithoutAdsRows(int $status): AgentWorkItem
    {
        $tools = app(AgentTools::class);
        $tools->grant($this->owner, $this->business, 'budget', 'budget', 'Daily budget', ['daily_budget' => '100.00']);
        $tools->grant($this->owner, $this->business, 'performance', 'export', 'Prior export',
            ['performance_csv' => "date,spend,clicks,conversions\n2026-12-22,789.23,12,1"]);
        $this->google(['ga4', 'google_ads'], [
            self::ADS.'/1234567890/googleAds:search' => Http::sequence()
                ->push(['results' => [['customer' => self::ADVERTISER]]])
                ->push($status === 200 ? ['results' => []] : ['error' => ['status' => 'PERMISSION_DENIED']], $status),
        ]);
        $choices = $this->discover($this->permissions('ga4', 'google_ads'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'google_ads' => self::RESOURCES['google_ads']])
            ->assertSessionHasNoErrors();
        $hire = $this->business->agentHires()->where('role', 'paid_media_manager')->sole();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));

        return $item->refresh();
    }

    public function test_no_google_ads_activity_preserves_analytics_without_using_saved_spend_or_budget_pacing(): void
    {
        $item = $this->runPaidMediaWithoutAdsRows(200);
        $this->assertSame('completed', $item->status);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $metrics = array_column($report['metrics'], 'value', 'label');
        $this->assertSame('42', $metrics['GA4 sessions']);
        foreach (['Recorded spend', 'Google Ads spend', 'Budget used', 'Cost per conversion'] as $label) {
            $this->assertArrayNotHasKey($label, $metrics);
        }
        $text = json_encode($report, JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('Google Ads', $text);
        $this->assertStringContainsStringIgnoringCase('No recorded activity', $text);
        $this->assertStringContainsString('14 completed days', $text);
        $this->assertStringNotContainsString('Could not read', $text);
        $this->assertStringNotContainsString('789.23', $text);
    }

    public function test_denied_google_ads_read_still_fails_even_with_analytics_and_a_saved_export(): void
    {
        $item = $this->runPaidMediaWithoutAdsRows(403);
        $this->assertSame('failed', $item->status);
        $this->assertSame('missing_spend', $item->failure['code']);
        $this->assertFalse($item->events()->where('event', 'completed')->exists());
    }

    public function test_group_selection_checks_the_selected_property_and_domain_before_work_runs(): void
    {
        $this->business->forceFill(['website' => 'https://shop.example.test'])->saveQuietly();
        $this->google(['ga4', 'search_console'], [
            'https://analyticsadmin.googleapis.com/v1beta/properties/456/dataStreams*' => Http::response([
                'dataStreams' => [['webStreamData' => ['defaultUri' => 'https://another.test/path?private-stream']]],
            ]),
        ]);
        $choices = $this->discover($this->permissions('ga4', 'search_console'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'search_console' => self::RESOURCES['search_console']])->assertSessionHasNoErrors();
        $tools = collect($this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('private-stream')
            ->viewData('page')['props']['tools'])->keyBy('key');
        $this->assertSame('mismatch', $tools['ga4']['website_check']['status']);
        $this->assertSame('matched', $tools['search_console']['website_check']['status']);
        $this->assertTrue($tools['ga4']['connected']);
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), '/dataStreams')));
        Http::assertNotSent(fn (Request $r) => $r->url() === self::GA4_REPORT);
    }

    public function test_a_narrowed_refresh_cannot_read_the_removed_tool_or_invalidate_a_sibling(): void
    {
        $this->google(['ga4', 'gtm'], [self::TOKEN => Http::sequence()
            ->push(['scope' => self::SCOPES['ga4'].' '.self::SCOPES['gtm'], 'access_token' => 'initial', 'refresh_token' => 'original'])
            ->push(['scope' => self::SCOPES['ga4'], 'access_token' => 'narrowed', 'refresh_token' => 'replacement'])
            ->push(['scope' => self::SCOPES['ga4'], 'access_token' => 'renewed'])]);
        $choices = $this->discover($this->permissions('ga4', 'gtm'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'gtm' => self::RESOURCES['gtm']])->assertSessionHasNoErrors();
        $reader = app(GoogleToolReader::class);
        try {
            $reader->gtm(AgentToolGrant::where('tool', 'gtm')->sole());
            $this->fail('A missing scope must stop the read.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('google_access', $e->issueCode);
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/versions:live'));
        $grant = AgentToolGrant::where('tool', 'ga4')->sole();
        $this->assertSame(42, $reader->ga4($grant, '2026-12-16', '2026-12-22')['sessions']);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'replacement');
    }

    public function test_later_consent_requests_only_new_permissions_and_preserves_the_first_authorization(): void
    {
        $this->google(['ga4'], [self::TOKEN => Http::sequence()
            ->push(['scope' => self::SCOPES['ga4'], 'access_token' => 'first', 'refresh_token' => 'first-refresh'])
            ->push(['scope' => self::SCOPES['search_console'].' '.self::SCOPES['google_ads'], 'access_token' => 'next', 'refresh_token' => 'next-refresh'])
            ->push(['scope' => self::SCOPES['ga4'], 'access_token' => 'analytics'])]);
        $first = $this->discover($this->permissions('ga4'));
        $this->select($first, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasNoErrors();
        $analytics = AgentToolGrant::sole();
        $next = $this->begin($this->permissions('search_console', 'google_ads'));
        $this->assertStringNotContainsString(self::SCOPES['ga4'], $next['scope']);
        $this->groupCallback($next)->assertSessionHasNoErrors();
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page');
        $this->select($page['props']['choices'], ['search_console' => self::RESOURCES['search_console'], 'google_ads' => self::RESOURCES['google_ads']])
            ->assertSessionHasNoErrors();
        $this->assertSame(3, AgentToolGrant::count());
        $this->assertSame(2, AgentGoogleAuthorization::count());
        $this->assertSame($analytics->google_authorization_id, $analytics->fresh()->google_authorization_id);
        $this->assertSame(42, app(GoogleToolReader::class)->ga4($analytics, '2026-12-16', '2026-12-22')['sessions']);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token'
            && $r['client_id'] === 'tools-client' && $r['refresh_token'] === 'first-refresh');
    }

    public function test_owner_returns_to_review_when_a_source_loses_its_last_recipient_while_at_google(): void
    {
        $auth = $this->begin($this->permissions('ga4', 'gtm'));
        $this->business->agentHires()->where('role', 'tag_manager')->update(['status' => 'paused']);
        $this->groupCallback($auth)->assertRedirect(route('agents.workspace', $this->business))->assertSessionHasErrors('google_access');
        Http::assertNothingSent();
    }

    public function test_tools_only_uses_the_dedicated_tools_client_and_keeps_omitted_and_unrelated_connections_intact(): void
    {
        $service = app(AgentTools::class);
        $previous = $service->grant($this->owner, $this->business, 'gtm', 'accounts/1/containers/7', 'Prior container',
            ['scope' => self::SCOPES['gtm'], 'portal_id' => 'tools-client', 'refresh_token' => 'old-gtm']);
        $unrelated = $service->grant($this->owner, $this->business, 'search_console', 'sc-domain:prior.test', 'Prior site',
            ['scope' => self::SCOPES['search_console'], 'portal_id' => 'tools-client', 'refresh_token' => 'old-search']);
        $tools = $this->permissions('ga4', 'gtm');
        $this->google(array_keys($tools));
        $choices = $this->discover($tools);
        $this->select($choices, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasNoErrors();
        $this->assertSame('old-gtm', $previous->fresh()->credentials['refresh_token']);
        $this->assertSame('old-search', $unrelated->fresh()->credentials['refresh_token']);
        $this->assertSame(3, AgentToolGrant::count());
        $grant = AgentToolGrant::where('tool', 'ga4')->sole();
        $this->assertSame(42, app(GoogleToolReader::class)->ga4($grant, '2026-12-16', '2026-12-22')['sessions']);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::TOKEN && ($r['client_id'] !== 'tools-client' || $r['client_secret'] !== 'tools-secret'));
        Http::assertNotSent(fn (Request $r) => $r->url() === self::SITES || str_starts_with($r->url(), self::ADS));
    }

    public function test_declined_scope_and_empty_container_list_each_show_an_error_without_blocking_analytics(): void
    {
        $this->google(['ga4', 'gtm'], [self::CONTAINERS => Http::response(['account' => []])]);
        $choices = $this->discover($this->permissions('ga4', 'gtm', 'search_console'));
        $sources = collect($choices['sources'])->keyBy('tool');
        foreach (['gtm', 'search_console'] as $key) {
            $this->assertNotEmpty($sources[$key]['error']);
            $this->assertSame([], $sources[$key]['resources']);
        }
        $this->assertNull($sources['ga4']['error']);
        Http::assertNotSent(fn (Request $r) => $r->url() === self::SITES);
        $this->select($choices, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasNoErrors();
        $this->assertSame('ga4', AgentToolGrant::sole()->tool);
        $this->assertSame(42, app(GoogleToolReader::class)->ga4(AgentToolGrant::sole(), '2026-12-16', '2026-12-22')['sessions']);
    }

    public function test_expanded_funnel_consent_is_isolated_to_the_selected_source(): void
    {
        $tools = $this->permissions('gtm');
        $tools['ga4'] = ['insights' => true, 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all(), 'funnel' => 'lead'];
        $this->google(array_keys($tools));
        $choices = $this->discover($tools);
        $sources = collect($choices['sources'])->keyBy('tool');
        $this->assertSame('lead', $sources['ga4']['funnel']);
        $this->assertNull($sources['gtm']['funnel']);
        $this->select($choices, array_intersect_key(self::RESOURCES, $tools))->assertSessionHasNoErrors();
        $this->assertSame('lead', AgentToolGrant::where('tool', 'ga4')->sole()->credentials['funnel']);
        $this->assertArrayNotHasKey('funnel', AgentToolGrant::where('tool', 'gtm')->sole()->credentials);
    }

    #[TestWith([self::SCOPES['ga4'].' https://www.googleapis.com/auth/analytics.edit'])]
    #[TestWith([self::SCOPES['ga4'].' '.self::SCOPES['google_ads']])]
    #[TestWith([self::SCOPES['gtm']])]
    #[TestWith([self::SCOPES['ga4'].' '.self::SCOPES['ga4']])]
    #[TestWith([null])]
    #[TestWith([[]])]
    #[TestWith([''])]
    #[TestWith([self::SCOPES['ga4'], false])]
    public function test_missing_unrequested_or_malformed_permissions_never_reach_discovery(mixed $scope, bool $refresh = true): void
    {
        Http::fake([self::TOKEN => Http::response([
            'scope' => $scope, 'access_token' => 'private-access', 'refresh_token' => $refresh ? 'private-refresh' : null,
        ])]);
        $this->groupCallback($this->begin($this->permissions('ga4', 'search_console')))->assertSessionHasErrors('google_access');
        Http::assertSentCount(1);
        $this->assertFalse(AgentToolGrant::exists());
        $this->assertFalse(AgentGoogleAuthorization::exists());
    }

    public function test_broader_refresh_scope_cannot_be_used_even_when_consent_was_valid(): void
    {
        $this->google(['ga4'], [self::TOKEN => Http::sequence()
            ->push(['scope' => self::SCOPES['ga4'], 'access_token' => 'private-access', 'refresh_token' => 'private-refresh'])
            ->push(['scope' => self::SCOPES['ga4'].' '.self::SCOPES['google_ads'], 'access_token' => 'too-broad'])]);
        $choices = $this->discover($this->permissions('ga4'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasNoErrors();
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->ga4(AgentToolGrant::sole(), '2026-12-16', '2026-12-22');
        } finally {
            Http::assertSentCount(3);
            Http::assertNotSent(fn (Request $r) => $r->url() === self::GA4_REPORT);
        }
    }

    public function test_selection_is_single_use_and_cannot_bind_another_workspace_or_an_unlisted_resource(): void
    {
        $other = $this->workspace();
        $this->actingAs($this->owner);
        $this->post(route('agents.setup', $other), ['website' => '8.8.8.8', 'timezone' => 'UTC'])->assertSessionHasNoErrors();
        $this->google(['ga4', 'gtm']);
        $choices = $this->discover($this->permissions('ga4', 'gtm'));
        $resources = ['ga4' => 'properties/456', 'gtm' => 'accounts/1/containers/2'];
        $this->select($choices, $resources, $other)->assertSessionHasErrors();
        $this->select($choices, ['gtm' => 'accounts/1/containers/777'] + $resources)->assertSessionHasErrors();
        $this->assertFalse(AgentToolGrant::exists());
        $this->assertFalse(AgentGoogleAuthorization::exists());
        $this->select($choices, $resources)->assertSessionHasNoErrors();
        $this->select($choices, $resources)->assertSessionHasErrors();
        $this->assertSame(2, AgentToolGrant::forCustomer($this->business)->count());
        $this->assertFalse(AgentToolGrant::forCustomer($other)->exists());
        $this->assertSame(1, AgentGoogleAuthorization::count());
    }

    public function test_cancelling_discards_the_review_and_its_credential_without_changing_existing_access(): void
    {
        $prior = app(AgentTools::class)->grant($this->owner, $this->business, 'gtm', 'accounts/1/containers/7', 'Existing',
            ['scope' => self::SCOPES['gtm'], 'portal_id' => 'tools-client', 'refresh_token' => 'old-gtm']);
        $this->google(['ga4', 'gtm']);
        $choices = $this->discover($this->permissions('ga4', 'gtm'));
        $hire = $this->business->agentHires()->where('role', 'tag_manager')->sole();
        $status = $hire->status;
        $hire->forceFill(['status' => 'paused'])->saveQuietly();
        $this->post(route('agents.google.group.cancel', $this->business), ['selection' => $choices['selection']])
            ->assertRedirect(route('agents.workspace', $this->business));
        $hire->forceFill(['status' => $status])->saveQuietly();
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page');
        $this->assertNull($page['props']['choices']);
        $this->select($choices, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasErrors('google_access');
        $this->assertTrue(AgentToolGrant::sole()->is($prior));
        $this->assertFalse(AgentGoogleAuthorization::exists());
    }

    public function test_changed_assignments_prevent_partial_group_writes(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-K6YKBRF4VG']);
        url()->useOrigin('https://sitetospend.com');
        url()->forceHttps();
        $this->withUnencryptedCookie('sts_analytics', 'v1.yes');
        $this->google(['search_console', 'ga4']);
        $choices = $this->discover($this->permissions('search_console', 'ga4'));
        app(WorkspaceInvitations::class)->addAgent($this->business, 'conversion_manager');
        $this->select($choices, ['search_console' => self::RESOURCES['search_console'], 'ga4' => self::RESOURCES['ga4']])
            ->assertSessionHasErrors()->assertSessionMissing('portal_milestone');
        $this->assertFalse(AgentToolGrant::exists());
        $this->assertFalse(AgentGoogleAuthorization::exists());
    }

    public function test_a_newer_connection_wins_over_stale_choices_in_every_tool_in_the_group(): void
    {
        $this->google(['ga4', 'gtm']);
        $choices = $this->discover($this->permissions('ga4', 'gtm'));
        $newer = app(AgentTools::class)->grant($this->owner, $this->business, 'gtm', 'accounts/1/containers/7', 'Newer',
            ['scope' => self::SCOPES['gtm'], 'portal_id' => 'tools-client', 'refresh_token' => 'newer-refresh']);
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'gtm' => self::RESOURCES['gtm']])->assertSessionHasErrors();
        $this->assertTrue(AgentToolGrant::sole()->is($newer));
        $this->assertFalse(AgentGoogleAuthorization::exists());
    }

    public function test_guest_non_owner_and_other_owner_cannot_use_the_reviewers_ads_consent(): void
    {
        $route = route('agents.google.group.start', $this->business);
        $data = ['tools' => $this->permissions('ga4', 'google_ads'), 'consent' => true];
        auth()->logout();
        $this->postJson($route, $data)->assertUnauthorized();
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'member']);
        $this->actingAs($other)->post($route, $data)->assertNotFound();
        $this->business->users()->updateExistingPivot($other, ['role' => 'owner']);
        $this->actingAs($other->fresh())->post($route, $data)->assertSessionHasErrors();
        $this->begin($this->permissions('ga4'));
        Http::assertNothingSent();
    }

    public function test_ad_gate_cannot_be_bypassed_by_a_group_already_in_progress(): void
    {
        $auth = $this->begin($this->permissions('ga4', 'google_ads'));
        config(['services.agent_ads.google_ads.test_owner_id' => (string) ($this->owner->id + 1)]);
        $this->groupCallback($auth)->assertSessionHasErrors('google_access');
        Http::assertNothingSent();
    }

    public function test_group_requires_consent_and_valid_recipient_lists_for_each_allowed_google_tool(): void
    {
        $route = route('agents.google.group.start', $this->business);
        $tools = $this->permissions('ga4', 'gtm');
        $this->post($route, ['tools' => $tools])->assertSessionHasErrors();
        foreach ([
            [], ['microsoft_ads' => ['recipientIds' => []]], ['gtm' => ['write' => true] + $tools['gtm']],
            ['ga4' => ['recipientIds' => []], 'gtm' => $tools['gtm']],
        ] as $invalid) {
            $this->post($route, ['tools' => $invalid, 'consent' => true])->assertSessionHasErrors();
        }
        Http::assertNothingSent();
    }

    public function test_group_callback_cannot_be_swapped_replayed_or_exchanged_after_client_change(): void
    {
        $tools = $this->permissions('ga4', 'google_ads');
        $auth = $this->begin($tools);
        $this->groupCallback(['state' => 'wrong'] + $auth)->assertForbidden();
        $this->groupCallback(['redirect_uri' => route('agents.ads.callback', 'microsoft_ads')] + $auth)->assertForbidden();
        Http::assertNothingSent();
        $this->google(array_keys($tools));
        $this->groupCallback($auth)->assertSessionHasNoErrors();
        $this->groupCallback($auth)->assertForbidden();
        $again = $this->begin($tools);
        config(['services.agent_ads.google_ads.client_id' => 'replacement-client']);
        $this->groupCallback($again)->assertSessionHasErrors('google_access');
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::TOKEN));
    }

    public function test_expired_authorisation_is_rejected_before_exchanging_the_code(): void
    {
        $auth = $this->begin($this->permissions('ga4', 'gtm'));
        $this->travel(11)->minutes();
        $this->groupCallback($auth)->assertSessionHasErrors('google_access');
        Http::assertNothingSent();
    }

    public function test_grouped_analytics_grant_never_refreshes_on_another_oauth_client(): void
    {
        $this->google(['ga4', 'google_ads']);
        $choices = $this->discover($this->permissions('ga4', 'google_ads'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4']])->assertSessionHasNoErrors();
        config(['services.agent_ads.google_ads.client_id' => 'replacement-client']);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->ga4(AgentToolGrant::sole(), '2026-12-16', '2026-12-22');
        } finally {
            $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::TOKEN));
        }
    }

    public function test_new_hire_can_receive_one_saved_source_without_another_google_prompt_or_access_to_the_other_source(): void
    {
        $this->business->agentHires()->update(['status' => 'paused']);
        $this->google(['ga4', 'google_ads']);
        $choices = $this->discover($this->permissions('ga4', 'google_ads'));
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'google_ads' => self::RESOURCES['google_ads']])
            ->assertSessionHasNoErrors();
        $authorization = AgentGoogleAuthorization::sole();
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $hire = $this->business->agentHires()->where('role', 'reporting_analyst')->sole();
        $service = app(AgentTools::class);
        $this->assertSame([], $service->forHire($hire, $this->business));
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page');
        $source = collect($page['props']['tools'])->sole('key', 'google_ads');
        $this->post(route('agents.tools.authorize', [$this->business, 'google_ads']), [
            'connection' => $source['connection'], 'recipientIds' => [$hire->uuid], 'consent' => true,
        ])->assertSessionHasNoErrors();

        $grants = $service->forHire($hire->refresh(), $this->business);
        $this->assertSame(['google_ads'], array_keys($grants));
        $this->assertSame($authorization->id, $grants['google_ads']->google_authorization_id);
        $this->assertSame([], AgentToolGrant::where('tool', 'ga4')->sole()->hire_ids);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->url() === self::TOKEN));
        $service->disconnect($this->owner, $this->business, 'ga4');
        $this->assertStringContainsString('2026-12-22,9.85,31,2.00',
            app(DirectAdAccess::class)->export($this->business, $hire, $grants['google_ads'], 'current'));
        $this->assertSame('rotated-refresh', $authorization->fresh()->credentials['refresh_token']);
    }

    public function test_paused_agents_get_no_access_and_disconnect_preserves_the_other_live_source(): void
    {
        $this->business->agentHires()->update(['status' => 'paused']);
        $this->google(['ga4', 'gtm']);
        $choices = $this->discover(['ga4' => ['recipientIds' => []], 'gtm' => ['recipientIds' => []]]);
        $this->select($choices, ['ga4' => self::RESOURCES['ga4'], 'gtm' => self::RESOURCES['gtm']])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->business->agentHires()->where('status', 'paused')->count());
        foreach (AgentToolGrant::all() as $grant) {
            $this->assertSame([], $grant->hire_ids);
        }
        $service = app(AgentTools::class);
        $service->disconnect($this->owner, $this->business, 'gtm');
        $this->assertSame(1, AgentGoogleAuthorization::count());
        $this->assertSame('ga4', AgentToolGrant::sole()->tool);
        $service->disconnect($this->owner, $this->business, 'ga4');
        $this->assertFalse(AgentGoogleAuthorization::exists());
    }
}
