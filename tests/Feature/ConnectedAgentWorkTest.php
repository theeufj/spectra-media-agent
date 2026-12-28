<?php

namespace Tests\Feature;

use App\Jobs\ImportAgentSource;
use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentWorkItem;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\GoogleAdsPerformanceData;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\SourceLedger;
use App\Services\Reporting\ReportPdfService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConnectedAgentWorkTest extends TestCase
{
    use DatabaseTransactions;

    private const DAY = '2026-10-04'; // Sunday, Sydney daylight saving starts

    private const URL = 'https://1.1.1.1/book';

    private const SALE = ['reference' => 'TX-PRIVATE', 'amount_cents' => 10000, 'status' => 'confirmed'];

    private User $admin;

    private User $owner;

    private Customer $business;

    private AgentSource $provider;

    private AgentSource $site;

    private AgentSource $ads;

    private SourceLedger $ledger;

    private AgentWork $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-05 07:55', 'Australia/Sydney')->utc());
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        $this->withoutVite();
        Http::fake();
        Mail::fake();
        Queue::fake();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->owner = User::factory()->create();
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney', 'website' => null]);
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($this->admin);
        $this->provider = $this->source('Bookings', 'provider');
        $this->site = $this->source('Site', 'website');
        $this->ads = $this->source('Search', 'performance');
        $this->ledger = app(SourceLedger::class);
        $this->work = app(AgentWork::class);
    }

    public function test_two_scheduled_agents_close_independently_and_replay_refunds_and_cancellations_exactly_once(): void
    {
        $social = $this->source('Social', 'performance');
        $daily = $this->assign();
        $weekly = $this->assign('weekly', 'automatic', [$this->provider, $this->ads, $social]);
        $this->assertSame('2026-10-04 21:00:00', $daily->next_run_at->toDateTimeString());
        $this->assertEquals($weekly->next_run_at, $daily->next_run_at);
        foreach (range(6, 0) as $days) {
            $date = CarbonImmutable::parse(self::DAY)->subDays($days)->toDateString();
            $this->ledger->ingest($this->provider, $date, 1, $days ? [] : [self::SALE]);
            $this->ledger->ingest($this->ads, $date, 1, [['spend_cents' => 250, 'clicks' => 2, 'conversions' => 0.5]]);
            if ($days) {
                $this->ledger->ingest($social, $date, 1, []);
            }
        }
        $this->ledger->ingest($this->provider, self::DAY, 1, [self::SALE]);
        $this->ledger->ingest($this->site, self::DAY, 1, []);
        $this->travel(5)->minutes();
        $this->tick();
        $this->tick();
        $conversion = $daily->workItems()->sole();
        $weeklyItem = $weekly->workItems()->sole();
        $this->assertSame('waiting_for_data', $weeklyItem->status);
        $this->assertStringContainsString('Social (2026-10-04)', $weeklyItem->failure['message']);
        $this->assertNull($weeklyItem->source_versions);
        $this->get(route('admin.agents.index'))->assertInertia(fn (Assert $page) => $page
            ->where('exceptions.0.hire', $weekly->uuid)->where('exceptions.0.status', 'waiting_for_data'));
        $this->runItem($conversion);
        $this->assertSame(10000, $this->report($conversion)['totals']['net_cents']);
        $this->assertSame(1, $this->report($conversion)['totals']['confirmed']);
        $this->ledger->ingest($social, self::DAY, 1, []);
        $this->travel(6)->minutes();
        $this->tick();
        $this->runItem($weeklyItem);
        $this->assertSame(1750, $this->report($weeklyItem)['totals']['spend_cents']);
        $this->assertSame(3.5, $this->report($weeklyItem)['totals']['conversions']);
        $this->assertSame(10000, $this->report($weeklyItem)['totals']['net_cents']);

        foreach ([2 => [self::SALE + ['refunded_cents' => 2500], 7500], 3 => [['status' => 'cancelled'] + self::SALE, 0]] as $revision => [$row,$expected]) {
            $this->ledger->ingest($this->provider, self::DAY, $revision, [$row]);
            $this->ledger->ingest($this->provider, self::DAY, $revision, [$row]);
            $this->tick();
            $this->tick();
            foreach ([$daily, $weekly] as $hire) {
                $this->assertSame($revision, $hire->workItems()->count());
                $item = $hire->workItems()->where('status', 'queued')->sole();
                $this->runItem($item);
                $this->runItem($item);
                $this->assertSame($revision, $item->refresh()->revision);
                $this->assertTrue($item->is_current);
                $this->assertSame(1, $hire->workItems()->where('is_current', true)->count());
                $this->assertSame($expected, $this->report($item)['totals']['net_cents']);
                $this->assertSame((int) ($expected > 0), $this->report($item)['totals']['confirmed']);
                $this->assertStringContainsString('Replaces version', $this->report($item)['findings'][0]['title']);
                $this->assertStringContainsString('AUD 75.00', $this->report($item)['findings'][0]['detail']);
                $this->assertSame(1, $item->events()->where('event', 'published')->count());
            }
        }
        $this->assertFalse($weeklyItem->refresh()->is_current);
        $this->assertSame(10000, $this->report($weeklyItem)['totals']['net_cents']);
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->business->adSpendCredit()->exists());
        $this->assertFalse($this->owner->subscriptions()->exists());
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Queue::assertNotPushed(\App\Jobs\SyncCrmConversions::class);
    }

    public function test_changed_input_invalidates_a_decision_and_a_claimed_result_and_requires_another_owner_decision(): void
    {
        $hire = $this->assign('daily', 'approval');
        $this->ledger->ingest($this->provider, self::DAY, 1, [self::SALE]);
        $this->ledger->ingest($this->site, self::DAY, 1, []);
        $old = $this->request($hire);
        $this->ledger->ingest($this->provider, self::DAY, 2, [self::SALE + ['refunded_cents' => 1000]]);
        $this->work->decide($this->owner, $this->business, $old, true);
        $this->assertSame('cancelled', $old->refresh()->status);
        $next = $hire->workItems()->where('status', 'awaiting_approval')->sole();
        $this->work->decide($this->owner, $this->business, $next, true);
        $attempt = $this->work->claim($this->business->id, $hire->id, $next->id);
        $this->ledger->ingest($this->provider, self::DAY, 3, [self::SALE + ['refunded_cents' => 2500]]);
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Stale result was persisted')));
        $this->assertSame('cancelled', $next->refresh()->status);
        $replacement = $hire->workItems()->where('status', 'awaiting_approval')->sole();
        $this->assertNull($replacement->approved_by);
        $this->actingAs($this->owner)->post(route('agents.decide', [$this->business, $replacement]), ['approve' => true])->assertRedirect();
        $this->runItem($replacement);
        $this->assertSame(7500, $this->report($replacement)['totals']['net_cents']);
        $this->ledger->ingest($this->provider, self::DAY, 4, []);
        $this->tick();
        $this->work->decide($this->owner, $this->business, $hire->workItems()->where('status', 'awaiting_approval')->sole(), false);
        $this->tick();
        $this->assertSame(4, $hire->workItems()->count());
    }

    public function test_manual_monthly_close_can_backfill_while_another_period_waits_and_downloads_are_tenant_scoped(): void
    {
        $hire = $this->assign('monthly', 'automatic', null, false);
        $waiting = $this->request($hire);
        $this->assertSame('2026-09-30', $waiting->period_end);
        $this->assertSame('waiting_for_data', $waiting->status);
        $this->assertNull($hire->next_run_at);
        foreach (range(1, 31) as $i) {
            $date = sprintf('2026-08-%02d', $i);
            $this->ledger->ingest($this->provider, $date, 1, $i === 1 ? [self::SALE] : []);
            $this->ledger->ingest($this->ads, $date, 1, []);
        }
        $this->post(route('admin.agents.run', [$this->business, $hire]), [
            'version' => $hire->scope_version, 'key' => (string) Str::uuid(), 'action' => 'report', 'period_end' => '2026-08-31',
        ])->assertSessionHasNoErrors();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $this->runItem($item);
        $this->assertSame('Monthly performance report', $this->report($item)['title']);
        $this->assertTrue($this->request($hire, '2026-08-31')->is($item));
        $this->post(route('admin.agents.minutes', [$this->business, $item]), ['minutes' => 12])->assertSessionHasNoErrors();
        $this->get(route('admin.agents.show', $this->business))->assertInertia(fn (Assert $page) => $page
            ->where('hires.0.items.0.staff_minutes', 12)->where('hires.0.items.0.revision', 1)
            ->where('hires.0.items.0.period', '2026-08-01 – 2026-08-31'));
        $pdfUrl = route('agents.pdf', [$this->business, $item]);
        $this->actingAs($this->owner)->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page
            ->missing('sources')->missing('sourceToken')->missing('hires.0.settings')->missing('hires.0.items.0.staff_minutes')
            ->where('hires.0.items.0.pdf_url', $pdfUrl)->where('hires.0.items.0.report.totals.net_cents', 10000))
            ->assertDontSee('TX-PRIVATE');
        $mock = $this->mock(ReportPdfService::class);
        $mock->expects('agentReport')
            ->withArgs(fn ($business, $delivered, $report) => $business->is($this->business) && $delivered->is($item) && $report === $this->report($item))
            ->andReturn('%PDF-test');
        $this->get($pdfUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertDownload('report-2026-08-31-v1.pdf');
        $this->assertTrue($item->events()->where('event', 'downloaded')->where('actor_user_id', $this->owner->id)->exists());
        $this->get(route('agents.pdf', [$this->business, $waiting]))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($pdfUrl)->assertNotFound();
    }

    public function test_foreign_revoked_mismatched_and_duplicate_sources_and_invalid_periods_are_rejected(): void
    {
        $other = Customer::factory()->create(['advertising_enabled' => false]);
        $foreign = $this->source('Foreign', 'website', $other);
        $wrongCurrency = $this->source('US', 'website', null, 'USD');
        $revoked = $this->source('Old', 'website');
        $revoked->forceFill(['revoked_at' => now()])->save();
        foreach ([$foreign, $wrongCurrency, $this->ads, $revoked, $this->provider] as $invalid) {
            $this->assertThrows(fn () => app(AgentHires::class)->assign($this->admin, $this->business, 'conversion_manager', [
                'url' => self::URL, 'input_mode' => 'connected', 'period' => 'daily', 'source_ids' => [$this->provider->uuid, $invalid->uuid],
            ], ['reconcile' => 'automatic'], true, null, null), ValidationException::class);
        }
        $hire = $this->assign('weekly');
        foreach (['2026-10-05', '2026-10-11', 'invalid', '2026-02-30'] as $date) {
            $this->assertThrows(fn () => $this->request($hire, $date), ValidationException::class);
        }
        $this->assertFalse($hire->workItems()->exists());
    }

    public function test_missing_days_do_not_block_subsequent_closes_or_survive_a_pause(): void
    {
        $hire = $this->assign();
        $this->travel(2)->days();
        $this->tick();
        $this->tick();
        $this->tick();
        $this->assertSame([self::DAY, '2026-10-05'], $hire->workItems()->orderBy('id')->pluck('period_end')->all());
        $this->assertSame(2, $hire->workItems()->where('status', 'waiting_for_data')->count());
        app(AgentHires::class)->pause($this->admin, $this->business, $hire->id);
        $this->assertSame(2, $hire->workItems()->where('status', 'cancelled')->count());
        $this->travel(1)->day();
        $this->tick();
        $this->assertSame(2, $hire->workItems()->count());
    }

    public function test_a_backfilled_prior_period_only_changes_comparisons_once_every_day_is_available(): void
    {
        $hire = $this->assign('weekly');
        foreach (range(13, 0) as $offset) {
            $day = CarbonImmutable::parse(self::DAY)->subDays($offset)->toDateString();
            if ($offset !== 13) {
                $this->ledger->ingest($this->ads, $day, 1, []);
            }
            if ($offset !== 12) {
                $this->ledger->ingest($this->provider, $day, 1, []);
            }
        }
        $report = $this->request($hire);
        $this->runItem($report);
        $this->assertSame('No complete comparison period', $this->report($report)['findings'][0]['title']);
        $this->ledger->ingest($this->ads, '2026-09-21', 1, []);
        $this->tick();
        $this->assertSame(1, $hire->workItems()->count());
        $this->assertFalse($report->refresh()->needs_refresh);
        $this->ledger->ingest($this->provider, '2026-09-22', 1, [self::SALE]);
        $this->tick();
        $corrected = $hire->workItems()->where('status', 'queued')->sole();
        $this->runItem($corrected);
        $this->assertSame(2, $corrected->refresh()->revision);
        $this->assertStringContainsString('AUD 100.00 to AUD 0.00', $this->report($corrected)['findings'][1]['detail']);
        $this->assertSame(0, $this->report($corrected)['totals']['net_cents']);
    }

    public function test_backfill_keeps_the_current_plan_and_revocation_disables_its_decisions(): void
    {
        $hire = $this->assign();
        foreach ([self::DAY, '2026-09-22'] as $day) {
            $this->ledger->ingest($this->provider, $day, 1, [['reference' => 'TX-'.$day] + self::SALE]);
            $this->ledger->ingest($this->site, $day, 1, []);
            $this->runItem($this->request($hire, $day));
        }
        $plans = app(ActionPlans::class);
        $current = $plans->current($hire);
        $this->assertNotNull($current);
        $this->assertSame($hire->workItems()->where('period_end', self::DAY)->sole()->uuid, $current['work_uuid']);
        $this->assertSame('missing_website_confirmation', $current['actions'][0]['key']);
        $this->assertFalse($current['stale']);
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $this->provider]))->assertRedirect();
        $this->assertTrue($plans->current($hire)['stale']);
        $this->actingAs($this->owner)->postJson(route('agents.plan.decide', [$this->business, $current['work_uuid']]), [
            'key' => 'missing_website_confirmation', 'revision' => 1, 'decision' => 'approve',
        ])->assertJsonValidationErrors('decision');
    }

    public function test_revocation_after_claim_keeps_the_original_release_and_stops_the_pending_correction(): void
    {
        $hire = $this->assign();
        $this->ledger->ingest($this->provider, self::DAY, 1, [self::SALE]);
        $this->ledger->ingest($this->site, self::DAY, 1, []);
        $original = $this->request($hire);
        $this->runItem($original);
        $this->ledger->ingest($this->provider, self::DAY, 2, []);
        $this->tick();
        $pending = $hire->workItems()->where('status', 'queued')->sole();
        $attempt = $this->work->claim($this->business->id, $hire->id, $pending->id);
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $this->provider]))->assertRedirect();
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Revoked source was published')));
        $this->assertSame(1, $hire->workItems()->where('status', 'completed')->count());
        $this->assertTrue($original->refresh()->needs_refresh);
        $this->assertSame('source_revoked', $hire->workItems()->where('status', 'failed')->sole()->failure['code']);
    }

    public function test_native_refresh_retries_incomplete_days_only_for_scheduled_work_and_stopping_prevents_a_late_job(): void
    {
        $this->business->forceFill(['currency_code' => 'AUD'])->saveQuietly();
        $campaign = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        $snapshot = static fn (string $day) => GoogleAdsPerformanceData::create([
            'campaign_id' => $campaign->id, 'date' => $day, 'cost' => '5.10', 'clicks' => 5,
            'impressions' => 16, 'conversions' => 1,
        ]);
        $snapshot(self::DAY);
        $this->artisan('agents:sync-performance', [
            'business' => $this->business->uuid, 'source' => $this->ads->uuid, 'platform' => 'google',
            '--campaign' => [$campaign->uuid], 'from' => self::DAY, 'to' => self::DAY, '--schedule' => true,
        ])->assertSuccessful();
        $due = $this->ads->refresh()->next_import_at;
        $this->assertSame('2026-10-06 06:00', $due->setTimezone('Australia/Sydney')->format('Y-m-d H:i'));
        $this->travelTo($due);
        $this->tick();
        Queue::assertNotPushed(ImportAgentSource::class);
        $this->assign('weekly');
        $this->tick();
        Queue::assertPushed(ImportAgentSource::class, fn ($job) => $job->sourceId === $this->ads->id);
        $job = new ImportAgentSource($this->business->id, $this->ads->id);
        app()->call([$job, 'handle']);
        $this->assertStringContainsString('2026-10-05', $this->ads->refresh()->import_issue);
        $this->assertEquals($due->addHour(), $this->ads->next_import_at);
        foreach (['2026-09-29', '2026-09-30', '2026-10-01', '2026-10-02', '2026-10-03', '2026-10-05'] as $day) {
            $snapshot($day);
        }
        $this->travel(1)->hour();
        app()->call([$job, 'handle']);
        $this->assertNull($this->ads->refresh()->import_issue);
        $this->assertSame(7, $this->ads->days()->count());
        $this->travelTo($this->ads->next_import_at);
        $snapshot('2026-10-06');
        $this->delete(route('admin.agents.sources.schedule', [$this->business, $this->ads]))->assertRedirect();
        app()->call([$job, 'handle']);
        $this->assertNull($this->ads->refresh()->next_import_at);
        $this->assertSame(7, $this->ads->days()->count());
        Http::assertNothingSent();
    }

    public function test_delivery_queue_rechecks_access_and_keeps_a_waiting_period_open_through_worker_completion(): void
    {
        $hire = $this->assign();
        $item = $this->request($hire);
        $queue = app(\App\Services\AgentWork\DeliveryQueue::class);
        $issue = $queue->dashboard()['exceptions'][0];
        $url = route('admin.agents.delivery.update', [$this->business, $issue['key']]);
        $payload = ['operation' => 'retry', 'version' => 0, 'work' => $item->uuid];
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->assertSame('waiting_for_data', $item->refresh()->status);
        Queue::assertNotPushed(RunAgentWork::class);
        $this->ledger->ingest($this->provider, self::DAY, 1, [self::SALE]);
        $this->ledger->ingest($this->site, self::DAY, 1, []);
        $this->post($url, ['version' => 1] + $payload)->assertSessionHasNoErrors();
        Queue::assertPushed(RunAgentWork::class, 1);
        $outstanding = $queue->dashboard()['exceptions'];
        $this->assertSame('queued', $outstanding[0]['status']);
        $this->assertSame($issue['key'], $outstanding[0]['key']);
        $this->assertCount(2, $outstanding[0]['retries']);
        $this->runItem($item);
        $this->assertSame([], $queue->dashboard()['exceptions']);

        $item->refresh()->forceFill(['input_coverage' => [['complete' => false]]])->save();
        $this->post($url, ['version' => 2] + $payload)->assertSessionHasNoErrors();
        $replacement = $hire->workItems()->latest('id')->firstOrFail();
        $this->assertNotSame($item->id, $replacement->id);
        $this->assertSame('queued', $replacement->status);
        $this->runItem($replacement);
        $this->assertSame([], $queue->dashboard()['exceptions']);
    }

    public function test_native_import_issue_dispatches_once_and_cannot_be_retried_after_access_is_withdrawn(): void
    {
        $this->assign('weekly');
        $this->ads->forceFill(['import_settings' => ['platform' => 'google', 'campaigns' => []],
            'next_import_at' => now()->addHour(), 'import_issue' => 'Incomplete provider response.'])->save();
        $queue = app(\App\Services\AgentWork\DeliveryQueue::class);
        $issue = $queue->dashboard()['exceptions'][0];
        $this->assertSame('import', $issue['retry']);
        $url = route('admin.agents.delivery.update', [$this->business, $issue['key']]);
        $this->post($url, ['operation' => 'retry', 'version' => 0])->assertSessionHasNoErrors();
        $this->assertNull($queue->dashboard()['exceptions'][0]['retry']);
        $this->postJson($url, ['operation' => 'retry', 'version' => 1])->assertJsonValidationErrors('delivery');
        Queue::assertPushed(ImportAgentSource::class, 1);
        $this->ads->forceFill(['revoked_at' => now()])->save();
        $this->postJson($url, ['operation' => 'retry', 'version' => 1])->assertNotFound();
        app()->call([new ImportAgentSource($this->business->id, $this->ads->id), 'handle']);
        $this->assertSame([], $queue->dashboard()['exceptions']);
        $this->assertSame(0, $this->ads->days()->count());
        Http::assertNothingSent();
    }

    private function source(string $name, string $kind, ?Customer $business = null, string $currency = 'AUD'): AgentSource
    {
        return AgentSource::forceCreate(['name' => $name, 'kind' => $kind, 'customer_id' => ($business ?? $this->business)->id, 'currency' => $currency]);
    }

    private function assign(string $period = 'daily', string $mode = 'automatic', ?array $sources = null, bool $schedule = true): AgentHire
    {
        $daily = $period === 'daily';
        $role = $daily ? 'conversion_manager' : 'reporting_analyst';
        $sources ??= [$this->provider, $daily ? $this->site : $this->ads];
        $this->post(route('admin.agents.assign', $this->business), [
            'role' => $role, 'url' => self::URL, 'input_mode' => 'connected', 'period' => $period,
            'source_ids' => array_column($sources, 'uuid'), 'actions' => [($daily ? 'reconcile' : 'report') => $mode], 'weekly' => $schedule,
        ])->assertSessionHasNoErrors();

        return $this->business->agentHires()->where('role', $role)->sole();
    }

    private function request(AgentHire $hire, ?string $day = null): AgentWorkItem
    {
        return $this->work->request($this->admin, $this->business, $hire, $hire->role === 'conversion_manager' ? 'reconcile' : 'report', (string) Str::uuid(), $day);
    }

    private function report(AgentWorkItem $item): array
    {
        return $item->events()->where('event', 'completed')->sole()->evidence;
    }

    private function runItem(AgentWorkItem $item): void
    {
        app()->call([new RunAgentWork($item->customer_id, $item->agent_hire_id, $item->id), 'handle']);
    }

    private function tick(): void
    {
        app()->call([new DispatchAgentWork, 'handle']);
    }
}
