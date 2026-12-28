<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Marketing\PerformanceFollowUp;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\SharedToolRead;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Crawling\PublicWebsiteFetcher;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class AgentWebsiteCheckTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    private const STREAMS = 'https://analyticsadmin.googleapis.com/v1beta/properties/123/dataStreams*';

    private const REPORT = 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport';

    private const DEALS = 'https://api.hubapi.com/crm/v3/objects/deals/search';

    private const WRONG = ['webStreamData' => ['defaultUri' => 'https://www.papsnap.test/private?secret=hidden-path']];

    private const RIGHT = ['webStreamData' => ['defaultUri' => 'https://www.sitetospend.test']];

    private Customer $business;

    private User $owner;

    private AgentTools $tools;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'passport.private_key' => 'unused', 'passport.public_key' => 'unused', 'services.google.client_id' => 'client', 'services.google.client_secret' => 'secret']);
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['reporting_analyst', 'conversion_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->business->forceFill(['website' => 'https://sitetospend.test', 'timezone' => 'Australia/Sydney'])->saveQuietly();
        $this->actingAs($this->owner);
        $this->tools = app(AgentTools::class);
    }

    private function google(mixed $response, array $extras = []): void
    {
        Http::fake($extras + [
            self::TOKEN => Http::response(['scope' => self::SCOPE, 'access_token' => 'hidden-access', 'refresh_token' => 'hidden-refresh']),
            self::STREAMS => $response,
        ]);
    }

    private function grant(bool $expanded = false): AgentToolGrant
    {
        $access = $expanded ? ['insights' => true, 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all(), 'funnel' => 'lead'] : [];

        return $this->tools->grant($this->owner, $this->business, 'ga4', 'properties/123', 'hidden-label',
            $access + ['scope' => self::SCOPE, 'refresh_token' => 'hidden-refresh']);
    }

    private function runFor(AgentHire $hire): AgentWorkItem
    {
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));

        return $item->refresh();
    }

    public function test_onboarding_checks_only_the_selected_property_even_without_agents_and_keeps_metadata_private(): void
    {
        $this->business->agentHires()->delete();
        $this->google(Http::response(['dataStreams' => [self::WRONG]]), [
            'https://analyticsadmin.googleapis.com/v1beta/accountSummaries' => Http::response(['accountSummaries' => [['propertySummaries' => [
                ['property' => 'properties/123', 'displayName' => 'View'], ['property' => 'properties/456', 'displayName' => 'Other'],
            ]]]]),
        ]);
        $start = $this->post(route('agents.google.start', [$this->business, 'ga4']), ['recipientIds' => []])->assertRedirect();
        parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('google.callback', ['state' => $query['state'], 'code' => 'ok']))->assertSessionHasNoErrors();
        $workspace = route('agents.workspace', $this->business);
        $choices = $this->get($workspace)->viewData('page')['props']['choices'];
        $this->post(route('agents.google.select', [$this->business, 'ga4']), [
            'resource_id' => 'properties/123', 'selection' => $choices['selection'], 'website_check' => ['status' => 'matched'],
        ])->assertSessionHasNoErrors();
        $tools = $this->get($workspace)->assertOk()->assertDontSee('hidden-')->viewData('page')['props']['tools'];
        $ga4 = collect($tools)->sole('key', 'ga4');
        $this->assertSame('mismatch', $ga4['website_check']['status']);
        $this->assertStringContainsString('www.papsnap.test', $ga4['website_check']['message']);
        $this->assertStringContainsString('sitetospend.test', $ga4['website_check']['message']);
        $this->assertNotNull($ga4['website_check']['checked_at']);
        $grant = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame([], $grant->hire_ids);
        $this->assertNull($grant->last_read_at);
        $this->assertStringNotContainsString('papsnap', $grant->getRawOriginal('website_check'));
        $this->assertStringNotContainsString('hidden-', json_encode($grant->website_check));
        $this->assertArrayNotHasKey('website_check', $grant->toArray());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'dataStreams')));
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/123/dataStreams?') && $r->hasHeader('Authorization', 'Bearer hidden-access'));
        Queue::assertNothingPushed();
    }

    public function test_repeat_seo_audit_only_resolves_page_issues_and_keeps_both_website_warnings_in_mcp(): void
    {
        app(WorkspaceInvitations::class)->addAgent($this->business, 'seo_auditor');
        $this->google(Http::response(['dataStreams' => [self::WRONG]]), [
            $this->business->website => Http::sequence()
                ->push('<html><body><p>Local repairs</p></body></html>')
                ->push('<html><body><h1>Local repairs</h1></body></html>'),
        ]);
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->exactly(2))->method('getForAgent')
            ->with($this->business->website)->willReturnCallback(fn (string $url) => Http::get($url));
        $this->instance(PublicWebsiteFetcher::class, $fetcher);
        $this->grant();
        $this->tools->grant($this->owner, $this->business, 'search_console', 'sc-domain:other.test', 'Search', [
            'scope' => 'https://www.googleapis.com/auth/webmasters.readonly', 'refresh_token' => 'hidden-search',
        ]);

        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $reader = app(AgentReader::class);
        $first = $this->runFor($hire);
        $this->assertSame('completed', $first->status, json_encode($first->failure));
        $initial = $reader->report($hire);
        $this->assertContains('Main heading', array_column($initial['report']['findings'], 'title'));
        $this->assertTrue(app(AgentWork::class)->refreshInvitation($hire, $this->owner));
        $second = $this->runFor($hire);
        $this->assertSame('completed', $second->status, json_encode($second->failure));
        $latest = $reader->report($hire);
        $this->assertSame($second->uuid, $latest['work']['work_uuid']);
        foreach ([$initial, $latest] as $result) {
            $this->assertSame('mismatch', $result['work']['website_warnings']['ga4']);
            $this->assertSame('mismatch', $result['work']['website_warnings']['search_console']);
            $this->assertStringContainsString('Website mismatch. Excluded', $result['report']['summary']);
        }
        $this->assertStringContainsString('no longer raise concerns about main heading.', $latest['report']['summary']);
        $this->assertSame(1, substr_count(strtolower($latest['report']['summary']), 'website mismatch'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'analyticsdata.') || str_contains($r->url(), 'searchAnalytics'));
    }

    public function test_property_drift_excludes_cached_totals_funnel_and_follow_ups_and_an_outage_does_not_restore_them(): void
    {
        $this->google(Http::sequence()->push(['dataStreams' => [self::RIGHT]])->push(['dataStreams' => [self::WRONG]])
            ->push(['error' => 'hidden-details'], 503)->push(['dataStreams' => [self::RIGHT]]));
        $grant = $this->grant(true);
        $checks = app(WebsiteCheck::class);
        $checks->onboarding($this->business);
        $this->assertSame('matched', WebsiteCheck::saved($this->business, $grant->refresh())['status']);
        $period = now('Australia/Sydney')->subDay()->toDateString().':Australia/Sydney';
        app(SharedToolRead::class)->read($grant, $period, fn () => ['sessions' => 999, 'users' => 999, 'key_events' => 0]);
        $hire = $this->business->agentHires()->where('role', 'conversion_manager')->sole();
        $item = $this->runFor($hire);
        $this->assertSame('failed', $item->status);
        $this->assertSame('website_mismatch', $item->failure['code']);
        $this->assertTrue($item->hasIncompleteInputs());
        $this->assertSame('partial', $grant->refresh()->read_issue);
        $this->assertNull($grant->last_read_at);
        $this->assertSame('mismatch', app(AgentReader::class)->history($hire)['items'][0]['website_warnings']['ga4']);
        $latest = app(AgentReader::class)->report($hire);
        $this->assertNull($latest['report']);
        $this->assertSame('mismatch', $latest['failed_run']['website_warnings']['ga4']);
        $this->assertSame($item->uuid, $latest['failed_run']['work_uuid']);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'verify_key_event',
            ['metrics' => [['label' => 'GA4 sessions', 'value' => '999'], ['label' => 'GA4 key events', 'value' => '0']]]);
        $this->assertSame('needs_input', $result['status']);
        $this->assertSame([], $result['evidence']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'analyticsdata.'));
        $this->assertSame('matched', $checks->inspect($this->business, $grant->refresh())['status']);
    }

    public function test_mcp_investigation_keeps_hubspot_and_warns_about_unrelated_sites_without_exposing_hosts(): void
    {
        $this->google(Http::response(['dataStreams' => [self::WRONG]]), [
            self::DEALS => Http::response(['total' => 2, 'results' => []]),
        ]);
        $this->tools->grant($this->owner, $this->business, 'hubspot', 'hubspot', 'hidden-crm', ['token' => 'hidden-token']);
        $ids = $this->business->agentHires()->orderBy('id')->pluck('uuid')->all();
        $this->tools->grant($this->owner, $this->business, 'search_console', 'sc-domain:other.test', 'hidden-site', [
            'insights' => true, 'insightIds' => $ids, 'scope' => 'https://www.googleapis.com/auth/webmasters.readonly', 'refresh_token' => 'hidden-search',
        ]);
        $this->grant();
        $token = $this->postJson(route('agents.connections.tokens.store', $this->business), [
            'name' => 'Test', 'days' => 7, 'agents' => $ids, 'can_investigate' => true,
        ])->assertCreated()->json('token');
        Mail::fake(); // Ignore the fake invitation created in setUp.
        auth()->forgetGuards();
        $call = fn ($name, $arguments) => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => compact('name', 'arguments'),
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertDontSee('hidden-')->assertDontSee('papsnap')->assertDontSee('other.test')
            ->assertJsonPath('result.isError', false)->json('result.structuredContent');
        $start = $call('ask_marketing_manager', ['question' => 'Investigate our HubSpot pipeline and website conversions.']);
        $this->assertSame('running', $start['status']);
        foreach ($this->business->agentHires()->get() as $hire) {
            $item = $this->runFor($hire);
            $this->assertSame('completed', $item->status, json_encode($item->failure));
            $this->assertTrue($item->hasIncompleteInputs());
            $latest = $call('get_latest_report', ['agent_uuid' => $hire->uuid]);
            $this->assertSame('mismatch', $latest['work']['website_warnings']['ga4']);
            $this->assertSame('mismatch', $latest['work']['website_warnings']['search_console']);
            $this->assertSame(['HubSpot won deals' => '2'], array_column($latest['report']['metrics'], 'value', 'label'));
        }
        $answer = $call($start['next_call']['name'], $start['next_call']['arguments']);
        $this->assertContains('Google Analytics website mismatch', array_column($answer['findings'], 'title'));
        $this->assertContains('Search Console website mismatch', array_column($answer['findings'], 'title'));
        $this->assertStringNotContainsString('GA4 sessions', json_encode($answer));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'analyticsdata.') || str_contains($r->url(), 'searchAnalytics'));
        Mail::assertNothingSent();
    }

    public function test_late_metadata_cannot_replace_a_newer_mismatch_or_leak_to_a_different_business(): void
    {
        $grant = $this->grant();
        $checks = app(WebsiteCheck::class);
        $other = Customer::factory()->create();
        $this->assertNull($checks->inspect($other, $grant));
        Http::assertNothingSent();

        $this->google(Http::sequence()->push(['dataStreams' => [self::WRONG]])->push(['dataStreams' => [self::RIGHT]]));
        $this->travel(1)->minute();
        $checks->onboarding($this->business);
        $this->travelBack();
        $this->assertSame('mismatch', $checks->inspect($this->business, $grant)['status']);
        $this->assertSame('mismatch', WebsiteCheck::saved($this->business, $grant->refresh())['status']);
        $this->business->website = 'https://another.test';
        $this->assertSame('unverified', WebsiteCheck::saved($this->business, $grant)['status']);
    }

    public function test_app_streams_warn_of_mixed_totals_without_masking_a_website_mismatch(): void
    {
        $this->google(Http::sequence()
            ->push(['dataStreams' => [self::RIGHT, ['type' => 'IOS_APP_DATA_STREAM']]])
            ->push(['dataStreams' => [['type' => 'ANDROID_APP_DATA_STREAM'], self::WRONG]]));
        $grant = $this->grant();
        $checks = app(WebsiteCheck::class);
        $first = $checks->inspect($this->business, $grant);
        $this->assertSame('mixed', $first['status']);
        $this->assertStringContainsString('app activity', $first['message']);
        $this->assertSame('mismatch', $checks->inspect($this->business, $grant)['status']);
    }

    public function test_multiple_pages_and_incomplete_metadata_yield_cautions_not_false_matches(): void
    {
        $this->google(Http::sequence()
            ->push(['dataStreams' => [self::WRONG], 'nextPageToken' => 'second/page'])
            ->push(['dataStreams' => [self::RIGHT]])
            ->push(['error' => 'hidden-provider-message'], 403), [
                self::REPORT => Http::response(['rows' => [['metricValues' => [['value' => '51'], ['value' => '31'], ['value' => '0']]]]]),
            ]);
        $this->grant();
        foreach (['mixed', 'unverified'] as $i => $status) {
            $hire = $this->business->agentHires()->orderBy('id')->get()[$i];
            $this->assertSame('completed', $this->runFor($hire)->status);
            $report = app(AgentReader::class)->report($hire);
            $this->assertSame($status, $report['work']['website_warnings']['ga4']);
            $this->assertStringNotContainsString('hidden-', json_encode($report));
            $this->assertStringNotContainsString('papsnap', json_encode($report));
            $this->assertSame('51', array_column($report['report']['metrics'], 'value', 'label')['GA4 sessions']);
        }
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '&pageToken=second%2Fpage'));
    }
}
