<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentGoogleAccessController;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentGoogleAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const GA4 = 'https://www.googleapis.com/auth/analytics.readonly';

    private const SEARCH = 'https://www.googleapis.com/auth/webmasters.readonly';

    private const GTM = 'https://www.googleapis.com/auth/tagmanager.readonly';

    private const PROPERTIES = 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries';

    private const SITES = 'https://www.googleapis.com/webmasters/v3/sites';

    private const CONTAINERS = 'https://tagmanager.googleapis.com/tagmanager/v2/accounts';

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'google-secret']);
        $this->withoutVite();
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'tag_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
    }

    public function test_read_only_consent_exchange_and_refresh_use_only_the_dedicated_client(): void
    {
        config(['services.agent_google.client_id' => 'portal-client', 'services.agent_google.client_secret' => 'portal-secret',
            'services.agent_google_login.client_id' => 'login-client', 'services.agent_google_login.client_secret' => 'login-secret']);
        Http::fake([
            self::TOKEN => Http::response($this->token(self::SEARCH)),
            self::SITES => Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:site.test', 'permissionLevel' => 'siteOwner']]]),
            self::SITES.'/sc-domain%3Asite.test/searchAnalytics/query' => Http::response(['rows' => [[
                'clicks' => 5, 'impressions' => 70, 'ctr' => 0.071, 'position' => 3.25,
            ]]]),
        ]);

        $auth = $this->begin('search_console', self::SEARCH);
        $this->assertSame('portal-client', $auth['client_id']);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'valid']))->assertSessionHasNoErrors();
        $this->post(route('agents.google.select', [$this->business, 'search_console']), [
            'resource_id' => 'sc-domain:site.test', 'selection' => $this->choices()['selection'],
        ])->assertSessionHasNoErrors();
        $grant = AgentToolGrant::sole();
        $this->assertSame('portal-client', $grant->credentials['portal_id']);
        $this->assertStringNotContainsString('portal-secret', json_encode($grant->credentials));
        $reader = app(GoogleToolReader::class);
        $this->assertSame(5, $reader->searchConsole($grant, '2026-01-01', '2026-01-07')['clicks']);
        foreach (['authorization_code', 'refresh_token'] as $type) {
            Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === $type
                && $r['client_id'] === 'portal-client' && $r['client_secret'] === 'portal-secret');
        }
        $this->assertSame('test-client', config('services.google.client_id'));

        // Mark the old resource for review. No refresh tokens cross OAuth projects.
        config(['services.agent_google.client_id' => '', 'services.agent_google.client_secret' => '',
            'services.agent_google_login.client_id' => '', 'services.agent_google_login.client_secret' => '']);
        $checklist = collect(app(AgentTools::class)->checklist($this->business));
        $this->assertFalse($checklist->firstWhere('key', 'search_console')['current']);
        $this->expectException(WorkUnavailable::class);
        try {
            $reader->searchConsole($grant, '2026-01-01', '2026-01-07');
        } finally {
            Http::assertSentCount(4);
        }
    }

    public function test_legacy_grants_and_pending_google_consent_cannot_cross_to_another_project(): void
    {
        $grant = app(AgentTools::class)->grant($this->owner, $this->business, 'ga4', 'properties/456', 'Site',
            ['refresh_token' => 'private-refresh', 'scope' => self::GA4]);
        $auth = $this->begin('ga4', self::GA4);
        $this->assertSame('test-client', $auth['client_id']);
        config(['services.agent_google.client_id' => 'portal-client', 'services.agent_google.client_secret' => 'portal-secret',
            'services.agent_google_login.client_id' => 'login-client', 'services.agent_google_login.client_secret' => 'login-secret']);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'old']))->assertSessionHasErrors('google_access');

        foreach ([['portal-client', ''], ['', 'portal-secret'], ['', ''], ['login-client', 'portal-secret']] as [$id, $secret]) {
            config(['services.agent_google.client_id' => $id, 'services.agent_google.client_secret' => $secret]);
            $this->post(route('agents.google.start', [$this->business, 'ga4']))->assertSessionHasErrors('google_access');
        }
        config(['services.agent_google.client_id' => 'portal-client', 'services.agent_google.client_secret' => 'portal-secret',
            'services.agent_google_login.client_id' => 'login-client', 'services.agent_google_login.client_secret' => 'login-secret']);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->ga4($grant, '2026-01-01', '2026-01-07');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_only_the_selected_analytics_property_can_be_read_and_disconnect_blocks_a_queued_snapshot(): void
    {
        $auth = $this->begin('ga4', self::GA4);
        $report = 'https://analyticsdata.googleapis.com/v1beta/properties/456:runReport';
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['nextPageToken' => 'next1']),
            self::PROPERTIES.'?pageToken=next1' => Http::response(['accountSummaries' => [['propertySummaries' => [
                ['property' => 'properties/456', 'displayName' => 'Site'],
                ['property' => 'properties/123', 'displayName' => 'Other'],
            ]]]]),
            $report => Http::response(['rows' => [['metricValues' => [['value' => '34'], ['value' => '31'], ['value' => '2.5']]]]]),
        ]);
        $callback = route('google.callback', ['state' => $auth['state'], 'code' => 'good']);
        $this->get($callback)->assertRedirect(route('agents.workspace', $this->business))->assertSessionHasNoErrors();
        $this->get($callback)->assertForbidden();
        $this->assertAuthenticatedAs($this->owner);
        $this->assertDatabaseCount('agent_tool_grants', 0);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'authorization_code'
            && $r['code'] === 'good' && $r['redirect_uri'] === route('google.callback')
            && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $auth['code_challenge']);
        $choices = $this->choices();
        $this->assertSame([['id' => 'properties/456', 'name' => 'Site'], ['id' => 'properties/123', 'name' => 'Other']], $choices['resources']);
        $this->assertArrayNotHasKey('credentials', $choices);
        $this->get(route('agents.workspace', $this->business))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('choices.resources.0.id', 'properties/456')->missing('choices.credentials'))
            ->assertDontSee('private-refresh')->assertDontSee('private-access')->assertDontSee('google-secret');
        $this->assertFalse($choices['insights']);
        $this->assertNull($choices['funnel']);
        $data = ['resource_id' => 'properties/456', 'selection' => $choices['selection'], 'name' => 'spoofed', 'write' => true,
            'insights' => true, 'funnel' => 'lead', 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all()];
        $route = route('agents.google.select', [$this->business, 'ga4']);
        $this->post($route, ['resource_id' => 'properties/999'] + $data)->assertSessionHasErrors('resource_id');
        $this->post(route('agents.google.select', [$this->business, 'gtm']), $data)->assertSessionHasErrors('google_access');
        $this->post($route, $data)->assertSessionHasNoErrors();
        $this->post($route, $data)->assertSessionHasErrors('google_access');
        $grant = AgentToolGrant::sole();
        $this->assertSame('Site', $grant->resource_name);
        $this->assertSame(['scope' => self::GA4, 'refresh_token' => 'private-refresh'], $grant->credentials);
        $this->assertStringNotContainsString('private-refresh', $grant->getRawOriginal('credentials'));
        $this->assertArrayNotHasKey('credentials', $grant->toArray());
        $this->assertNull($this->choices());

        $reader = app(GoogleToolReader::class);
        $this->assertSame(['sessions' => 34, 'users' => 31, 'key_events' => 2.5], $reader->ga4($grant, '2026-01-01', '2026-01-07'));
        Http::assertSent(fn (Request $r) => $r->url() === $report && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer private-access')
            && $r['dateRanges'] === [['startDate' => '2026-01-01', 'endDate' => '2026-01-07']] && ! isset($r['dimensions']));
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'private-refresh');
        app(AgentTools::class)->disconnect($this->owner, $this->business, 'ga4');
        $this->expectException(WorkUnavailable::class);
        $reader->ga4($grant, '2026-01-01', '2026-01-07');
    }

    public function test_an_owner_can_connect_google_resources_before_assigning_agents_without_granting_future_access(): void
    {
        $this->business->agentHires()->delete();
        $this->post(route('agents.setup', $this->business), ['website' => 'https://1.1.1.1', 'timezone' => 'UTC'])
            ->assertSessionHasNoErrors();
        $this->business->refresh();
        Http::fake([
            self::TOKEN => Http::sequence()->push($this->token(self::GA4))->push($this->token(self::GTM))
                ->push($this->token(self::SEARCH))->push($this->token(self::SEARCH)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/456']]]]]),
            self::CONTAINERS => Http::response(['account' => [['path' => 'accounts/1']]]),
            self::CONTAINERS.'/1/containers' => Http::response(['container' => [['path' => 'accounts/1/containers/2', 'name' => 'Business', 'publicId' => 'GTM-A']]]),
            self::SITES => Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:site.test', 'permissionLevel' => 'siteOwner']]]),
            self::SITES.'/sc-domain%3Asite.test/searchAnalytics/query' => Http::response(['rows' => [[
                'clicks' => 5, 'impressions' => 70, 'ctr' => 0.071, 'position' => 3.25,
            ]]]),
        ]);
        foreach ([
            ['ga4', self::GA4, 'properties/456'],
            ['gtm', self::GTM, 'accounts/1/containers/2'],
            ['search_console', self::SEARCH, 'sc-domain:site.test'],
        ] as [$tool, $scope, $resource]) {
            $auth = $this->begin($tool, $scope, ['recipientIds' => []]);
            $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
            $choices = $this->choices();
            $this->assertFalse($choices['insights']);
            $this->assertSame([$resource], array_column($choices['resources'], 'id'));
            $this->post(route('agents.google.select', [$this->business, $tool]), [
                'resource_id' => $resource, 'selection' => $choices['selection'],
            ])->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
            $grant = AgentToolGrant::forCustomer($this->business)->where('tool', $tool)->sole();
            $this->assertSame([], $grant->hire_ids);
            $this->assertSame($resource, $grant->resource_id);
            $this->assertSame($scope, $grant->credentials['scope']);
            $this->assertArrayNotHasKey('insights', $grant->credentials);
            $this->assertArrayNotHasKey('recipientIds', $grant->credentials);
        }
        $this->assertFalse($this->business->agentHires()->exists());
        app(WorkspaceInvitations::class)->addAgent($this->business, 'seo_auditor');
        $hire = $this->business->agentHires()->sole();
        $this->assertSame('pending', $hire->status);
        $this->assertSame([], app(AgentTools::class)->forHire($hire, $this->business));
        Http::assertSentCount(7);
        Queue::assertNothingPushed();

        // Approving one saved Google resource leaves the other two private.
        $page = $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page');
        $source = collect($page['props']['tools'])->sole('key', 'search_console');
        $this->post(route('agents.tools.authorize', [$this->business, 'search_console']), [
            'connection' => $source['connection'], 'consent' => true, 'recipientIds' => [$hire->uuid],
        ])->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
        Http::assertSentCount(7);
        $grants = app(AgentTools::class)->forHire($hire->refresh(), $this->business);
        $this->assertSame(['search_console'], array_keys($grants));
        $this->assertSame('active', $hire->status);
        $result = app(GoogleToolReader::class)->searchConsole($grants['search_console'], '2026-01-01', '2026-01-07');
        $this->assertSame(5, $result['clicks']);
        Http::assertSentCount(9);
    }

    public function test_google_consent_with_paused_agents_is_owner_only_and_invalidated_by_an_assignment(): void
    {
        $this->business->agentHires()->update(['status' => 'paused']);
        $this->business->forceFill(['website' => 'https://1.1.1.1'])->saveQuietly();
        $url = route('agents.google.start', [$this->business, 'ga4']);
        $this->post($url)->assertNotFound();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, ['recipientIds' => []])->assertNotFound();
        $this->actingAs($this->owner);
        $auth = $this->begin('ga4', self::GA4, ['recipientIds' => []]);
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'unused']))->assertSessionHasErrors('google_access');
        $this->assertNull($this->choices());
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_a_new_agent_cannot_receive_a_google_resource_selected_from_an_empty_recipient_list(): void
    {
        $this->business->agentHires()->delete();
        $this->business->forceFill(['website' => 'https://1.1.1.1'])->saveQuietly();
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/456']]]]]),
        ]);
        $auth = $this->begin('ga4', self::GA4, ['recipientIds' => []]);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $selection = $this->choices()['selection'];
        app(WorkspaceInvitations::class)->addAgent($this->business, 'conversion_manager');
        $this->assertNull($this->choices());
        $this->post(route('agents.google.select', [$this->business, 'ga4']), [
            'resource_id' => 'properties/456', 'selection' => $selection,
        ])->assertSessionHasErrors('google_access');
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_an_expanded_only_hire_can_receive_exactly_the_analytics_consent_approved_before_google_sign_in(): void
    {
        $this->business->agentHires()->where('role', 'seo_auditor')->update(['role' => 'competitor_analyst']);
        $this->business->agentHires()->where('role', 'tag_manager')->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'competitor_analyst')->sole();
        $start = route('agents.google.start', [$this->business, 'ga4']);
        $this->post($start)->assertNotFound();
        $this->post($start, ['insights' => true])->assertSessionHasErrors('insightIds');
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/1']]]]]),
        ]);
        $auth = $this->begin('ga4', self::GA4, ['insights' => true, 'insightIds' => [$hire->uuid], 'funnel' => 'shop']);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good', 'funnel' => 'signup']))->assertSessionHasNoErrors();
        $choices = $this->choices();
        $this->assertTrue($choices['insights']);
        $this->assertSame('shop', $choices['funnel']);
        $this->assertArrayNotHasKey('insightIds', $choices);
        $this->assertArrayNotHasKey('sharing', $choices);
        $this->post(route('agents.google.select', [$this->business, 'ga4']), [
            'selection' => $choices['selection'], 'resource_id' => 'properties/1', 'insights' => false, 'funnel' => 'lead',
        ])->assertSessionHasNoErrors();
        $grant = AgentToolGrant::sole();
        $this->assertSame([$hire->id], $grant->hire_ids);
        $this->assertTrue($grant->credentials['insights']);
        $this->assertSame('shop', $grant->credentials['funnel']);
        $this->assertArrayNotHasKey('insightIds', $grant->credentials);
        Http::assertSentCount(2);
    }

    public function test_an_expanded_hire_change_invalidates_both_the_google_redirect_and_resource_picker(): void
    {
        Http::fake([
            self::TOKEN => Http::response($this->token(self::SEARCH)),
            self::SITES => Http::response(['siteEntry' => [['siteUrl' => 'sc-domain:site.test', 'permissionLevel' => 'siteOwner']]]),
        ]);
        $sharing = ['insights' => true, 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all()];
        $extra = $this->business->agentHires()->where('role', 'tag_manager');
        $auth = $this->begin('search_console', self::SEARCH, $sharing);
        $extra->update(['status' => 'paused']);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'unused']))->assertSessionHasErrors('google_access');
        Http::assertNothingSent();
        $this->post(route('agents.google.start', [$this->business, 'search_console']), $sharing)->assertSessionHasErrors('insights');

        $extra->update(['status' => 'pending']);
        $auth = $this->begin('search_console', self::SEARCH, $sharing);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $choices = $this->choices();
        $extra->update(['status' => 'paused']);
        $this->assertNull($this->choices());
        $this->post(route('agents.google.select', [$this->business, 'search_console']), [
            'selection' => $choices['selection'], 'resource_id' => 'sc-domain:site.test',
        ])->assertSessionHasErrors('google_access');
        $this->assertDatabaseCount('agent_tool_grants', 0);
    }

    public function test_the_google_flow_never_grants_access_from_a_different_user_expired_state_or_abandoned_consent(): void
    {
        $auth = $this->begin('ga4', self::GA4);
        $route = route('google.callback', ['state' => $auth['state'], 'code' => 'unused']);
        $this->actingAs(User::factory()->create())->get($route)->assertForbidden();
        $this->actingAs($this->owner)->get(route('google.callback', ['state' => 'agent-tool-invalid', 'code' => 'unused']))->assertForbidden();
        $this->travel(11)->minutes();
        $this->get($route)->assertSessionHasErrors('google_access');
        $auth = $this->begin('gtm', self::GTM);
        $this->get(route('google.callback', ['state' => $auth['state'], 'error' => 'access_denied']))->assertSessionHasErrors('google_access');
        $this->assertAuthenticatedAs($this->owner);
        $this->assertNull($this->choices());
        $this->assertDatabaseCount('agent_tool_grants', 0);
        Http::assertNothingSent();
    }

    public function test_resource_access_is_owner_only_assignment_bound_and_never_requests_advertising_or_write_scopes(): void
    {
        $route = route('agents.google.start', [$this->business, 'ga4']);
        $this->post(route('agents.google.start', [$this->business, 'google_ads']))->assertNotFound();
        $this->post(route('agents.google.start', [$this->business, 'clarity']))->assertNotFound();
        $this->business->agentHires()->where('role', 'tag_manager')->update(['status' => 'cancelled']);
        $this->post(route('agents.google.start', [$this->business, 'gtm']))->assertNotFound();
        $other = User::factory()->create();
        $this->actingAs($other)->post($route)->assertNotFound();
        $this->business->users()->attach($other, ['role' => 'member']);
        $this->post($route)->assertNotFound();
        $this->actingAs($this->owner);
        $auth = $this->begin('ga4', self::GA4);
        $this->business->users()->detach($this->owner);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'unused']))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_broader_scope_missing_refresh_and_malformed_google_responses_fail_closed(): void
    {
        $token = $this->token(self::GA4);
        Http::fake([self::TOKEN => Http::sequence()
            ->push($this->token(self::GA4.' https://www.googleapis.com/auth/analytics.edit'))
            ->push(['access_token' => 'private-access', 'scope' => self::GA4])
            ->push(['access_token' => $token['access_token'], 'refresh_token' => 'private-refresh'])
            ->push(['error' => 'private-google-failure'], 403)]);
        for ($i = 0; $i < 4; $i++) {
            $auth = $this->begin('ga4', self::GA4);
            $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasErrors('google_access');
            $this->assertNull($this->choices());
        }
        Http::assertSentCount(4);
        $this->assertDatabaseCount('agent_tool_grants', 0);
    }

    public function test_search_console_excludes_unverified_sites_and_never_returns_search_terms(): void
    {
        Http::fake([
            self::TOKEN => Http::response($this->token(self::SEARCH)),
            self::SITES => Http::response(['siteEntry' => [
                ['siteUrl' => 'https://other.test/', 'permissionLevel' => 'siteUnverifiedUser'],
                ['siteUrl' => 'sc-domain:site.test', 'permissionLevel' => 'siteOwner'],
            ]]),
            self::SITES.'/sc-domain%3Asite.test/searchAnalytics/query' => Http::response(['rows' => [[
                'clicks' => 16, 'impressions' => 100, 'ctr' => 0.16, 'position' => 3.25, 'keys' => ['sensitive'],
            ]]]),
        ]);
        $grant = $this->chooseOnlyResource('search_console', self::SEARCH, 'sc-domain:site.test');
        $reader = app(GoogleToolReader::class);
        $this->assertSame(['clicks' => 16, 'impressions' => 100, 'ctr_percent' => 16.0, 'average_position' => 3.25],
            $reader->searchConsole($grant, '2026-01-01', '2026-01-07'));
        $this->business->users()->detach($this->owner);
        $this->expectException(WorkUnavailable::class);
        $reader->searchConsole($grant, '2026-01-01', '2026-01-07');
    }

    public function test_tag_manager_reads_only_the_live_container_with_no_raw_tag_or_trigger_data(): void
    {
        $path = 'accounts/1/containers/2';
        $url = self::CONTAINERS.'/1/containers/2/versions:live';
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GTM)),
            self::CONTAINERS => Http::response(['account' => [['path' => 'accounts/1']]]),
            self::CONTAINERS.'/1/containers' => Http::response(['container' => [
                ['path' => $path, 'name' => 'Business', 'publicId' => 'GTM-A'],
                ['path' => 'accounts/3/containers/4', 'name' => 'Other'],
            ]]),
            $url => Http::sequence()
                ->push(['container' => ['path' => $path, 'publicId' => 'GTM-EXAMPLE'], 'containerVersionId' => '7',
                    'tag' => [['paused' => true, 'parameter' => 'private'], ['type' => 'tag']], 'trigger' => [['filter' => 'private']]])
                ->push(['container' => ['path' => $path, 'publicId' => 'unverified data'], 'containerVersionId' => '8']),
        ]);
        $grant = $this->chooseOnlyResource('gtm', self::GTM, $path);
        $this->assertSame(['version' => '7', 'tags' => 2, 'triggers' => 1, 'paused_tags' => 1, 'public_id' => 'GTM-EXAMPLE'], app(GoogleToolReader::class)->gtm($grant));
        $this->assertArrayNotHasKey('public_id', app(GoogleToolReader::class)->gtm($grant));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'tagmanager.googleapis.com') && $r->method() !== 'GET');
    }

    public function test_unselected_resources_expire_and_cannot_be_shared_with_other_workspaces(): void
    {
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/1']]]]]),
        ]);
        $auth = $this->begin('ga4', self::GA4);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $data = ['selection' => $this->choices()['selection'], 'resource_id' => 'properties/1'];
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->post(route('agents.google.select', [$other, 'ga4']), $data)->assertRedirect()->assertSessionHasErrors('google_access');
        $this->travel(11)->minutes();
        $this->assertNull($this->choices());
        $this->post(route('agents.google.select', [$this->business, 'ga4']), $data)->assertSessionHasErrors('google_access');
        $this->assertDatabaseCount('agent_tool_grants', 0);
    }

    public function test_a_grant_revoked_during_refresh_cannot_be_used_to_read_a_property(): void
    {
        $tools = app(AgentTools::class);
        $grant = $tools->grant($this->owner, $this->business, 'ga4', 'properties/456', 'Site',
            ['refresh_token' => 'private-refresh', 'scope' => self::GA4]);
        Http::fake([self::TOKEN => function () use ($tools) {
            $tools->disconnect($this->owner, $this->business, 'ga4');

            return Http::response($this->token(self::GA4));
        }]);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->ga4($grant, '2026-01-01', '2026-01-07');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_stale_consent_cannot_survive_changed_assignments_or_disconnected_grants(): void
    {
        $auth = $this->begin('ga4', self::GA4);
        $this->business->agentHires()->where('role', 'tag_manager')->update(['status' => 'paused']);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'unused']))->assertSessionHasErrors('google_access');
        Http::assertNothingSent();

        $tools = app(AgentTools::class);
        $tools->grant($this->owner, $this->business, 'ga4', 'properties/456', 'Site',
            ['refresh_token' => 'private-refresh', 'scope' => self::GA4]);
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/1']]]]]),
        ]);
        $auth = $this->begin('ga4', self::GA4);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $data = ['selection' => $this->choices()['selection'], 'resource_id' => 'properties/1'];
        $tools->disconnect($this->owner, $this->business, 'ga4');
        $this->assertNull($this->choices());
        $this->post(route('agents.google.select', [$this->business, 'ga4']), $data)->assertSessionHasErrors('google_access');
        $this->assertDatabaseCount('agent_tool_grants', 0);
    }

    public function test_impersonation_cannot_authorize_or_view_an_owners_resource_choices(): void
    {
        Http::fake([
            self::TOKEN => Http::response($this->token(self::GA4)),
            self::PROPERTIES => Http::response(['accountSummaries' => [['propertySummaries' => [['property' => 'properties/1']]]]]),
        ]);
        $auth = $this->begin('ga4', self::GA4);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $data = ['selection' => $this->choices()['selection'], 'resource_id' => 'properties/1'];
        $this->withSession(['impersonate_user_id' => $this->owner->id]);
        $this->assertNull($this->choices());
        $this->post(route('agents.google.select', [$this->business, 'ga4']), $data)->assertForbidden();
        $this->post(route('agents.google.start', [$this->business, 'ga4']))->assertForbidden();
        $this->assertDatabaseCount('agent_tool_grants', 0);
    }

    public function test_a_banned_owners_grant_stops_before_the_token_exchange(): void
    {
        $grant = app(AgentTools::class)->grant($this->owner, $this->business, 'ga4', 'properties/456', 'Site',
            ['refresh_token' => 'private-refresh', 'scope' => self::GA4]);
        $this->owner->update(['banned_at' => now()]);
        $this->expectException(WorkUnavailable::class);
        try {
            app(GoogleToolReader::class)->ga4($grant, '2026-01-01', '2026-01-07');
        } finally {
            Http::assertNothingSent();
        }
    }

    private function token(string $scope): array
    {
        return ['access_token' => 'private-access', 'refresh_token' => 'private-refresh', 'scope' => $scope];
    }

    private function begin(string $tool, string $scope, array $sharing = []): array
    {
        $response = $this->post(route('agents.google.start', [$this->business, $tool]), $sharing)->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
        $this->assertSame($scope, $parameters['scope']);
        $this->assertSame('false', $parameters['include_granted_scopes']);
        $this->assertSame('offline', $parameters['access_type']);
        $this->assertSame(route('google.callback'), $parameters['redirect_uri']);
        $this->assertSame('S256', $parameters['code_challenge_method']);
        $this->assertStringStartsWith('agent-tool-', $parameters['state']);

        return $parameters;
    }

    private function choices(): ?array
    {
        return app(AgentGoogleAccessController::class)->choices(request(), $this->business);
    }

    private function chooseOnlyResource(string $tool, string $scope, string $id): AgentToolGrant
    {
        $auth = $this->begin($tool, $scope);
        $this->get(route('google.callback', ['state' => $auth['state'], 'code' => 'good']))->assertSessionHasNoErrors();
        $choices = $this->choices();
        $this->assertSame([$id], array_column($choices['resources'], 'id'));
        $this->post(route('agents.google.select', [$this->business, $tool]), [
            'resource_id' => $id, 'selection' => $choices['selection'],
        ])->assertSessionHasNoErrors();

        return AgentToolGrant::sole();
    }
}
