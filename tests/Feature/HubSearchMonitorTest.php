<?php

namespace Tests\Feature;

use App\Jobs\Scheduled\MonitorHubSearch;
use App\Models\AgentHire;
use App\Models\LearnArticle;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleReportingAccess;
use App\Services\AgentWork\SeoAuditor;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Learn\HubSearchAccess;
use App\Services\Learn\HubSearchMonitor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class HubSearchMonitorTest extends TestCase
{
    use DatabaseTransactions;

    private AgentHire $hire;

    private User $owner;

    private string $first;

    private array $inspected = [];

    private bool $fail = false;

    private string $stream = HubSearchAccess::SITE;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2027, 2, 22)->setTime(10, 0));
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'client', 'services.google.client_secret' => 'secret']);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->owner->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $business->users()->attach($this->owner, ['role' => 'owner']);
        $business->forceFill(['website' => HubSearchAccess::SITE, 'timezone' => 'Australia/Sydney'])->saveQuietly();
        $this->actingAs($this->owner);
        foreach (['search_console' => 'sc-domain:sitetospend.com', 'ga4' => 'properties/123'] as $tool => $id) {
            app(AgentTools::class)->grant($this->owner, $business, $tool, $id, 'SiteToSpend', [
                'scope' => GoogleReportingAccess::SCOPES[$tool], 'refresh_token' => $tool,
            ]);
        }
        $this->hire = $business->agentHires()->sole();
        $articles = LearnArticle::live()->orderBy('id')->limit(9)->get();
        LearnArticle::whereNotIn('id', $articles->modelKeys())->update(['published' => null]);
        $this->first = HubSearchAccess::SITE.$articles->first()->path();
        Http::fake([
            'https://oauth2.googleapis.com/token' => fn (Request $r) => Http::response([
                'access_token' => 'fake', 'scope' => GoogleReportingAccess::SCOPES[$r['refresh_token']],
            ]),
            'https://analyticsadmin.googleapis.com/*' => fn () => Http::response(['dataStreams' => [['webStreamData' => ['defaultUri' => $this->stream]]]]),
            'https://analyticsdata.googleapis.com/*' => Http::response([
                'dimensionHeaders' => [['name' => 'landingPage']], 'metricHeaders' => [['name' => 'sessions']],
                'rows' => [['dimensionValues' => [['value' => parse_url($this->first, PHP_URL_PATH)]], 'metricValues' => [['value' => '4']]]],
            ]),
            'https://www.googleapis.com/webmasters/*' => fn () => $this->fail ? Http::response([], 503) : Http::response([
                'rows' => [['keys' => [$this->first], 'impressions' => 13, 'position' => 4.6, 'clicks' => 0]],
            ]),
            'https://searchconsole.googleapis.com/*' => function (Request $r) {
                $this->inspected[] = $r['inspectionUrl'];
                $first = $this->first === $r['inspectionUrl'];
                if ($first && $this->fail) {
                    return Http::response([], 503);
                }

                return Http::response(['inspectionResult' => ['indexStatusResult' => [
                    'verdict' => $first ? 'PASS' : 'NEUTRAL', 'coverageState' => $first ? 'Indexed' : 'URL is unknown to Google',
                ]]]);
            },
        ]);
    }

    private function enable(): void
    {
        $this->artisan('learn:monitor', ['hire' => $this->hire->uuid, 'owner' => $this->owner->email,
            'property' => 'properties/123', '--confirm' => true])->assertSuccessful();
        Queue::assertPushed(MonitorHubSearch::class);
    }

    private function tick(): void
    {
        (new MonitorHubSearch)->handle(app(HubSearchMonitor::class));
    }

    public function test_daily_public_only_batches_are_idempotent_and_feed_the_assigned_auditor_and_admin(): void
    {
        $this->tick();
        Http::assertNothingSent();
        $this->enable();
        $monitor = app(HubSearchMonitor::class);
        $this->tick();
        $initial = app(SeoAuditor::class)->withHubPerformance($this->hire, ['summary' => '', 'metrics' => [], 'findings' => []]);
        $this->assertSame('No data', $initial['metrics'][0]['value']);
        $this->assertStringNotContainsString('last week', $initial['findings'][0]['detail']);
        $this->tick();
        $this->assertCount(4, $this->inspected);
        $this->tick();
        $this->assertCount(8, $this->inspected);
        $this->assertSame('collecting', $monitor->latest()['status']);
        $this->tick();
        $this->tick();
        $this->assertCount(9, array_unique($this->inspected));
        $this->assertCount(9, $this->inspected);
        $data = $monitor->latest();
        $this->assertSame('complete', $data['status']);
        $this->assertSame('2027-02-19', $data['end']);
        $this->assertSame([0, 13, 4.6, 4], array_map(fn ($key) => $data['rows'][0][$key], ['clicks', 'impressions', 'position', 'sessions']));
        $this->assertNull($data['rows'][1]['impressions']);
        $this->assertSame('excluded', $data['rows'][1]['indexing']);
        $this->assertNull($data['rows'][0]['previous']);
        $this->assertStringNotContainsString('/learn/', DB::table('learn_search_snapshots')->value('payload'));
        $report = app(SeoAuditor::class)->withHubPerformance($this->hire, ['summary' => '', 'metrics' => [], 'findings' => []]);
        $this->assertSame('1 of 9', $report['metrics'][0]['value']);
        $this->assertNull($monitor->latest(new AgentHire));
        $this->get('/admin/agents/learn')->assertInertia(fn (Assert $page) => $page->has('monitor.rows', 9)->where('monitor.search_ok', true));
        $this->get('/learn')->assertInertia(fn (Assert $page) => $page->missing('monitor'));
        $this->actingAs(User::factory()->create())->get('/admin/agents/learn')->assertForbidden();
        $this->actingAs($this->owner);
        $this->travel(7)->days();
        $this->tick();
        $this->assertSame(4, $monitor->latest()['rows'][0]['previous']['sessions']);
        $this->assertDatabaseCount('learn_search_snapshots', 2);
    }

    public function test_service_faqs_join_the_daily_inspection_and_organic_reports_only_when_live(): void
    {
        $article = LearnArticle::create(['section' => 'service-faqs', 'slug' => 'test-ads', 'topic' => 'advertising']);
        $article->forceFill(['published_at' => now(), 'published' => ['title' => 'Advertising questions']])->save();
        $draft = LearnArticle::create(['section' => 'service-faqs', 'slug' => 'test-private', 'topic' => 'advertising',
            'draft' => ['title' => 'Private questions']]);
        $url = HubSearchAccess::SITE.$article->path();
        $this->enable();
        for ($i = 0; $i < 4; $i++) {
            $this->tick();
        }

        $result = app(HubSearchMonitor::class)->latest();
        $this->assertSame('complete', $result['status']);
        $this->assertContains($url, $this->inspected);
        $this->assertNotContains(HubSearchAccess::SITE.$draft->path(), $this->inspected);
        $this->assertSame(1, collect($result['rows'])->where('url', $url)->count());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'www.googleapis.com/webmasters/')
            && preg_match('~'.$r['dimensionFilterGroups'][0]['filters'][0]['expression'].'~D', $url) === 1);
        Http::assertSent(function (Request $r) use ($article, $draft) {
            if (! str_contains($r->url(), 'analyticsdata.googleapis.com')) {
                return false;
            }
            $paths = $r['dimensionFilter']['andGroup']['expressions'][2]['filter']['inListFilter']['values'];

            return in_array($article->path(), $paths, true) && ! in_array($draft->path(), $paths, true);
        });
    }

    public function test_permission_changes_and_disconnect_prevent_subsequent_reads_and_hide_saved_metrics(): void
    {
        $this->enable();
        $this->tick();
        $this->hire->rules()->update(['mode' => 'blocked']);
        $this->tick();
        $this->assertEmpty($this->inspected);
        $this->assertSame('blocked', app(HubSearchMonitor::class)->latest()['status']);
        $this->hire->rules()->update(['mode' => 'automatic']);
        $this->hire->forceFill(['status' => 'paused'])->save();
        $this->tick();
        $this->assertEmpty($this->inspected);
        DB::table('agent_tool_grants')->where('id', $this->hire->settings['tool_ids']['ga4'])->delete();
        $this->assertDatabaseCount('learn_search_snapshots', 0);
        $this->assertNull(app(HubSearchMonitor::class)->latest());
    }

    public function test_retries_only_failed_checks_and_does_not_treat_unavailable_as_zero(): void
    {
        $this->enable();
        $this->fail = true;
        $this->stream = 'https://another.test';
        for ($i = 0; $i < 7; $i++) {
            $this->tick();
        }
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'analyticsdata.googleapis.com'));
        $this->assertCount(10, $this->inspected);
        $result = app(HubSearchMonitor::class)->latest();
        $this->assertSame('partial', $result['status']);
        $this->assertFalse($result['organic_ok']);
        $this->assertFalse($result['search_ok']);
        $this->assertSame('error', $result['rows'][0]['indexing']);
        $this->assertNull($result['rows'][0]['impressions']);
        $this->assertSame('excluded', $result['rows'][1]['indexing']);
    }
}
