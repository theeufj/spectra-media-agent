<?php

namespace Tests\Feature;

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
            ->component('Agents/Operations')->has('roles', 7)->where('roles', $roles));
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
