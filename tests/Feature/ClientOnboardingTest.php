<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ClientOnboardingTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        Queue::fake();
        Mail::fake();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->owner = User::factory()->create();
        $this->actingAs($this->admin);
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'conversion_manager']);
    }

    private function progress(): ?array
    {
        $response = $this->actingAs($this->admin)->get(route('admin.agents.index'))->assertOk();

        return $response->viewData('page')['props']['pilot'][$this->business->uuid] ?? null;
    }

    private function track(bool $track = true): void
    {
        $this->post(route('admin.agents.pilot', $this->business), compact('track'))
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.agents.index'));
    }

    public function test_only_explicitly_tracked_clients_appear_and_tracking_changes_no_access_or_invitations(): void
    {
        Mail::fake();
        $this->assertNull($this->progress());
        $this->track();
        $this->assertSame('invited', $this->progress()['owner']);
        $this->assertSame(['setup', 'setup'], array_column($this->progress()['agents'], 'status'));
        $started = $this->business->refresh()->getAttribute('agent_pilot_started_at');
        $this->assertNotNull($started);
        $this->assertArrayNotHasKey('agent_pilot_started_at', $this->business->toArray());
        $this->travel(8)->days();
        $this->track();
        $this->assertSame($started, $this->business->refresh()->getAttribute('agent_pilot_started_at'));
        $this->assertSame('expired', $this->progress()['owner']);
        $this->track(false);
        $this->assertNull($this->progress());
        $this->assertSame(1, Invitation::where('customer_id', $this->business->id)->count());
        $this->assertFalse($this->business->users()->exists());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_only_admins_can_track_and_only_in_an_invite_only_workspace(): void
    {
        $url = route('admin.agents.pilot', $this->business);
        $this->postJson($url, ['track' => 'yes'])->assertJsonValidationErrors('track');
        foreach ([['is_sandbox' => true], ['advertising_enabled' => true], ['agent_invite_only' => false]] as $attrs) {
            $other = Customer::factory()->createQuietly($attrs + ['advertising_enabled' => false, 'agent_invite_only' => true]);
            $this->post(route('admin.agents.pilot', $other), ['track' => true])->assertNotFound();
        }
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post($url, ['track' => true])->assertForbidden();
        $this->get(route('admin.agents.index'))->assertForbidden();
        $this->assertNull($this->progress());
    }

    public function test_only_a_named_owner_can_accept_the_exact_agreed_report_and_corrections_keep_the_original_decision(): void
    {
        $this->track();
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), ['website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney'])
            ->assertSessionHasNoErrors();
        $this->business->refresh();
        $this->post(route('agents.tools.share', [$this->business, 'events']), [
            'consent' => true, 'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'events'),
            'events_csv' => "source,reference\nprovider,private1\nwebsite,private2",
        ])->assertSessionHasNoErrors();
        Mail::fake();
        $this->assertSame('unbriefed', $this->progress()['baseline']);
        $this->assertSame($this->owner->name, $this->progress()['sources'][0]['person']);
        $operator = route('admin.agents.show', $this->business);
        $record = route('admin.agents.brief', $this->business);
        $accept = route('agents.baseline.accept', $this->business);
        $workspace = route('agents.workspace', $this->business);
        $page = $this->get($operator)->assertOk()->viewData('page')['props']['pilotBrief'];
        $source = collect($page['choices'])->first(fn ($option) => str_contains($option['label'], 'Conversion Manager'));
        $this->assertNotNull($source);
        $today = now('Australia/Sydney');
        $input = ['version' => 0, 'source' => $source['id'], 'outcome' => 'Reconcile bookings', 'reviewer' => $this->owner->email,
            'start' => $today->toDateString(), 'end' => $today->toDateString(), 'due' => $today->copy()->addDay()->toDateString()];
        $this->post($record, ['reviewer' => 'other@example.com'] + $input)->assertSessionHasErrors('source');
        $this->post($record, $input)->assertSessionHasNoErrors()->assertRedirect($operator);
        $this->post($record, $input)->assertSessionHasErrors('version');
        $this->assertSame('waiting', $this->progress()['baseline']);
        $this->actingAs($this->owner)->post($record, $input)->assertForbidden();
        Http::fake([$this->business->website => Http::response('<html><head><title>Bike service</title></head><body><h1>Repairs</h1></body></html>')]);
        $decision = ['version' => 1, 'confirm' => true, 'action' => 'Verify unrecorded bookings', 'assignee' => 'Pat', 'due' => $input['due']];
        foreach (['seo_auditor', 'conversion_manager'] as $role) {
            $hire = $this->business->agentHires()->where('role', $role)->sole();
            $item = $hire->workItems()->where('status', 'queued')->sole();
            (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
            $this->assertSame('completed', $item->refresh()->status);
            if ($role === 'seo_auditor') {
                $this->post($accept, ['work' => $item->uuid] + $decision)->assertSessionHasErrors('work');
                $this->assertSame('waiting', $this->progress()['baseline']);
                $this->actingAs($this->owner);
            }
        }
        $decision['work'] = $item->uuid;
        $this->assertSame('review', $this->progress()['baseline']);
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->post($accept, $decision)->assertNotFound();
        $page = $this->actingAs($this->owner)->get($workspace)->assertOk()->viewData('page')['props']['pilotBrief'];
        $this->assertTrue($page['canAccept']);
        $this->assertSame($item->uuid, $page['report']['uuid']);
        $this->assertArrayNotHasKey('reviewers', $page);
        $this->post($accept, $decision)->assertSessionHasNoErrors()->assertRedirect($workspace);
        $this->post($accept, ['assignee' => 'Changed'] + $decision)->assertSessionHasNoErrors();
        $this->assertSame('accepted', $this->progress()['baseline']);
        $item->forceFill(['needs_refresh' => true])->save();
        $this->assertSame('recheck', $this->progress()['baseline']);
        $this->post($record, ['version' => 1] + $input)->assertSessionHasNoErrors();
        $this->assertSame('waiting', $this->progress()['baseline']);
        $this->actingAs($this->owner)->post($accept, ['version' => 2] + $decision)->assertSessionHasErrors('work');
        $page = $this->get($workspace)->assertOk()->viewData('page')['props']['pilotBrief'];
        $this->assertCount(1, $page['history']);
        $this->assertSame('Pat', $page['history'][0]['assignee']);
        $this->assertSame(2, $page['version']);
        $this->assertFalse($page['accepted']);
        Mail::assertNothingOutgoing();
    }

    public function test_ready_website_and_granted_roles_need_a_current_complete_report_and_valid_owner(): void
    {
        $this->track();
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->assertSame('accepted', $this->progress()['owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), ['website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney'])
            ->assertSessionHasNoErrors();
        $this->business->refresh();
        $this->assertSame(['queued', 'setup'], array_column($this->progress()['agents'], 'status'));

        $this->actingAs($this->owner)->post(route('agents.tools.share', [$this->business, 'events']), [
            'consent' => true, 'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'events'),
            'events_csv' => "source,reference\nprovider,private1\nwebsite,private2",
        ])->assertSessionHasNoErrors();
        Http::fake([$this->business->website => Http::response('<html><head><title>Bike service</title></head><body><h1>Repairs</h1></body></html>')]);
        foreach ($this->business->agentHires()->get() as $hire) {
            $item = $hire->workItems()->where('status', 'queued')->sole();
            (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
            $this->assertSame('completed', $item->refresh()->status);
        }
        $this->assertSame(['reported', 'reported'], array_column($this->progress()['agents'], 'status'));
        $this->assertStringNotContainsString('private1', json_encode($this->progress()));
        $seo = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $report = $seo->workItems()->sole();
        $followUp = $seo->workItems()->create([
            'customer_id' => $this->business->id, 'trigger' => 'manual', 'request_key' => 'follow-up',
            'action' => $report->action, 'target' => $report->target, 'scope_version' => $report->scope_version,
            'status' => 'queued', 'deadline_at' => now()->addHour(),
        ]);
        $this->assertSame('reported', $this->progress()['agents'][0]['status']);
        $followUp->update(['status' => 'failed']);
        $this->assertSame('retry', $this->progress()['agents'][0]['status']);
        $followUp->update(['status' => 'cancelled']);
        $report->forceFill(['needs_refresh' => true])->save();
        $this->assertSame('retry', $this->progress()['agents'][0]['status']);
        $report->forceFill(['needs_refresh' => false])->save();
        $report->events()->where('event', 'completed')->sole()->forceFill(['evidence' => [
            'title' => 'SEO audit', 'findings' => [['title' => 'Could not read search data']],
        ]])->save();
        $this->assertSame('retry', $this->progress()['agents'][0]['status']);
        $seo->forceFill(['status' => 'paused'])->save();
        AgentToolGrant::forCustomer($this->business)->where('tool', 'events')->delete();
        $this->assertSame(['paused', 'setup'], array_column($this->progress()['agents'], 'status'));
        $this->owner->forceFill(['email_verified_at' => null])->save();
        $this->assertNotSame('accepted', $this->progress()['owner']);
    }
}
