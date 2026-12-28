<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentDeliveryIssue;
use App\Models\AgentHire;
use App\Models\AgentWeeklyReview;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\DeliveryHealth;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AgentDeliveryTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private Customer $business;

    private AgentHire $hire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'auth.admin_require_2fa' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-10-05 12:10', 'Australia/Sydney')->utc());
        Mail::fake();
        Queue::fake();
        Http::fake();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($this->admin);
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney']);
        $this->hire = app(AgentHires::class)->assign($this->admin, $this->business, 'conversion_manager',
            ['url' => 'https://1.1.1.1/services', 'events_csv' => "source,reference\nprovider,PRIVATE-1234\nwebsite,PRIVATE-1234"],
            ['reconcile' => 'automatic'], false, null, null);
    }

    private function failDelivery(): AgentWorkItem
    {
        $work = app(AgentWork::class);
        $item = $work->request($this->admin, $this->business, $this->hire, 'reconcile', (string) Str::uuid());
        $attempt = $work->claim($this->business->id, $this->hire->id, $item->id);
        $this->assertNotNull($attempt);
        $this->assertTrue($work->fail($attempt, new AgentIssue('unavailable', 'Provider unavailable.')));

        return $item;
    }

    /** @phpstan-impure */
    private function issues(): array
    {
        return $this->get(route('admin.agents.index'))->assertOk()->assertDontSee('PRIVATE-1234')
            ->viewData('page')['props']['exceptions'];
    }

    public function test_a_provider_outage_stays_one_issue_until_a_valid_result_and_replay_never_dispatches_twice(): void
    {
        $this->failDelivery();
        $latest = $this->failDelivery();
        $rows = $this->issues();
        $this->assertCount(1, $rows);
        $this->assertSame($latest->uuid, $rows[0]['work']);
        $url = route('admin.agents.delivery.update', [$this->business, $rows[0]['key']]);
        $this->post($url, ['operation' => 'assign', 'version' => 0, 'assignee' => $this->admin->id, 'due' => '2026-10-05T06:15:00.000Z'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, ['operation' => 'acknowledge', 'version' => 1])->assertSessionHasNoErrors();
        $attempt = ['operation' => 'retry', 'version' => 2, 'work' => $latest->uuid];
        $this->post($url, $attempt)->assertSessionHasNoErrors()->assertRedirect();
        $this->postJson($url, $attempt)->assertJsonValidationErrors('delivery');
        Queue::assertPushed(RunAgentWork::class, 1);
        $issue = $this->issues()[0];
        $this->assertSame($rows[0]['key'], $issue['key']);
        $this->assertSame('queued', $issue['status']);
        $this->assertSame($this->admin->id, $issue['assignee']);
        $this->assertSame($this->admin->id, $issue['acknowledged_by']);
        $this->assertCount(1, $issue['retries']);
        $this->assertSame('06:15', AgentDeliveryIssue::sole()->due_at?->format('H:i'));

        $item = $this->hire->workItems()->latest('id')->firstOrFail();
        $item->forceFill(['status' => 'completed'])->save();
        $item->record('completed', null, ['title' => 'Limited', 'findings' => [['title' => 'Could not read CRM']]]);
        $this->assertCount(1, $this->issues());
        $this->post($url, ['operation' => 'retry', 'version' => 3, 'work' => $item->uuid])->assertSessionHasNoErrors();
        $last = $this->hire->workItems()->latest('id')->firstOrFail();
        $job = new RunAgentWork($this->business->id, $this->hire->id, $last->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertSame('completed', $last->refresh()->status);
        $this->assertSame(1, $last->attempts);
        $this->assertSame([], $this->issues());
        $this->assertCount(2, AgentDeliveryIssue::sole()->retries);
        $this->postJson($url, $attempt)->assertNotFound();
        $this->failDelivery();
        $this->assertNull($this->issues()[0]['acknowledged_by']);
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_access_is_rechecked_for_the_specific_delivery_and_writes_have_no_retry(): void
    {
        $item = $this->failDelivery();
        $row = $this->issues()[0];
        $payload = ['operation' => 'retry', 'version' => 0, 'work' => $item->uuid];
        $url = route('admin.agents.delivery.update', [$this->business, $row['key']]);
        $other = Customer::factory()->create(['advertising_enabled' => false]);
        $this->postJson(route('admin.agents.delivery.update', [$other, $row['key']]), $payload)->assertNotFound();
        $owner = User::factory()->create();
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $this->postJson($url, ['operation' => 'assign', 'version' => 0, 'assignee' => $owner->id])->assertJsonValidationErrors('assignee');
        $this->actingAs($owner)->postJson($url, $payload)->assertForbidden();
        $this->actingAs($this->admin);
        $this->hire->rules()->update(['mode' => 'blocked']);
        $this->postJson($url, $payload)->assertJsonValidationErrors('action');
        $item->forceFill(['action' => 'publish_tag'])->save();
        $this->assertNull($this->issues()[0]['retry']);
        $this->postJson($url, $payload)->assertJsonValidationErrors('delivery');
        $this->hire->forceFill(['status' => 'paused'])->save();
        $this->postJson($url, $payload)->assertNotFound();
        Queue::assertNothingPushed();
        $this->assertSame(0, AgentDeliveryIssue::count());
    }

    public function test_delegated_work_cannot_be_reissued_as_manual_or_repeated_after_owner_denial(): void
    {
        $item = $this->failDelivery();
        $item->forceFill(['trigger' => 'scheduled', 'request_key' => 'plan:'.Str::uuid()])->save();
        $issue = $this->issues()[0];
        $url = route('admin.agents.delivery.update', [$this->business, $issue['key']]);
        $payload = ['operation' => 'retry', 'version' => 0, 'work' => $item->uuid];
        $this->assertNull($issue['retry']);
        $this->postJson($url, $payload)->assertJsonValidationErrors('delivery');
        $item->forceFill(['trigger' => 'manual', 'request_key' => (string) Str::uuid()])->save();
        $this->hire->rules()->update(['mode' => 'approval']);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $next = $this->hire->workItems()->latest('id')->firstOrFail();
        $this->assertSame('awaiting_approval', $next->status);
        $next->forceFill(['status' => 'cancelled'])->save();
        $this->assertNull($this->issues()[0]['retry']);
        $this->postJson($url, ['version' => 1] + $payload)->assertJsonValidationErrors('delivery');
        Queue::assertNothingPushed();
    }

    public function test_pilot_deadlines_follow_the_business_clock_and_clear_only_for_the_reviewed_week(): void
    {
        $this->business->forceFill(['agent_invite_only' => true, 'agent_pilot_started_at' => now()->subDays(6)])->save();
        $row = $this->issues()[0];
        $this->assertSame('2026-09-28', $row['week']);
        $this->assertSame('overdue', $row['status']);
        $this->post(route('admin.agents.delivery.deadline', $this->business), ['day' => 1, 'time' => '09:30'])->assertSessionHasNoErrors();
        $this->assertSame('due', $this->issues()[0]['status']);
        $this->travelTo(CarbonImmutable::parse('2026-10-05 22:31 UTC'));
        $this->assertSame('overdue', $this->issues()[0]['status']);
        $decision = ['customer_id' => $this->business->id, 'week_start' => '2026-09-28',
            'timezone' => 'Australia/Sydney', 'assessment' => ['quality' => 0, 'staff' => 0, 'reports' => 0, 'issues' => 0]];
        AgentWeeklyReview::create(['revision' => 1, 'created_at' => now()->subDays(3)] + $decision);
        $this->assertStringContainsString('confirm review', $this->issues()[0]['issue']);
        AgentWeeklyReview::create(['revision' => 2] + $decision);
        $this->assertSame([], $this->issues());
        $decision['assessment']['staff'] = 12;
        AgentWeeklyReview::create(['revision' => 3] + $decision);
        $this->assertStringContainsString('Activity changed', $this->issues()[0]['issue']);
    }

    public function test_external_health_check_detects_a_missed_worker_and_a_stalled_report_even_with_a_fresh_tick(): void
    {
        $this->artisan('agents:delivery-health')->assertFailed();
        app()->call([new DispatchAgentWork, 'handle']);
        $this->artisan('agents:delivery-health')->assertSuccessful();
        $item = app(AgentWork::class)->request($this->admin, $this->business, $this->hire, 'reconcile', (string) Str::uuid());
        $this->travel(16)->minutes();
        $this->artisan('agents:delivery-health')->assertFailed();
        DeliveryHealth::heartbeat();
        $this->artisan('agents:delivery-health')->assertFailed();
        $this->assertSame(1, DeliveryHealth::check()['stalled']);
        $this->assertSame($item->uuid, $this->issues()[0]['work']);
        $item->touch();
        $this->artisan('agents:delivery-health')->assertSuccessful();
    }
}
