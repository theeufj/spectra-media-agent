<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Mail\AgentWorkspaceInvitation;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentBusinessInvitationTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'owner@citycycles.test';

    private const INPUT = ['email' => self::EMAIL, 'agents' => ['tag_manager', 'reporting_analyst']];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        $this->withoutVite();
        Http::fake();
        Mail::fake();
        Queue::fake();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($this->admin);
    }

    public function test_email_and_selected_agents_create_a_private_pending_workspace_with_no_advertising_or_permissions(): void
    {
        $roles = app(AgentCatalogue::class)->options();
        $this->get(route('admin.agents.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Operations')->has('roles', 10)->where('roles', $roles));
        $response = $this->post(route('admin.agents.invitations.store'), [
            'email' => strtoupper(self::EMAIL), 'agents' => array_column($roles, 'key'),
            'advertising_enabled' => true, 'website' => 'https://example.org', 'google_ads_customer_id' => '1234567890',
            'actions' => ['publish_tag' => 'automatic'], 'status' => 'active', 'weekly' => true,
        ])->assertSessionHasNoErrors();
        $business = Customer::where('name', self::EMAIL)->sole();
        $response->assertRedirect(route('admin.agents.show', $business))->assertSessionHas('success');
        $this->assertTrue($business->agent_invite_only);
        $this->assertFalse($business->hasAdvertising());
        $this->assertNull($business->google_ads_customer_id);
        $this->assertNull($business->website);
        $this->assertFalse($business->users()->exists());
        $this->assertFalse($business->campaigns()->exists());
        $this->assertFalse($business->adSpendCredit()->exists());
        $this->assertFalse(User::where('email', self::EMAIL)->exists());

        $hires = $business->agentHires()->orderBy('id')->get();
        $this->assertSame(array_column($roles, 'key'), $hires->pluck('role')->all());
        foreach ($hires as $hire) {
            $this->assertTrue($hire->operator_managed);
            $this->assertSame('pending', $hire->status);
            $this->assertNull($hire->payer_user_id);
            $this->assertSame('manual', $hire->recurrence);
            $this->assertNull($hire->next_run_at);
            $this->assertSame([], $hire->settings);
            $this->assertFalse($hire->rules()->exists());
            $this->assertFalse($hire->workItems()->exists());
        }

        $this->postJson(route('admin.agents.assign', $business), [
            'hire' => $hires->first()->uuid, 'version' => 1, 'role' => 'seo_auditor',
            'actions' => ['audit' => 'automatic'], 'url' => 'https://1.1.1.1/',
        ])->assertJsonValidationErrors('hire');

        Mail::assertSentCount(1);
        $mail = Mail::sent(AgentWorkspaceInvitation::class)->sole();
        $this->assertTrue($mail->hasTo(self::EMAIL));
        $this->assertSame(array_column($roles, 'name'), $mail->agents);
        $this->assertStringContainsString('Sign in with the Google Account', $mail->render());
        $this->assertStringContainsString('SEO Auditor', $mail->render());
        $invite = Invitation::where('customer_id', $business->id)->sole();
        $this->assertSame(self::EMAIL, $invite->email);
        $this->assertSame('agent_owner', $invite->role);
        $this->assertSame(WorkspaceInvitations::digest(basename($mail->acceptUrl)), $invite->token);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_existing_users_do_not_gain_membership_from_an_invite_and_resending_rotates_the_link(): void
    {
        $person = User::factory()->create(['email' => self::EMAIL]);
        $existing = Customer::factory()->createQuietly(['website' => null]);
        $person->customers()->attach($existing, ['role' => 'owner']);
        $this->post(route('admin.agents.invitations.store'), self::INPUT + ['customer_id' => $existing->id])
            ->assertSessionHasNoErrors()->assertRedirect();
        $business = Customer::where('name', self::EMAIL)->sole();
        $this->assertNotSame($existing->id, $business->id);
        $this->assertFalse($business->users()->exists());
        $this->assertTrue($person->isOwnerOf($existing));
        $this->assertSame(self::INPUT['agents'], $business->agentHires()->orderBy('id')->pluck('role')->all());
        $this->post(route('admin.agents.invite', $business), ['email' => self::EMAIL])->assertSessionHasNoErrors();
        $messages = Mail::sent(AgentWorkspaceInvitation::class);
        $this->assertCount(2, $messages);
        $this->assertSame(['Tag Manager', 'Reporting Analyst'], $messages->last()->agents);
        $invite = Invitation::where('customer_id', $business->id)->sole();
        $this->assertNotSame(WorkspaceInvitations::digest(basename($messages->first()->acceptUrl)), $invite->token);
        $this->assertSame(WorkspaceInvitations::digest(basename($messages->last()->acceptUrl)), $invite->token);
        Queue::assertNothingPushed();
    }

    public function test_adding_any_role_needs_only_the_role_and_leaves_all_access_and_work_pending(): void
    {
        $business = Customer::factory()->createQuietly(['agent_invite_only' => true, 'advertising_enabled' => false, 'website' => 'https://1.1.1.1']);
        $owner = User::factory()->create();
        $business->users()->attach($owner, ['role' => 'owner']);
        $assign = route('admin.agents.assign', $business);
        foreach (app(AgentCatalogue::class)->options() as $role) {
            $this->post($assign, ['role' => $role['key']])->assertSessionHasNoErrors()
                ->assertRedirect(route('admin.agents.show', $business));
            $hire = $business->agentHires()->where('role', $role['key'])->sole();
            $this->assertTrue($hire->usesOwnerSetup());
            $this->assertSame('pending', $hire->status);
            $this->assertSame('manual', $hire->recurrence);
            $this->assertNull($hire->next_run_at);
            $this->assertSame([], $hire->settings['tool_ids']);
            $this->assertFalse($hire->rules()->exists());
            $this->assertFalse($hire->workItems()->exists());
        }
        $this->postJson($assign, ['role' => 'unknown'])->assertJsonValidationErrors('role');
        $this->postJson($assign, ['role' => 'conversion_manager'])->assertJsonValidationErrors('role');
        $this->get(route('admin.agents.show', $business))->assertInertia(fn (Assert $page) => $page
            ->has('hires', 10)->where('hires.0.ownerSetup', true)->where('ownerWorkspaceUrl', null)->missing('tools'));
        $this->actingAs($owner)->post($assign, ['role' => 'conversion_manager'])->assertForbidden();
        $this->get(route('agents.workspace', $business))->assertInertia(fn (Assert $page) => $page
            ->has('tools')->where('studioUrl', route('agents.studio.index', $business))->missing('hires.0.settings'));
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_an_assignment_before_website_confirmation_uses_the_existing_invitation(): void
    {
        $business = app(WorkspaceInvitations::class)->create(self::EMAIL, ['reporting_analyst']);
        $invite = Invitation::where('customer_id', $business->id)->sole();
        $this->post(route('admin.agents.assign', $business), ['role' => 'seo_auditor'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($invite->token, $invite->refresh()->token);
        Mail::assertSentCount(1);
        Queue::assertNothingPushed();
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $business), ['website' => 'https://1.1.1.1', 'timezone' => 'UTC'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('active', $business->agentHires()->where('role', 'seo_auditor')->sole()->status);
        $this->assertSame('pending', $business->agentHires()->where('role', 'reporting_analyst')->sole()->status);
        Queue::assertPushed(RunAgentWork::class, 1);
    }

    public function test_only_the_owner_can_start_a_new_public_check_using_the_existing_website(): void
    {
        $business = Customer::factory()->createQuietly(['agent_invite_only' => true, 'advertising_enabled' => false, 'website' => 'https://1.1.1.1']);
        $owner = User::factory()->create();
        $business->users()->attach($owner, ['role' => 'owner']);
        foreach (['seo_auditor', 'tag_manager', 'conversion_manager'] as $role) {
            $this->post(route('admin.agents.assign', $business), compact('role'))->assertSessionHasNoErrors();
        }
        $hires = $business->agentHires()->get()->keyBy('role');
        $tag = $hires['tag_manager'];
        $url = route('agents.website', [$business, $tag]);
        $data = ['consent' => true, 'website' => $business->website];
        $this->post($url, $data)->assertNotFound();
        $this->postJson(route('admin.agents.assign', $business), [
            'hire' => $tag->uuid, 'version' => $tag->scope_version, 'role' => $tag->role,
            'url' => $business->website, 'actions' => ['inspect' => 'automatic'],
        ])->assertJsonValidationErrors('hire');
        $this->actingAs($owner)->postJson($url, [])->assertJsonValidationErrors('consent');
        $this->postJson($url, ['website' => 'https://8.8.8.8'] + $data)->assertJsonValidationErrors('website');
        $this->post(route('agents.website', [$business, $hires['conversion_manager']]), $data)->assertNotFound();
        Queue::assertNothingPushed();

        $this->from(route('admin.agents.show', $business))->post($url, $data)
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $business));
        $this->assertSame('active', $tag->refresh()->status);
        $this->assertSame('inspect', $tag->rules()->sole()->action);
        $this->assertSame('pending', $hires['seo_auditor']->refresh()->status);
        $this->post($url, $data)->assertNotFound();
        Queue::assertPushed(RunAgentWork::class, 1);
    }

    public function test_invalid_or_unprivileged_invitations_do_not_create_drafts_or_send_mail(): void
    {
        $url = route('admin.agents.invitations.store');
        $this->postJson($url, ['email' => 'bad', 'agents' => []])->assertJsonValidationErrors(['email', 'agents']);
        $this->postJson($url, ['email' => self::EMAIL, 'agents' => ['unknown']])->assertJsonValidationErrors('agents.0');
        $this->postJson($url, ['email' => self::EMAIL, 'agents' => ['seo_auditor', 'seo_auditor']])->assertJsonValidationErrors('agents.0');
        $this->postJson($url, ['email' => self::EMAIL, 'agents' => ['key' => 'seo_auditor']])->assertJsonValidationErrors('agents');
        $this->actingAs(User::factory()->create())->post($url, self::INPUT)->assertForbidden();
        $support = User::factory()->create();
        $support->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'support'])));
        $this->actingAs($support)->post($url, self::INPUT)->assertForbidden();
        config(['agent_work.enabled' => false]);
        $this->actingAs($this->admin)->post($url, self::INPUT)->assertNotFound();
        $this->assertDatabaseMissing('customers', ['name' => self::EMAIL]);
        $this->assertDatabaseMissing('invitations', ['email' => self::EMAIL]);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_mail_failure_invalidates_the_link_and_leaves_the_drafts_available_to_retry(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Transport unavailable'));
        $this->post(route('admin.agents.invitations.store'), self::INPUT)->assertSessionHasErrors('email');
        $business = Customer::where('name', self::EMAIL)->sole();
        $this->assertSame(2, $business->agentHires()->where('status', 'pending')->count());
        $this->assertDatabaseMissing('invitations', ['email' => self::EMAIL]);
    }
}
