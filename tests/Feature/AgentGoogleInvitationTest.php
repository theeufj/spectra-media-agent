<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentInvitationController;
use App\Jobs\RunAgentWork;
use App\Mail\AgentWorkspaceInvitation;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\WorkspaceInvitations;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Tests\TestCase;

final class AgentGoogleInvitationTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'invited.google@example.test';

    private Customer $business;

    private string $link;

    private MockHandler $google;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true]);
        $this->withoutVite();
        Mail::fake();
        $this->business = app(WorkspaceInvitations::class)->create(self::EMAIL, ['seo_auditor', 'tag_manager']);
        $this->link = Mail::sent(AgentWorkspaceInvitation::class)->sole()->acceptUrl;
        $this->google = new MockHandler;
        Socialite::shouldReceive('driver')->with('google')->andReturnUsing(function () {
            return (new GoogleProvider(request(), 'identity-client', 'identity-secret', route('google.callback')))
                ->setHttpClient(new Client(['handler' => HandlerStack::create($this->google)]));
        });
    }

    public function test_portal_login_and_invitation_use_the_same_isolated_google_client_and_existing_identity(): void
    {
        config([
            'services.agent_google_login.client_id' => 'portal-client', 'services.agent_google_login.client_secret' => 'portal-secret',
            'services.agent_google.client_id' => 'tools-client', 'services.agent_google.client_secret' => 'tools-secret',
            'services.google.client_id' => 'platform-client', 'services.google.client_secret' => 'platform-secret',
        ]);
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $owner->forceFill(['google_id' => 'google-user-1'])->save();
        Socialite::shouldReceive('buildProvider')->times(5)->with(GoogleProvider::class, [
            'client_id' => 'portal-client', 'client_secret' => 'portal-secret', 'redirect' => route('google.callback'),
        ])->andReturnUsing(function ($class, $config) {
            return (new GoogleProvider(request(), $config['client_id'], $config['client_secret'], $config['redirect']))
                ->setHttpClient(new Client(['handler' => HandlerStack::create($this->google)]));
        });

        $invitation = $this->post($this->link)->assertRedirect();
        parse_str(parse_url($invitation->headers->get('Location'), PHP_URL_QUERY), $invite);
        $this->assertSame('portal-client', $invite['client_id']);
        $this->finishGoogle($invite['state'])->assertRedirect(route('agents.workspace', $this->business));
        $this->assertAuthenticatedAs($owner);
        $this->post(route('logout'));

        $login = $this->get(route('google.redirect'))->assertRedirect();
        parse_str(parse_url($login->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('portal-client', $query['client_id']);
        $this->assertSame(route('google.callback'), $query['redirect_uri']);
        $this->assertEqualsCanonicalizing(['openid', 'email', 'profile'], explode(' ', $query['scope']));
        $this->finishGoogle($query['state'])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($owner);
        $this->assertSame('platform-client', config('services.google.client_id'));
        $this->assertSame('platform-secret', config('services.google.client_secret'));
        $this->assertSame('google-user-1', $owner->fresh()->google_id);
        $this->post(route('logout'));

        config(['agent_work.enabled' => false]);
        // Pausing work does not switch sign-in to the old advertising client.
        $paused = $this->get(route('google.redirect'))->assertRedirect();
        parse_str(parse_url($paused->headers->get('Location'), PHP_URL_QUERY), $pausedQuery);
        $this->assertSame('portal-client', $pausedQuery['client_id']);
    }

    public function test_google_login_returns_to_the_original_mcp_consent_request(): void
    {
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $authorization = route('agents.mcp.authorize', ['client_id' => 'test-client', 'state' => 'keep-me']);
        $this->get($authorization)->assertRedirect(route('login'));
        $this->get(route('google.redirect'))->assertRedirect();
        $this->finishGoogle(session('state'))->assertRedirect($authorization)
            ->assertSessionMissing(['agent_google_login', 'state', 'url.intended']);
        $this->assertAuthenticatedAs($owner);
    }

    public function test_partial_portal_config_does_not_mix_clients_or_consume_the_invitation(): void
    {
        config(['services.google.client_id' => 'platform', 'services.google.client_secret' => 'platform-secret']);
        foreach ([
            ['tools-client', 'tools-secret', '', ''],
            ['', '', 'login-client', 'login-secret'],
            ['tools-client', 'tools-secret', 'login-client', ''],
            ['tools-client', 'tools-secret', 'tools-client', 'login-secret'],
            ['tools-client', 'tools-secret', 'login-client', 'tools-secret'],
        ] as [$id, $secret, $loginId, $loginSecret]) {
            config(['services.agent_google.client_id' => $id, 'services.agent_google.client_secret' => $secret,
                'services.agent_google_login.client_id' => $loginId, 'services.agent_google_login.client_secret' => $loginSecret]);
            $this->post($this->link)->assertRedirect($this->link)->assertSessionHasErrors('google');
            $this->get(route('google.redirect'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
            $this->assertGuest();
        }
        $this->assertDatabaseHas('invitations', ['customer_id' => $this->business->id]);
    }

    public function test_switching_portal_projects_during_sign_in_invalidates_the_old_oauth_attempt(): void
    {
        $state = $this->begin();
        config(['services.agent_google.client_id' => 'new-client', 'services.agent_google.client_secret' => 'new-secret',
            'services.agent_google_login.client_id' => 'login-client', 'services.agent_google_login.client_secret' => 'login-secret']);
        $this->get(route('google.callback', ['state' => $state, 'code' => 'old']))
            ->assertRedirect(route('login'))->assertSessionHasErrors('email')->assertSessionMissing('state');
        $this->assertGuest();
        $this->assertDatabaseHas('invitations', ['customer_id' => $this->business->id]);
    }

    public function test_the_invitation_requires_google_and_requests_no_business_data(): void
    {
        $this->get($this->link)->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')->assertInertia(fn (Assert $page) => $page->component('Agents/Invitation')
            ->where('googleOnly', true)->where('agents', ['SEO Auditor', 'Tag Manager'])->where('email', self::EMAIL))
            ->assertDontSee('googletagmanager.com');
        $response = $this->withHeader('X-Inertia', 'true')->post($this->link, [
            'googleOnly' => false, 'name' => 'Forced owner', 'password' => 'Not-a-password-1!',
            'password_confirmation' => 'Not-a-password-1!', 'role' => 'admin',
        ])->assertStatus(409);
        $url = $response->headers->get('X-Inertia-Location');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['openid', 'email', 'profile'], explode(' ', $query['scope']));
        $this->assertSame('select_account', $query['prompt']);
        $this->assertSame('online', $query['access_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(route('google.callback'), $query['redirect_uri']);
        $this->assertSame(session('state'), $query['state']);
        $this->assertStringNotContainsString(basename($this->link), $url);
        $this->assertStringNotContainsString(basename($this->link), json_encode(session(AgentInvitationController::GOOGLE_INTENT)));
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
        $this->assertGuest();
    }

    public function test_consented_milestones_require_a_redeemed_invitation_first_setup_and_new_live_connection(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-K6YKBRF4VG']);
        url()->useOrigin('https://sitetospend.com');
        url()->forceHttps();
        $this->withUnencryptedCookie('sts_analytics', 'v1.yes');

        $this->finishGoogle($this->begin(), ['email_verified' => false])
            ->assertSessionHasErrors('google')->assertSessionMissing('portal_milestone');
        $this->finishGoogle($this->begin())->assertRedirect(route('agents.workspace', $this->business))
            ->assertSessionHas('portal_milestone', 'invitation_accepted');
        $workspace = route('agents.workspace', $this->business);
        $this->get($workspace)->assertInertia(fn (Assert $page) => $page->where('portalMilestone.name', 'invitation_accepted')
            ->has('portalMilestone.nonce')->has('portalMilestone', 2));
        $this->get($workspace)->assertInertia(fn (Assert $page) => $page->where('portalMilestone', null));

        $setup = route('agents.setup', $this->business);
        $data = ['website' => 'https://1.1.1.1/shop', 'timezone' => 'UTC'];
        $this->post($setup, [])->assertSessionHasErrors('website')->assertSessionMissing('portal_milestone');
        $this->post($setup, $data)->assertSessionHasNoErrors()->assertSessionHas('portal_milestone', 'business_setup_complete');
        $this->get($workspace)->assertInertia(fn (Assert $page) => $page->where('portalMilestone.name', 'business_setup_complete'));
        $this->post($setup, $data)->assertSessionHasErrors('website')->assertSessionMissing('portal_milestone');

        Http::fake(['https://www.clarity.ms/*' => Http::response([
            ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '42']]],
        ])]);
        $url = route('agents.tools.share', [$this->business, 'clarity']);
        $input = ['consent' => true, 'tool_token' => 'private-token', 'recipientIds' => []];
        $this->post($url, $input)->assertSessionHasNoErrors()->assertSessionHas('portal_milestone', 'source_connected');
        $this->get($workspace)->assertInertia(fn (Assert $page) => $page->where('portalMilestone.name', 'source_connected'));
        $this->post($url, $input)->assertSessionHasNoErrors()->assertSessionMissing('portal_milestone');
    }

    public function test_new_google_owner_can_select_a_container_and_receive_a_checked_report_without_a_password(): void
    {
        config(['services.google.client_id' => 'client', 'services.google.client_secret' => 'test-secret']);
        $this->finishGoogle($this->begin())->assertRedirect(route('agents.workspace', $this->business));
        $this->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page->has('tools', 3)->where('canApprove', true));
        $this->post(route('agents.setup', $this->business), ['website' => 'https://1.1.1.1/shop', 'timezone' => 'UTC'])->assertSessionHasNoErrors();
        $gtm = 'https://tagmanager.googleapis.com/tagmanager/v2/accounts/123';
        $path = 'accounts/123/containers/456';
        $token = ['scope' => 'https://www.googleapis.com/auth/tagmanager.readonly', 'access_token' => 'read-token'];
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::sequence()->push($token + ['refresh_token' => 'offline-secret'])->push($token),
            'https://tagmanager.googleapis.com/tagmanager/v2/accounts' => Http::response(['account' => [['path' => 'accounts/123']]]),
            $gtm.'/containers' => Http::response(['container' => [['path' => $path, 'name' => 'Website']]]),
            $gtm.'/containers/456/versions:live' => Http::response([
                'containerVersionId' => '13', 'container' => ['path' => $path, 'publicId' => 'GTM-EXPECTED'],
                'tag' => [['name' => 'private-tag-details']],
            ]),
            'https://1.1.1.1/shop' => Http::response('<html><head><script src="https://www.googletagmanager.com/gtm.js?id=GTM-OTHER"></script></head><body><h1>Repairs</h1></body></html>'),
        ]);
        $response = $this->post(route('agents.google.start', [$this->business, 'gtm']))->assertRedirect();
        parse_str(parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get(route('google.callback', ['state' => $query['state'], 'code' => 'tool-code']))->assertSessionHasNoErrors();
        $choices = $this->get(route('agents.workspace', $this->business))->inertiaProps('choices');
        $this->post(route('agents.google.select', [$this->business, 'gtm']), ['selection' => $choices['selection'], 'resource_id' => $path])
            ->assertRedirect()->assertSessionHasNoErrors();
        $hire = $this->business->agentHires()->where('role', 'tag_manager')->sole();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $this->assertSame('13', array_column($report['metrics'], 'value', 'label')['Live GTM version']);
        $this->assertStringContainsString('GTM-EXPECTED could not be identified', $report['findings'][0]['detail']);
        $this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('offline-secret')->assertDontSee('private-tag-details');
        Http::assertNotSent(fn ($request) => str_starts_with($request->url(), 'https://tagmanager.googleapis.com/') && $request->method() !== 'GET');
    }

    public function test_verified_google_signup_joins_only_the_invited_workspace_and_consumes_the_link_once(): void
    {
        $state = $this->begin();
        $this->finishGoogle($state, ['email' => strtoupper(self::EMAIL)])
            ->assertRedirect(route('agents.workspace', $this->business))
            ->assertSessionHas('active_customer_id', $this->business->id)
            ->assertSessionMissing(AgentInvitationController::GOOGLE_INTENT)->assertSessionMissing('state')->assertSessionMissing('code_verifier');
        $owner = User::where('email', self::EMAIL)->sole();
        $this->assertAuthenticatedAs($owner);
        $this->assertSame('Verified owner', $owner->name);
        $this->assertSame('google-user-1', $owner->google_id);
        $this->assertTrue($owner->hasVerifiedEmail());
        $this->assertTrue($owner->isOwnerOf($this->business));
        $this->assertFalse($owner->canAccessAdmin());
        $this->assertFalse($owner->subscriptions()->exists());
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->business->agentHires()->where('status', '!=', 'pending')->exists());
        $this->assertStringNotContainsString('discard-google-', json_encode([$owner->getAttributes(), session()->all()]));
        $this->assertDatabaseMissing('invitations', ['customer_id' => $this->business->id]);
        $this->get($this->link)->assertNotFound();
        $this->post($this->link)->assertNotFound();
        $this->post(route('logout'));
        $this->get(route('google.callback', ['state' => $state, 'code' => 'replay']))->assertRedirect(route('login'));
        $this->assertGuest();
        Mail::assertSentCount(1);
        Queue::assertNothingPushed();
    }

    public function test_wrong_or_unverified_google_identity_cannot_redeem_but_can_retry(): void
    {
        foreach ([['email_verified' => false], ['email' => 'other@example.test'], ['sub' => null]] as $bad) {
            $this->finishGoogle($this->begin(), $bad)->assertRedirect($this->link)->assertSessionHasErrors('google');
            $this->assertGuest();
            $this->assertFalse(User::where('email', self::EMAIL)->exists());
        }
        $this->finishGoogle($this->begin())->assertRedirect(route('agents.workspace', $this->business));
    }

    public function test_cancelled_google_sign_in_can_retry_and_other_states_do_not_redeem(): void
    {
        $state = $this->begin();
        $this->get(route('google.callback', ['state' => $state, 'error' => 'access_denied']))
            ->assertRedirect($this->link)->assertSessionHasErrors('google')->assertSessionMissing('state');
        $this->begin();
        $this->get(route('google.callback', ['state' => 'wrong-state', 'code' => 'unused']))
            ->assertRedirect(route('login'))->assertSessionMissing(AgentInvitationController::GOOGLE_INTENT);
        $state = $this->begin();
        $this->travel(11)->minutes();
        $this->get(route('google.callback', ['state' => $state, 'code' => 'unused']))
            ->assertRedirect(route('login'))->assertSessionMissing('state');
        $this->assertGuest();
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
        $this->assertDatabaseHas('invitations', ['customer_id' => $this->business->id]);
    }

    public function test_revocation_while_at_google_prevents_login_and_account_creation(): void
    {
        $state = $this->begin();
        Invitation::where('customer_id', $this->business->id)->delete();
        $this->finishGoogle($state)->assertNotFound();
        $this->assertGuest();
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
    }

    public function test_existing_account_retains_password_and_can_manage_agents_without_an_admin_challenge(): void
    {
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $owner->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $owner->forceFill(['two_factor_secret' => 'ABCDEF', 'two_factor_confirmed_at' => now()])->save();
        $this->get($this->link)->assertOk();
        config(['auth.admin_require_2fa' => true]);
        $this->finishGoogle($this->begin())->assertRedirect(route('agents.workspace', $this->business));
        $this->assertAuthenticatedAs($owner);
        $this->assertSame($owner->password, $owner->fresh()->password);
        $this->assertTrue($owner->isOwnerOf($this->business));
        $this->get(route('admin.agents.index'))->assertOk();
        $this->get('/admin/two-factor/challenge')->assertNotFound();
        $this->assertTrue($owner->fresh()->hasTwoFactorEnabled());
    }

    public function test_google_subject_cannot_be_replaced_or_used_to_sign_in_to_another_account(): void
    {
        $owner = User::factory()->create(['email' => self::EMAIL]);
        $owner->forceFill(['google_id' => 'original-google-id'])->save();
        $this->finishGoogle($this->begin())->assertForbidden();
        $this->assertGuest();
        $this->assertFalse($owner->isOwnerOf($this->business));
        $this->assertSame('original-google-id', $owner->fresh()->google_id);
        $this->get(route('google.redirect'))->assertRedirect();
        $this->finishGoogle(session('state'))->assertRedirect(route('login'))->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_changing_signed_in_user_while_at_google_does_not_switch_accounts(): void
    {
        $state = $this->begin();
        $other = User::factory()->create();
        $this->actingAs($other)->get(route('google.callback', ['state' => $state, 'code' => 'unused']))
            ->assertRedirect(route('login'))->assertSessionMissing('state');
        $this->assertAuthenticatedAs($other);
        $this->assertFalse($other->isOwnerOf($this->business));
        $this->assertFalse(User::where('email', self::EMAIL)->exists());
    }

    public function test_inviting_a_team_member_replaces_owner_links_and_keeps_owner_access_private(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $owner = User::factory()->create();
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $url = route('admin.agents.invite', $this->business);
        $this->actingAs($admin)->post($url, ['email' => self::EMAIL, 'role' => 'member'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('logout'));
        $this->get($this->link)->assertNotFound();
        $mail = Mail::sent(AgentWorkspaceInvitation::class)->last();
        $this->assertTrue($mail->member);
        $this->link = $mail->acceptUrl;
        $this->get($this->link)->assertOk()->assertInertia(fn (Assert $page) => $page->where('member', true));
        $this->post($this->link, ['role' => 'owner'])->assertRedirect();
        $this->finishGoogle(session('state'))->assertRedirect(route('agents.workspace', $this->business));
        $member = User::where('email', self::EMAIL)->sole();
        $this->assertAuthenticatedAs($member);
        $this->assertFalse($member->isOwnerOf($this->business));
        $this->get(route('agents.workspace', $this->business))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canApprove', false)->missing('connectionsUrl'));
        $this->actingAs($admin)->delete(route('admin.agents.members.remove', [$this->business, $owner->uuid]))->assertNotFound();
        $this->delete(route('admin.agents.members.remove', [$this->business, $member->uuid]))->assertRedirect();
        $this->assertFalse($member->customers()->whereKey($this->business->id)->exists());
        $this->assertTrue($owner->isOwnerOf($this->business));
    }

    private function begin(): string
    {
        $this->post($this->link)->assertRedirect();

        return session('state');
    }

    private function finishGoogle(string $state, array $changes = []): TestResponse
    {
        $this->google->append(new Response(200, [], json_encode([
            'access_token' => 'discard-google-access', 'refresh_token' => 'discard-google-refresh',
        ], JSON_THROW_ON_ERROR)));
        $this->google->append(new Response(200, [], json_encode(array_replace([
            'sub' => 'google-user-1', 'email' => self::EMAIL, 'email_verified' => true,
            'name' => 'Verified owner',
        ], $changes), JSON_THROW_ON_ERROR)));

        return $this->get(route('google.callback', ['state' => $state, 'code' => 'identity-code']));
    }
}
