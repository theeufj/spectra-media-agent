<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleReportingAccess;
use App\Services\AgentWork\Marketing\PageFollowUp;
use App\Services\AgentWork\Pages\TagJourney;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PageFollowUpTest extends TestCase
{
    use DatabaseTransactions;

    private const PAGE = 'https://1.1.1.1/repair';

    private const RIVAL = 'https://8.8.8.8/repair';

    private const RENDER = 'https://renderer.test/render';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'secret',
            'browsershot.renderer_url' => 'https://renderer.test', 'browsershot.renderer_token' => 'private-token']);
    }

    private function assigned(string $role, string $tool, string $id): AgentHire
    {
        Mail::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, [$role]);
        $business->users()->attach($owner, ['role' => 'owner']);
        $business->forceFill(['website' => self::PAGE])->save();
        $this->actingAs($owner);
        app(AgentTools::class)->grant($owner, $business, $tool, $id, 'private-name', [
            'scope' => GoogleReportingAccess::SCOPES[$tool], 'refresh_token' => 'private-refresh',
        ]);

        return $business->agentHires()->sole();
    }

    private function check(AgentHire $hire, string $key, array $report = []): array
    {
        $target = $hire->settings['url'].(isset($hire->settings['competitor_url']) ? ' vs '.$hire->settings['competitor_url'] : '');
        $action = ['tag_manager' => 'inspect', 'seo_auditor' => 'audit', 'competitor_analyst' => 'compare'][$hire->role];
        $item = (new AgentWorkItem)->forceFill(['target' => $target, 'action' => $action, 'customer_id' => $hire->customer_id,
            'agent_hire_id' => $hire->id, 'scope_version' => $hire->scope_version, 'started_at' => '2026-12-27 00:09:04']);
        $result = app(PageFollowUp::class)->run($hire, $item, $key, $report);
        foreach (['private-', 'GTM-', 'G-ABC', 'https://'] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        return $result;
    }

    public function test_tag_check_matches_the_selected_container_without_claiming_consent_or_delivery(): void
    {
        $hire = $this->assigned('tag_manager', 'gtm', 'accounts/123/containers/456');
        Http::fake([
            self::TOKEN => Http::response(['scope' => GoogleReportingAccess::SCOPES['gtm'], 'access_token' => 'private-access']),
            'https://tagmanager.googleapis.com/tagmanager/v2/accounts/123/containers/456/versions:live' => Http::response([
                'containerVersionId' => '4', 'container' => ['path' => 'accounts/123/containers/456', 'publicId' => 'GTM-ABC'],
                'tag' => [['name' => 'private-tag-name']], 'trigger' => [],
            ]),
            self::PAGE => Http::response('<body>Repairs<script src="https://www.googletagmanager.com/gtm.js?id=GTM-OTHER"></script></body>'),
            self::RENDER => Http::response(['result' => '<body>Repairs<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC"></script></body>']),
        ]);
        $result = $this->check($hire, 'check_installation');
        $this->assertSame('needs_input', $result['status']);
        $this->assertStringContainsString('did not find the expected container', $result['evidence'][1]);
        $this->assertStringContainsString('check found the expected container', $result['evidence'][2]);
        $this->assertStringContainsString('unverified', $result['summary']);
        Http::assertSentCount(4);
    }

    public function test_synthetic_consent_check_reports_an_intercepted_failure_and_excludes_live_identifiers(): void
    {
        $settings = TagJourney::settings(['event_name' => 'generate_lead', 'destination' => 'G-ABC']);
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'tag_manager', 'settings' => ['url' => self::PAGE] + $settings]);
        $active = ['sends' => 1, 'events' => 1, 'unexpected' => 0, 'missing' => false, 'wrong_value' => false];
        Http::fake([
            self::PAGE => Http::response('<body>Repairs</body>'),
            self::RENDER => Http::response(['result' => ['complete' => $active, 'repeat' => $active, 'denied' => $active,
                'abandon' => ['sends' => 0, 'events' => 0] + $active]]),
        ]);

        $result = $this->check($hire, 'consent_denied');
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('consent denial', implode(' ', $result['evidence']));
        Http::assertSent(fn (Request $request) => $request->url() === self::RENDER && $request['action'] === 'tag_journey');
        Http::assertSentCount(2);
    }

    public function test_seo_drafts_from_public_markup_and_filters_search_totals_to_the_exact_assigned_page(): void
    {
        $hire = $this->assigned('seo_auditor', 'search_console', 'sc-domain:site.test');
        $hire->timezone = 'Australia/Sydney';
        $endpoint = 'https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Asite.test/searchAnalytics/query';
        Http::fake([
            self::TOKEN => Http::response(['scope' => GoogleReportingAccess::SCOPES['search_console'], 'access_token' => 'private-access']),
            $endpoint => Http::response(['rows' => [['clicks' => 1, 'impressions' => 41, 'ctr' => 0.024, 'position' => 8.1]]]),
            self::PAGE => Http::response('<head><meta property="og:site_name" content="City Bikes"></head><body><form><p>private-form</p></form><p hidden>private-copy</p><h1>Bike repairs</h1><p>Book a local service.</p><script>private-copy</script></body>'),
        ]);

        $result = $this->check($hire, 'search_snippet');
        $this->assertSame('completed', $result['status']);
        $this->assertContains('Draft title — Bike repairs | City Bikes', $result['evidence']);
        $this->assertContains('Draft description — Book a local service.', $result['evidence']);
        $this->assertStringContainsString('41 impressions', implode(' ', $result['evidence']));
        Http::assertSent(fn (Request $request) => $request->url() === $endpoint && $request['startDate'] === '2026-12-20' && $request['endDate'] === '2026-12-26'
            && $request['dimensionFilterGroups'][0]['filters'] === [['dimension' => 'page', 'operator' => 'equals', 'expression' => self::PAGE]]);
        Http::assertSentCount(3);
    }

    public function test_noindex_and_private_paths_stop_copy_generation(): void
    {
        Http::fake([self::PAGE => Http::response('<h1>private-name</h1><p>private-offer</p>', 200, ['X-Robots-Tag' => 'noindex'])]);
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'seo_auditor', 'settings' => ['url' => self::PAGE]]);
        $this->assertSame('needs_input', $this->check($hire, 'search_snippet')['status']);
        foreach (['https://127.0.0.1/admin', self::PAGE.'/delete', self::PAGE.'?token=private-value'] as $url) {
            $hire->settings = ['url' => $url];
            $this->assertSame('needs_input', $this->check($hire, 'search_snippet')['status']);
        }
        Http::assertSentCount(1);
    }

    public function test_competitor_recheck_compares_only_the_two_rendered_pages_and_exposes_no_rival_copy(): void
    {
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'competitor_analyst', 'settings' => ['url' => self::PAGE, 'competitor_url' => self::RIVAL]]);
        Http::fake([self::RENDER => Http::sequence()
            ->push(['result' => '<h1>Business</h1><a href="/private-url">Book now</a>'])
            ->push(['result' => '<h1>private-name</h1><p>Free service</p><button>Buy now</button>'])
            ->push(['result' => '<h1>Business</h1>'])->pushStatus(500)]);
        $prior = ['findings' => [['title' => 'Offer wording', 'severity' => 'warning', 'detail' => 'https://private-url'],
            ['title' => 'Call to action', 'severity' => 'warning']]];
        $result = $this->check($hire, 'positioning_review', $prior);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('Earlier gap reproduced', $result['evidence'][1]);
        $this->assertStringContainsString('Earlier gap not reproduced', $result['evidence'][2]);
        $this->assertSame('needs_input', $this->check($hire, 'competitor_baseline')['status']);
        Http::assertSentCount(4);
        foreach (Http::recorded() as $index => [$request]) {
            $this->assertSame('agent_html', $request['action']);
            $this->assertSame($index % 2 ? self::RIVAL : self::PAGE, $request['url']);
        }
    }

    public function test_a_mismatched_grant_blocks_inspection_and_an_absent_test_hook_does_not_claim_success(): void
    {
        $hire = $this->assigned('tag_manager', 'gtm', 'accounts/123/containers/456');
        $hire->settings = ['tool_ids' => ['gtm' => -1]] + $hire->settings;
        $this->assertSame('needs_input', $this->check($hire, 'check_installation')['status']);
        Http::assertNothingSent();

        $settings = TagJourney::settings(['event_name' => 'generate_lead', 'destination' => 'G-ABC']);
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'tag_manager', 'settings' => ['url' => self::PAGE] + $settings]);
        Http::fake([
            self::PAGE => Http::response('<body>Repairs</body>'),
            self::RENDER => Http::response(['result' => ['status' => 'missing_hook']]),
        ]);
        $result = $this->check($hire, 'verify_event');
        $this->assertSame('needs_input', $result['status']);
        $this->assertStringContainsString('siteToSpendTagTest', $result['next_step']);
        Http::assertSentCount(2);
    }

    public function test_unrelated_work_cannot_use_the_page_handler(): void
    {
        $service = app(PageFollowUp::class);
        $this->assertNull($service->describe('tag_manager', 'publish_tag'));
        $this->assertNull($service->describe('seo_auditor', 'check_installation'));
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'tag_manager', 'settings' => ['url' => self::PAGE]]);
        $this->assertThrows(fn () => $service->run($hire, new AgentWorkItem(['target' => self::RIVAL]), 'verify_event', []), WorkUnavailable::class);
        Http::assertNothingSent();
    }
}
