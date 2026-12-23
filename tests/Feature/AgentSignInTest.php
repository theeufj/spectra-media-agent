<?php

namespace Tests\Feature;

use App\Mail\AgentWorkspaceInvitation;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\LandingLead;
use App\Models\Role;
use App\Models\User;
use App\Notifications\VerifyEmailAddress;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

class AgentSignInTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'invited-owner@example.test';

    private const PASSWORD = 'Long-enough-password-1!';

    private User $admin;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [],
            'services.cloudflare.turnstile_site_key' => null]);
        $this->withoutVite();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'website' => null, 'tenant_key' => 'sitetospend']);
        Queue::fake();
        Http::fake();
        Mail::fake();
        Notification::fake();
    }

    public function test_no_public_signup_or_hiring_even_with_an_old_link_or_session(): void
    {
        config(['agent_work.signup_enabled' => true]);
        $this->withSession(['agent_hire_intent' => 'seo_auditor'])->get('/')
            ->assertInertia(fn (Assert $page) => $page->component('Agents/Discover'))->assertDontSee('googletagmanager.com');
        $this->get('/login?agent=seo_auditor')->assertInertia(fn (Assert $page) => $page->where('inviteOnly', true))
            ->assertDontSee('googletagmanager.com');
        $this->get('/register?demo_url=https://example.test')->assertNotFound();
        $this->post('/register', $this->profile())->assertNotFound();
        $this->post('/auth/google/register', $this->profile())->assertNotFound();
        $this->get('/agents/seo-auditor')->assertNotFound();
        $this->actingAs(User::factory()->create())->post('/agents/seo-auditor', ['business' => 'new'])->assertNotFound();
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
        $this->assertFalse($this->business->agentHires()->exists());
        Mail::assertNothingOutgoing();
    }

    public function test_only_admin_can_invite_and_only_the_invited_address_is_registered_without_ads_or_billing(): void
    {
        $lead = LandingLead::create(['email' => self::EMAIL]);
        $member = User::factory()->create();
        $member->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($member)->post(route('admin.agents.invite', $this->business), ['email' => self::EMAIL])->assertForbidden();
        $this->post("/customers/{$this->business->getRouteKey()}/invitations", ['email' => self::EMAIL, 'role' => 'marketing'])->assertNotFound();
        $link = $this->invite();
        $invite = Invitation::where('customer_id', $this->business->id)->sole();
        $this->get("/invitations/accept/{$invite->token}")->assertNotFound();
        $this->assertStringNotContainsString($invite->token, $link);
        $this->get($link)->assertInertia(fn (Assert $page) => $page->component('Agents/Invitation')
            ->where('email', self::EMAIL)->where('existing', false));
        $this->assertGuest();
        $this->post($link, ['email' => 'wrong@example.test', 'role' => 'admin'] + $this->profile())
            ->assertRedirect(route('agents.workspace', $this->business))->assertSessionHas('active_customer_id', $this->business->id);
        $owner = User::where('email', self::EMAIL)->sole();
        $this->assertAuthenticatedAs($owner);
        $this->assertTrue($owner->hasVerifiedEmail());
        $this->assertFalse($owner->isFullAdmin());
        $this->assertTrue($owner->isOwnerOf($this->business));
        $this->assertNull($lead->fresh()->converted_user_id);
        $this->assertNull($lead->fresh()->converted_at);
        $this->assertFalse($owner->subscriptions()->exists());
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->business->adSpendCredit()->exists());
        $this->get($link)->assertNotFound();
        $this->post($link)->assertNotFound();
        $this->get(route('dashboard'))->assertRedirect(route('agents.workspace', $this->business));
        $this->get(route('agents.workspace', $this->business))->assertOk();
        Mail::assertSentCount(1);
        Notification::assertNothingSent();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_existing_accounts_must_sign_in_with_the_exact_invited_identity_and_confirm(): void
    {
        $owner = User::factory()->create(['email' => self::EMAIL, 'password' => self::PASSWORD]);
        $other = User::factory()->create();
        $link = $this->invite();
        $this->get($link)->assertRedirect(route('login'));
        $this->post($link, $this->profile())->assertForbidden();
        $this->assertGuest();
        $this->actingAs($other)->get($link)->assertForbidden();
        $this->post($link)->assertForbidden();
        $this->post(route('logout'));
        $this->get($link)->assertRedirect(route('login'));
        $this->post(route('login'), ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertRedirect($link);
        $this->get($link)->assertInertia(fn (Assert $page) => $page->where('existing', true));
        $this->assertFalse($owner->isOwnerOf($this->business));
        $this->post($link)->assertRedirect(route('agents.workspace', $this->business));
        $this->assertTrue($owner->isOwnerOf($this->business));
        $this->assertFalse($other->isOwnerOf($this->business));
    }

    public function test_unverified_existing_contact_verifies_and_returns_to_the_invitation_without_ad_onboarding(): void
    {
        $owner = User::factory()->unverified()->create(['email' => self::EMAIL]);
        $link = $this->invite();
        $this->actingAs($owner)->get($link)->assertRedirect(route('verification.notice'));
        $this->post($link)->assertForbidden();
        $this->assertFalse($owner->isOwnerOf($this->business));
        $this->post(route('verification.send'));
        $verification = Notification::sent($owner, VerifyEmailAddress::class)->sole()->toMail($owner)->actionUrl;
        $this->get($verification)->assertRedirect($link);
        $this->post($link)->assertRedirect(route('agents.workspace', $this->business));
        $this->assertTrue($owner->isOwnerOf($this->business));
        Mail::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_resending_revocation_expiration_and_switch_are_enforced_at_acceptance(): void
    {
        $old = $this->invite();
        $new = $this->invite();
        $this->post($old, $this->profile())->assertNotFound();
        $invite = Invitation::where('customer_id', $this->business->id)->sole();
        $this->actingAs($this->admin)->delete(route('admin.agents.revoke', [$this->business, $invite->id]))->assertRedirect();
        $this->post(route('logout'));
        $this->post($new, $this->profile())->assertNotFound();
        $latest = $this->invite();
        config(['agent_work.enabled' => false]);
        $this->post($latest, $this->profile())->assertNotFound();
        config(['agent_work.enabled' => true]);
        $this->travel(8)->days();
        $this->get($latest)->assertGone();
        $this->post($latest, $this->profile())->assertGone();
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
    }

    public function test_google_cannot_create_an_uninvited_account_but_can_sign_in_an_existing_owner(): void
    {
        $google = (new GoogleUser)->setRaw(['email_verified' => true])->map(['id' => 'owner', 'email' => self::EMAIL, 'name' => 'Owner']);
        $provider = $this->createMock(Provider::class);
        $provider->expects($this->exactly(2))->method('user')->willReturn($google);
        Socialite::shouldReceive('driver')->with('google')->twice()->andReturn($provider);
        $this->withSession(['agent_google_login' => ['portal_id' => null]])->get(route('google.callback'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->withSession(['agent_google_login' => ['portal_id' => null]])->get(route('google.callback'))->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_password_sign_in_preserves_mcp_authorization_and_does_not_require_admin_enrolment(): void
    {
        config(['auth.admin_require_2fa' => true]);
        $this->admin->forceFill(['password' => self::PASSWORD])->save();
        $credentials = ['email' => $this->admin->email, 'password' => self::PASSWORD];
        $authorization = route('agents.mcp.authorize', ['client_id' => 'test-client', 'state' => 'original-return']);
        $this->get($authorization)->assertRedirect(route('login'));
        $this->post(route('login'), $credentials)->assertRedirect($authorization);
        $this->assertAuthenticatedAs($this->admin);
        $this->post(route('logout'))->assertRedirect('/');
        $this->assertGuest();
        $this->post(route('login'), $credentials)->assertRedirect(route('admin.agents.index'));
        $this->get(route('admin.agents.index'))->assertOk();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_handover_and_signup_callbacks_do_not_create_accounts_or_consume_google_codes(): void
    {
        Socialite::shouldReceive('driver')->never();
        $this->withSession([
            'setup_google_identity' => ['user_id' => $this->admin->id],
            'oauth_signup_measurement' => ['consent' => true],
            'oauth_demo_url' => 'https://example.org',
            'oauth_signup_ad_preview' => 'stale-preview',
            'state' => 'old-state',
        ])->get(route('google.callback', ['state' => 'old-state', 'code' => 'old-code']))
            ->assertRedirect(route('login'))->assertSessionHasErrors('email')
            ->assertSessionMissing(['state', 'setup_google_identity', 'oauth_signup_measurement', 'oauth_demo_url', 'oauth_signup_ad_preview']);
        $this->assertGuest();
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    private function invite(): string
    {
        $this->actingAs($this->admin)->post(route('admin.agents.invite', $this->business), ['email' => self::EMAIL])
            ->assertSessionHasNoErrors()->assertRedirect();
        $message = Mail::sent(AgentWorkspaceInvitation::class)->last();
        $this->assertTrue($message->hasTo(self::EMAIL));
        $this->assertStringContainsString($message->acceptUrl, $message->render());
        $this->post(route('logout'));

        return $message->acceptUrl;
    }

    private function profile(): array
    {
        return ['email' => self::EMAIL, 'name' => 'Owner', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
    }
}
