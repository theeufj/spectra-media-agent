<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Connectors\BusinessFeeds;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\SourceLedger;
use App\Services\AgentWork\WorkspaceInvitations;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class AgentFeedCheckTest extends TestCase
{
    use DatabaseTransactions;

    private const END = '2026-03-02';

    private const ORDER = ['reference' => 'PrivateRef', 'status' => 'confirmed', 'amount_cents' => 10000, 'refunded_cents' => 2500];

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        // 1am in Sydney. The second is already closed locally.
        $this->travelTo(CarbonImmutable::parse('2026-03-02 14:00 UTC'));
        $owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($owner->email, ['reporting_analyst']);
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh();
    }

    private function feed(string $kind, array $rows, int $days = 7): AgentSource
    {
        $source = AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'name' => $kind.Str::random(6), 'kind' => $kind, 'currency' => 'AUD',
            'token_hash' => hash('sha256', Str::random(64)),
        ]);
        foreach (range(1, $days) as $ago) {
            app(SourceLedger::class)->ingest($source, now('Australia/Sydney')->subDays($ago)->toDateString(), 1, $ago === 1 ? $rows : []);
        }

        return $source;
    }

    private function save(array $sources, array $agents = []): string
    {
        $feeds = array_column($sources, 'uuid');
        $this->post(route('agents.feeds.save', $this->business), [
            'version' => 'new', 'consent' => true, 'feeds' => $feeds, 'agents' => $agents,
        ])->assertSessionHasNoErrors();
        $access = app(BusinessFeeds::class)->options($this->business);
        $this->assertSame(self::END, $access['lastClosedDay']);

        return $access['version'];
    }

    private function compare(string $version, array $changes = []): TestResponse
    {
        return $this->postJson(route('agents.feeds.compare', $this->business), $changes + [
            'version' => $version, 'measure' => 'net_cents', 'control' => '75', 'currency' => 'AUD', 'end' => self::END,
        ]);
    }

    public function test_sample_checks_the_daily_wire_format_and_business_day_without_storing_data(): void
    {
        $url = route('agents.feeds.sample', $this->business);
        $sample = ['day' => self::END, 'revision' => 1, 'rows' => [self::ORDER]];
        $check = fn (array $changes) => $this->postJson($url, ['kind' => 'provider', 'sample' => json_encode($changes + $sample)]);
        $check([])->assertOk()->assertExactJson(['day' => self::END, 'revision' => 1, 'count' => 1]);
        $check(['rows' => []])->assertOk()->assertJsonPath('count', 0);
        $check(['rows' => (object) []])->assertJsonValidationErrors('snapshot');
        $check(['day' => '2026-03-03'])->assertJsonValidationErrors('day');
        $check(['rows' => [self::ORDER, self::ORDER]])->assertJsonValidationErrors('rows');
        $check(['rows' => [self::ORDER + ['email' => 'private@example.test']]])
            ->assertJsonValidationErrors('rows')->assertDontSee('private@example.test');
        $this->post($url, ['sample' => json_encode($sample)])->assertStatus(415);
        $this->assertSame(0, AgentSourceDay::forCustomer($this->business)->count());
        $this->assertSame(0, AgentWorkItem::forCustomer($this->business)->count());
    }

    public function test_an_owner_can_reconcile_before_sharing_and_see_only_aggregates(): void
    {
        $provider = $this->feed('provider', [self::ORDER]);
        $events = $this->feed('website', [
            ['reference' => 'PrivateRef', 'event_id' => 'First', 'kind' => 'enquiry', 'source' => 'search'],
            ['reference' => 'PrivateRef', 'event_id' => 'Retry', 'kind' => 'enquiry', 'source' => 'search'],
            ['reference' => 'Unmatched', 'event_id' => 'Second', 'kind' => 'booking'],
        ]);
        $ads = $this->feed('performance', [['source' => 'search', 'clicks' => 10, 'conversions' => 1, 'spend_cents' => 2500]]);
        app(SourceLedger::class)->ingest($provider, self::END, 1, [self::ORDER]);
        $version = $this->save([$provider, $events, $ads]);
        $response = $this->compare($version)->assertOk()->assertJsonPath('start', '2026-02-24')
            ->assertJsonPath('comparison.status', 'match')->assertJsonPath('comparison.observed', 'AUD 75.00')
            ->assertDontSee('PrivateRef')->assertDontSee('Unmatched');
        $metrics = array_column($response->json('metrics'), 'value', 'label');
        foreach (['Matched ROAS' => '3.00×', 'Refunds' => 'AUD 25.00', 'Confirmed orders' => '1',
            'Enquiries' => '1', 'Bookings without an order' => '1', 'Orders without linked enquiries' => '0'] as $key => $expected) {
            $this->assertSame($expected, $metrics[$key]);
        }
        $this->compare($version, ['control' => '75.01'])->assertOk()
            ->assertJsonPath('comparison.status', 'difference')->assertJsonPath('comparison.difference', 'AUD -0.01');
        $this->assertSame(21, AgentSourceDay::forCustomer($this->business)->count());
        $this->assertSame(0, AgentWorkItem::forCustomer($this->business)->count());
        Http::assertNothingSent();
    }

    public function test_lead_only_uses_confirmed_zero_only_after_every_day_is_supplied(): void
    {
        $events = $this->feed('website', [], 6);
        $version = $this->save([$events]);
        $measure = ['measure' => 'enquiries', 'control' => '0'];
        $this->compare($version, $measure)->assertOk()->assertJsonPath('missing.website', 1)
            ->assertJsonPath('comparison.status', 'unknown')->assertJsonPath('comparison.observed', null)->assertDontSee('ROAS');
        app(SourceLedger::class)->ingest($events, '2026-02-24', 1, []);
        $this->compare($version, $measure)->assertOk()->assertJsonPath('comparison.status', 'match')
            ->assertJsonPath('comparison.observed', '0')->assertDontSee('ROAS');
        $this->compare($version)->assertJsonValidationErrors('measure');
        $this->compare($version, ['measure' => 'bookings', 'control' => '1.3'])->assertJsonValidationErrors('control');
    }

    public function test_two_feeds_claiming_the_same_ad_spend_are_rejected(): void
    {
        $rows = [['source' => 'search', 'clicks' => 10, 'conversions' => 1, 'spend_cents' => 2500]];
        $version = $this->save([$this->feed('performance', $rows), $this->feed('performance', $rows)]);
        $this->compare($version, ['measure' => 'spend_cents', 'control' => '50'])->assertJsonValidationErrors('feeds');
    }

    public function test_private_checks_reject_stale_or_substituted_selection_currency_and_foreign_users(): void
    {
        $source = $this->feed('provider', []);
        $ads = $this->feed('performance', []);
        $version = $this->save([$source, $ads]);
        $this->compare('new')->assertJsonValidationErrors('feeds');
        $this->compare($version, ['feeds' => [$source->uuid]])->assertJsonValidationErrors('feeds');
        $this->compare($version, ['currency' => 'USD'])->assertJsonValidationErrors('currency');
        $this->compare($version, ['end' => '2026-03-03'])->assertJsonValidationErrors('end');
        $this->compare($version, ['control' => '0.001'])->assertJsonValidationErrors('control');
        $ads->forceFill(['currency' => 'USD'])->save();
        $this->compare($version)->assertJsonValidationErrors('feeds');
        $source->forceFill(['revoked_at' => now()])->save();
        $this->compare($version)->assertJsonValidationErrors('feeds');
        $this->actingAs(User::factory()->create());
        $this->compare($version)->assertNotFound();
        $this->postJson(route('agents.feeds.sample', $this->business))->assertNotFound();
    }

    public function test_the_baseline_uses_the_feed_currency_and_requires_a_new_decision_after_a_correction(): void
    {
        config(['auth.admin_require_2fa' => false]);
        $business = $this->business;
        $owner = $business->users()->sole();
        $admin = User::factory()->create();
        $admin->roles()->attach(\App\Models\Role::unguarded(fn () => \App\Models\Role::firstOrCreate(['name' => 'admin'])));
        $business->forceFill(['currency_code' => 'USD', 'agent_pilot_started_at' => now()])->saveQuietly();
        $source = $this->feed('provider', [self::ORDER]);
        $hire = $business->agentHires()->sole();
        $this->save([$source], [$hire->uuid]);
        $read = function () use ($hire, $business) {
            $work = $hire->workItems()->where('status', 'queued')->sole();
            (new RunAgentWork($business->id, $hire->id, $work->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
            $this->assertSame('completed', $work->refresh()->status);

            return $work->uuid;
        };
        $brief = fn () => $this->get(route('agents.workspace', $business))->assertOk()->viewData('page')['props']['pilotBrief'];
        $record = function (int $version) use ($business, $admin, $owner, $source) {
            $choice = $this->actingAs($admin)->get(route('admin.agents.show', $business))->assertOk()
                ->viewData('page')['props']['pilotBrief']['choices'][0];
            $this->assertStringContainsString($source->name, $choice['label']);
            $this->assertSame('AUD', $choice['currency']);
            $this->post(route('admin.agents.brief', $business), [
                'version' => $version, 'outcome' => 'Net receipts', 'source' => $choice['id'], 'reviewer' => $owner->email,
                'start' => '2026-02-24', 'end' => self::END, 'due' => '2026-03-04',
            ])->assertSessionHasNoErrors();
            $this->actingAs($owner);
        };
        $accept = fn (int $version, string $work) => $this->post(route('agents.baseline.accept', $business), [
            'version' => $version, 'work' => $work, 'confirm' => true,
            'action' => 'Recheck net receipts', 'assignee' => 'Pat', 'due' => '2026-03-04',
        ]);
        $first = $read();
        $record(0);
        $this->assertSame('AUD', $brief()['details']['currency']);
        $accept(1, $first)->assertSessionHasNoErrors();
        $this->assertTrue($brief()['accepted']);
        app(SourceLedger::class)->ingest($source, self::END, 2, [['refunded_cents' => 3000] + self::ORDER]);
        $this->assertFalse($brief()['accepted']);
        $this->post(route('agents.tools.refresh', [$business, 'business_feeds']))->assertSessionHasNoErrors();
        $second = $read();
        $this->assertFalse($brief()['accepted']);
        $record(1);
        $accept(2, $first)->assertSessionHasErrors('work');
        $accept(2, $second)->assertSessionHasNoErrors();
        $this->assertTrue($brief()['accepted']);
        $this->assertSame([$second, $first], array_column($brief()['history'], 'work'));
        $this->travel(1)->day();
        $health = app(BusinessFeeds::class)->options($business)['health'];
        $this->assertSame(self::END, $health['coverage']['end']);
        $this->assertSame(['2026-03-03'], $health['availability']['missing']);
        $this->assertSame('partial', $health['state']);
        app(SourceLedger::class)->ingest($source, '2026-03-03', 1, []);
        $this->assertSame('stale', app(BusinessFeeds::class)->options($business)['health']['state']);
        $this->assertTrue($brief()['accepted']);
    }

    public function test_correcting_a_refund_updates_the_check_and_marks_portal_and_mcp_reports_outdated(): void
    {
        $provider = $this->feed('provider', [self::ORDER]);
        $hire = $this->business->agentHires()->sole();
        $version = $this->save([$provider], [$hire->uuid]);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));
        $mcp = fn () => app(AgentReader::class)->report($hire->refresh())['work']['outdated'];
        $portal = fn () => $this->get(route('agents.workspace', $this->business))->assertOk()
            ->viewData('page')['props']['hires'][0]['items'][0]['outdated'];
        $this->assertFalse($mcp());
        $this->assertFalse($portal());
        app(SourceLedger::class)->ingest($provider, self::END, 2, [['refunded_cents' => 3000] + self::ORDER]);
        $this->compare($version)->assertOk()->assertJsonPath('comparison.observed', 'AUD 70.00');
        $this->assertTrue($mcp());
        $this->assertTrue($portal());
    }
}
