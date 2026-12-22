<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentHire;
use App\Models\AgentSiteIssue;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Pages\ManagedTags;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Reporting\ReportPdfService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentSiteMonitorTest extends TestCase
{
    use DatabaseTransactions;

    private const ROOT = 'https://1.1.1.1';

    private const URL = self::ROOT.'/services';

    private const TITLE = '<title>Melbourne bicycle service and repair</title>';

    private const BODY = '<body><h1>Repairs</h1>Service and maintenance</body>';

    private const TAG = '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC"></script>';

    private User $operator;

    private User $owner;

    private Customer $business;

    private AgentWork $work;

    private AgentHires $hires;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false,
            'browsershot.renderer_url' => null, 'browsershot.renderer_token' => null]);
        $this->withoutVite();
        Queue::fake();
        $this->operator = User::factory()->create();
        $this->operator->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'website' => self::ROOT, 'timezone' => 'Australia/Sydney']);
        $this->owner = User::factory()->create();
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($this->operator);
        $this->work = app(AgentWork::class);
        $this->hires = app(AgentHires::class);
    }

    public function test_one_template_ticket_tracks_partial_fixes_an_outage_resolution_and_regression_across_runs(): void
    {
        $links = '<a href="/services/a">A</a><a href="/services/b">B</a><a href="/services/c">C</a>';
        $bad = self::BODY;
        $good = self::TITLE.self::BODY;
        Http::fake([
            self::URL => Http::sequence()->push(self::TITLE.'<body>'.$links.'</body>')->push($good)->push($good)
                ->push(self::TITLE.'<body>'.$links.'</body>')->push(self::TITLE.'<body>'.$links.'</body>'),
            self::URL.'/a' => Http::sequence()->push($bad)->push($good)->push($good)->push($good)->push($bad),
            self::URL.'/b' => Http::sequence()->push($bad)->push($good)->push($good)->push($good)->push($good),
            self::URL.'/c' => Http::sequence()->push($bad)->push($bad)->push('', 503)->push($good)->push($good),
        ]);
        $hire = $this->assign(['paths' => '/services/*', 'page_limit' => 4]);
        $first = $this->runToEnd($this->request($hire));
        $issue = AgentSiteIssue::forCustomer($this->business)->where('code', 'page_title')->sole();
        $this->assertSame('/services/*', $issue->template);
        $this->assertCount(3, $issue->affected);
        $reference = 'Issue '.substr($issue->uuid, -12);
        $this->assertStringContainsString($reference, collect($this->report($first)['findings'])->pluck('detail')->implode(' '));
        $this->assertSame(4, $first->events()->where('event', 'page_checked')->count());
        $this->assertSame(1, $first->events()->where('event', 'published')->count());
        $this->assertSame(5, $first->attempts);
        $this->assertStringContainsString('Google indexing unknown', $this->report($first)['pages'][0]['result']);
        $this->assertSame('opened', collect($this->report($first)['tickets'])->firstWhere('id', $issue->uuid)['status']);
        $second = $this->runToEnd($this->request($hire, 'recheck'));
        $this->assertSame([self::URL.'/c'], array_keys($issue->refresh()->affected));
        $this->assertSame('partially_fixed', collect($this->report($second)['tickets'])->firstWhere('id', $issue->uuid)['status']);
        $this->runToEnd($this->request($hire, 'recheck'));
        $this->assertNull($issue->refresh()->resolved_at);
        $this->assertCount(1, $issue->affected);
        $this->runToEnd($this->request($hire, 'recheck'));
        $this->assertNotNull($issue->refresh()->resolved_at);
        $regression = $this->runToEnd($this->request($hire));
        $this->assertSame(1, $issue->refresh()->reopened);
        $this->assertSame('reopened', collect($this->report($regression)['tickets'])->firstWhere('id', $issue->uuid)['status']);
        $this->assertStringContainsString($reference, collect($this->report($regression)['findings'])->pluck('detail')->implode(' '));
        $this->assertSame([self::URL.'/a'], array_keys($issue->affected));
        $this->assertSame('opened', collect($this->report($first)['tickets'])->firstWhere('id', $issue->uuid)['status']);
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->business->adSpendCredit()->exists());
        $this->assertFalse($this->owner->subscriptions()->exists());
    }

    public function test_discovery_uses_the_upgraded_origin_and_canonical_root(): void
    {
        $settings = MonitorSettings::validate(['url' => 'http://1.1.1.1', 'monitor' => true, 'paths' => "/*\n/"], 'seo_auditor');
        $this->assertSame(['http://1.1.1.1/'], MonitorSettings::seeds($settings));
        $page = PublicPage::fromHtml('<body><a href="/services">Yes</a><a href="http://1.1.1.1/plain">No</a></body>', self::ROOT.'/');
        $this->assertSame([self::URL], MonitorSettings::links($page, $settings));
    }

    public function test_template_priority_tracks_the_worst_remaining_page(): void
    {
        Http::fake([
            self::URL => Http::response(self::TITLE.self::BODY),
            self::URL.'/a' => Http::sequence()->push(self::BODY)->push(self::TITLE.self::BODY),
            self::URL.'/b' => Http::response(self::TITLE.self::TITLE.self::BODY),
        ]);
        $hire = $this->assign(['paths' => "/services/a\n/services/b"]);
        $this->runToEnd($this->request($hire));
        $issue = AgentSiteIssue::forCustomer($this->business)->where('code', 'page_title')->sole();
        $this->assertSame('critical', $issue->severity);
        $this->runToEnd($this->request($hire, 'recheck'));
        $this->assertSame('warning', $issue->refresh()->severity);
    }

    public function test_discovery_and_redirects_stay_scoped_and_missing_pages_keep_link_evidence(): void
    {
        $links = '<a href="/services-old/a">Wrong</a><a href="/services/login">Login</a><a href="/services/trap?x=y">Query</a>'
            .'<a href="https://8.8.8.8/services/other">Offsite</a><a href="/services/%2e%2e/secret">Trick</a>'
            .'<a href="/services/a#area">A</a><a href="/services/a">A again</a><a href="/services/b">B</a><a href="/services/c">C</a>';
        Http::fake([
            self::URL => Http::response('<body>'.$links.'</body>'),
            self::URL.'/a' => Http::response('', 302, ['Location' => 'https://8.8.8.8/secret']),
            self::URL.'/b' => Http::response('', 404),
        ]);
        $hire = $this->assign(['paths' => '/services/*', 'page_limit' => 3]);
        $item = $this->runToEnd($this->request($hire));
        $this->deliver($item);
        Http::assertSentCount(3);
        $report = $this->report($item);
        $this->assertStringContainsString('page limit', $report['summary']);
        $this->assertSame([self::URL, self::URL.'/a', self::URL.'/b'], array_column($report['pages'], 'url'));
        $this->assertStringContainsString('Linked from '.self::URL, json_encode($report, JSON_UNESCAPED_SLASHES));
        $this->assertStringContainsString('Unexpected redirect', json_encode($report));
        $this->assertStringNotContainsString('8.8.8.8', json_encode($report));
        $this->assertSame(1, $item->events()->where('event', 'completed')->count());
        $this->assertSame(['complete' => true], $item->scan_state);
    }

    public function test_daily_schedule_resumes_after_a_lost_dispatch_and_access_is_rechecked_between_pages(): void
    {
        Http::fake([self::URL => Http::response(self::BODY)]);
        $hire = $this->assign(['paths' => '/contact', 'monitor_frequency' => 'daily'], weekly: true);
        $this->assertEquals('daily', $hire->recurrence);
        $this->travelTo($hire->next_run_at);
        $this->tick();
        $item = $hire->workItems()->sole();
        $this->deliver($item);
        $this->assertSame('queued', $item->refresh()->status);
        $this->assertSame([self::ROOT.'/contact'], $item->scan_state['pending']);
        $this->assertStringNotContainsString('<body>', json_encode($item->scan_state));
        Queue::fake();
        $this->travel(6)->minutes();
        $this->tick();
        Queue::assertPushed(RunAgentWork::class, 1);
        $this->hires->pause($this->operator, $this->business, $hire->id);
        $this->deliver($item);
        Http::assertSentCount(1);
        $this->assertSame('cancelled', $item->refresh()->status);
        $this->assertFalse(AgentSiteIssue::forCustomer($this->business)->exists());
    }

    public function test_scope_requires_the_registered_host_and_prevents_path_expansion(): void
    {
        foreach ([['url' => 'https://8.8.8.8'], ['paths' => '//8.8.8.8/a'], ['paths' => '/a/../../b'],
            ['paths' => '/a?q=x'], ['paths' => "/a\n/b", 'page_limit' => 2], ['page_limit' => 21], ['paths' => '/logout']] as $settings) {
            $this->assertThrows(fn () => $this->assign($settings), ValidationException::class);
        }
        $hire = $this->assign();
        $item = $this->request($hire);
        $this->business->forceFill(['website' => 'https://8.8.8.8'])->saveQuietly();
        $this->deliver($item);
        $this->assertSame(0, $item->refresh()->attempts);
        $this->assertSame('cancelled', $item->status);
    }

    public function test_monitored_html_fallback_does_not_close_a_previously_rendered_fault_and_pdf_is_private(): void
    {
        config(['browsershot.renderer_url' => 'https://renderer.test', 'browsershot.renderer_token' => 'local-fake']);
        Http::fake([
            self::URL => Http::response(self::TITLE.self::BODY),
            'https://renderer.test/render' => Http::sequence()->push(['result' => self::BODY])->push('', 503)->push(['result' => self::TITLE.self::BODY]),
        ]);
        $hire = $this->assign(['rendered' => true]);
        $this->runToEnd($this->request($hire));
        $issue = AgentSiteIssue::forCustomer($this->business)->where('code', 'page_title')->sole();
        $fallback = $this->runToEnd($this->request($hire));
        $this->assertNull($issue->refresh()->resolved_at);
        $this->assertStringContainsString('rendering unavailable', $this->report($fallback)['pages'][0]['result']);
        $item = $this->runToEnd($this->request($hire));
        $this->assertNotNull($issue->refresh()->resolved_at);
        $url = route('agents.pdf', [$this->business, $item]);
        $this->actingAs($this->owner)->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page
            ->where('hires.0.items.0.pdf_url', $url)->missing('hires.0.settings')->missing('hires.0.items.0.scan_state'));
        $this->mock(ReportPdfService::class)->expects('agentReport')->andReturn('%PDF-test');
        $this->get($url)->assertOk()->assertDownload('audit-'.$item->uuid.'.pdf');
        $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    }

    public function test_a_managed_pause_is_withdrawn_when_the_start_page_no_longer_uses_the_assigned_loader(): void
    {
        Http::fake([self::URL => Http::sequence()->push(self::TAG.self::BODY)->push(self::BODY)]);
        $manager = $this->createMock(ManagedTags::class);
        $this->instance(ManagedTags::class, $manager);
        $manager->expects($this->exactly(2))->method('inspect')->willReturn([
            'version' => '5', 'checks' => [], 'issues' => [], 'proposal' => $this->plan(),
        ]);
        $hire = $this->tagHire();
        $review = $this->runToEnd($this->request($hire, 'inspect'));
        $pending = $this->work->requestTagChange($this->operator, $this->business, $review, $hire->scope_version);
        $next = $this->runToEnd($this->request($hire, 'inspect'));
        $this->assertNull($next->change_plan);
        $this->assertSame('cancelled', $pending->refresh()->status);
        $this->assertThrows(fn () => $this->work->decide($this->owner, $this->business, $pending, true), ValidationException::class);
        $this->assertThrows(fn () => $this->work->requestTagChange($this->operator, $this->business, $review, $hire->scope_version), ValidationException::class);
    }

    public function test_denied_sends_remain_open_until_a_working_positive_control_proves_the_fix(): void
    {
        config(['browsershot.renderer_url' => 'https://renderer.test', 'browsershot.renderer_token' => 'fake']);
        $silent = ['events' => 0, 'sends' => 0, 'unexpected' => 0, 'missing' => false, 'wrong_value' => false];
        $sent = ['events' => 1, 'sends' => 1] + $silent;
        $success = ['complete' => $sent, 'repeat' => $sent, 'abandon' => $silent, 'denied' => $silent];
        Http::fake([
            self::URL => Http::response(self::TAG.self::BODY),
            'https://renderer.test/render' => Http::sequence()
                ->push(['result' => ['denied' => $sent] + $success])
                ->push(['result' => ['complete' => $silent, 'repeat' => $silent] + $success])
                ->push(['result' => $success]),
        ]);
        $hire = $this->assign(['event_name' => 'generate_lead', 'destination' => 'G-1234'], 'tag_manager');
        $this->runToEnd($this->request($hire, 'inspect'));
        $ticket = AgentSiteIssue::forCustomer($this->business)->where('code', 'tag_consent')->sole();
        $interrupted = $this->runToEnd($this->request($hire, 'inspect'));
        $this->assertNull($ticket->refresh()->resolved_at);
        $this->assertStringContainsString('Not verified this run', collect($this->report($interrupted)['findings'])->pluck('detail')->implode(' '));
        $fixed = $this->runToEnd($this->request($hire, 'inspect'));
        $this->assertNotNull($ticket->refresh()->resolved_at);
        $this->assertSame('resolved', collect($this->report($fixed)['tickets'])->firstWhere('id', $ticket->uuid)['status']);
        $this->assertStringContainsString('Destination receipt remains unverified', $this->report($fixed)['summary']);
        Http::assertSentCount(6);
    }

    public function test_owner_approves_the_exact_managed_change_with_retest_and_separate_restore_approval(): void
    {
        Http::fake([self::URL => Http::response(self::TAG.self::BODY)]);
        $plan = $this->plan();
        $undo = ['kind' => 'restore_duplicate', 'version' => '6', 'title' => 'Restore tag', 'digest' => 'restore'] + $plan;
        $manager = $this->mock(ManagedTags::class);
        $manager->expects('inspect')->andReturn(['version' => '5', 'checks' => [], 'issues' => [], 'proposal' => $plan]);
        $manager->expects('apply')->withArgs(function ($hire, $payload, $authorize) use ($plan) {
            $authorize();

            return $payload == $plan;
        })->andReturn(['version' => '6', 'summary' => 'Verified live.', 'proposal' => $undo]);
        $hire = $this->tagHire();
        $review = $this->runToEnd($this->request($hire, 'inspect'));
        $this->assertThrows(fn () => $this->request($hire, 'publish_tag'), ValidationException::class);
        $this->post(route('admin.agents.change', [$this->business, $review]), ['version' => $hire->scope_version, 'tag_id' => 'malicious'])->assertSessionHasNoErrors();
        $change = $hire->workItems()->where('action', 'publish_tag')->sole();
        $this->assertSame('awaiting_approval', $change->status);
        $this->deliver($change);
        $this->assertSame(0, $change->refresh()->attempts);
        $this->assertEquals($plan, $change->change_plan);
        $this->actingAs($this->owner)->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page
            ->where('hires.0.items.0.proposal.title', 'Pause tag')->missing('hires.0.items.0.proposal.digest'));
        $this->post(route('agents.decide', [$this->business, $change]), ['approve' => true])->assertSessionHasNoErrors();
        $this->runToEnd($change);
        $this->deliver($change);
        $this->assertSame(1, $change->refresh()->attempts);
        $this->assertEquals($undo, $change->change_plan);
        $this->assertSame('inspect', $hire->workItems()->where('status', 'queued')->sole()->action);
        $this->actingAs($this->operator);
        $restore = $this->work->requestTagChange($this->operator, $this->business, $change, $hire->scope_version);
        $this->assertSame('awaiting_approval', $restore->status);
        $this->work->decide($this->owner, $this->business, $restore, false);
        $this->assertThrows(fn () => $this->work->requestTagChange($this->operator, $this->business, $change, $hire->scope_version), ValidationException::class);
        Http::assertSentCount(1);
    }

    public function test_live_change_waits_for_an_in_progress_recheck(): void
    {
        Http::fake([self::URL => Http::response(self::TAG.self::BODY)]);
        $manager = $this->createMock(ManagedTags::class);
        $this->instance(ManagedTags::class, $manager);
        $manager->expects($this->exactly(2))->method('inspect')->willReturn([
            'version' => '5', 'checks' => [], 'issues' => [], 'proposal' => $this->plan(),
        ]);
        $hire = $this->tagHire();
        $review = $this->runToEnd($this->request($hire, 'inspect'));
        $pending = $this->work->requestTagChange($this->operator, $this->business, $review, $hire->scope_version);
        $inspect = $this->request($hire, 'inspect');
        $this->assertThrows(fn () => $this->work->decide($this->owner, $this->business, $pending, true), ValidationException::class);
        $this->assertSame('awaiting_approval', $pending->refresh()->status);
        $this->runToEnd($inspect);
        $this->assertSame('queued', $this->work->decide($this->owner, $this->business, $pending, true)->status);
    }

    public function test_changed_live_version_cannot_be_retried_or_reported_as_a_verified_publication(): void
    {
        Http::fake([self::URL => Http::response(self::TAG.self::BODY)]);
        $manager = $this->createMock(ManagedTags::class);
        $this->instance(ManagedTags::class, $manager);
        $manager->expects($this->once())->method('inspect')->willReturn(['version' => '5', 'checks' => [], 'issues' => [], 'proposal' => $this->plan()]);
        $manager->expects($this->once())->method('apply')->willThrowException(new WorkUnavailable('gtm_conflict', 'Container changed.'));
        $hire = $this->tagHire();
        $review = $this->runToEnd($this->request($hire, 'inspect'));
        $pending = $this->work->requestTagChange($this->operator, $this->business, $review, $hire->scope_version);
        $item = $this->work->decide($this->owner, $this->business, $pending, true);
        $this->deliver($item);
        $this->deliver($item);
        $this->assertSame('failed', $item->refresh()->status);
        $this->assertSame('gtm_conflict', $item->failure['code']);
        $this->assertSame(1, $item->attempts);
        $this->assertFalse($item->events()->where('event', 'gtm_verified')->exists());
    }

    private function plan(): array
    {
        return ['kind' => 'pause_duplicate', 'version' => '5', 'container_id' => 'GTM-ABC', 'title' => 'Pause tag',
            'detail' => 'Identical GA4 tag.', 'before' => 'Active', 'after' => 'Paused', 'risk' => 'Fewer events.',
            'recovery' => 'Approve restoration.', 'digest' => 'original'];
    }

    private function tagHire(): AgentHire
    {
        return $this->assign(['container_id' => 'GTM-ABC', 'managed_gtm' => true, 'event_name' => 'generate_lead', 'destination' => 'G-1234'], 'tag_manager');
    }

    private function assign(array $settings = [], string $role = 'seo_auditor', bool $weekly = false): AgentHire
    {
        $actions = $role === 'seo_auditor' ? ['audit' => 'automatic', 'recheck' => 'automatic'] : ['inspect' => 'automatic'];

        return $this->hires->assign($this->operator, $this->business, $role, $settings + ['monitor' => true, 'url' => self::URL], $actions, $weekly, null, null);
    }

    private function request(AgentHire $hire, string $action = 'audit'): AgentWorkItem
    {
        return $this->work->request($this->operator, $this->business, $hire, $action, (string) Str::uuid());
    }

    private function runToEnd(AgentWorkItem $item): AgentWorkItem
    {
        for ($i = 0; $i < 23 && $item->refresh()->status === 'queued'; $i++) {
            $this->deliver($item);
        }
        $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));

        return $item;
    }

    private function deliver(AgentWorkItem $item): void
    {
        app()->call([new RunAgentWork($item->customer_id, $item->agent_hire_id, $item->id), 'handle']);
    }

    private function tick(): void
    {
        app()->call([new DispatchAgentWork, 'handle']);
    }

    private function report(AgentWorkItem $item): array
    {
        return $item->events()->where('event', 'completed')->sole()->evidence;
    }
}
