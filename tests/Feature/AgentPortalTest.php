<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentPortalTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_portal_cannot_fall_back_to_public_registration_or_campaign_checkout(): void
    {
        $this->assertFalse(config('agent_work.legacy'));
        $this->assertCount(10, config('agent_work.roles'));
        $this->assertTrue(Route::has('agents.connections.index'));
        $this->assertTrue(Route::has('agents.mcp.authorize'));
        $this->assertTrue(Route::has('agent-sources.days.store'));
        foreach (['register', 'admin.two-factor.show', 'cashier.payment', 'cashier.webhook', 'horizon.index',
            'tracking.touchpoint', 'stripe.webhook', 'campaigns.index', 'quick-start', 'subscriptions.index',
            'admin.revenue.index', 'resend.webhook', 'admin.users.index'] as $name) {
            $this->assertFalse(Route::has($name), $name);
        }
        foreach ([true, false] as $enabled) {
            config(['agent_work.enabled' => $enabled]);
            $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Agents/Discover')->where('inviteOnly', true)
                ->missing('stripePublishableKey')->missing('conversionTargets')->missing('purchaseTracking'))
                ->assertDontSee('googletagmanager.com')->assertDontSee('admin.two-factor');
            $this->get('/register')->assertNotFound();
            $this->post('/auth/google/register')->assertNotFound();
            $this->post('/api/stripe/webhook')->assertNotFound();
        }
        foreach (['/pricing', '/quick-start', '/campaigns', '/admin/revenue', '/admin/two-factor',
            '/horizon', '/admin/users', '/billing', '/stripe/payment/123', '/features'] as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->get('/admin')->assertRedirect(route('login'));
        $this->get('/admin/agents')->assertRedirect(route('login'));
        $this->get('/privacy-policy')->assertOk()->assertSee('Privacy Policy')->assertSee('id="google-data"', false)
            ->assertSee('id="publishing"', false)->assertSee('id="google-publishing"', false)
            ->assertSee('pages_manage_posts')->assertSee('business_management')->assertSee('instagram_content_publish')->assertSee('business.manage')
            ->assertSee('Confirm disconnect')->assertSee('support@sitetospend.com')->assertDontSee('googletagmanager.com');
        $this->get('/terms-of-service')->assertOk()->assertSee('Terms of Service');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_admin_bookmarks_and_existing_enrolments_lead_to_verified_agent_operations_only(): void
    {
        config(['auth.admin_require_2fa' => true]);
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin/agents')->assertForbidden();
        $this->get('/admin')->assertForbidden();
        $user->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'support'])));
        $this->actingAs($user->fresh())->get('/admin/agents')->assertForbidden();
        $admin = User::factory()->unverified()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($admin)->get('/admin/agents')->assertRedirect(route('verification.notice'));
        $admin->forceFill(['email_verified_at' => now(), 'two_factor_secret' => 'OLD', 'two_factor_confirmed_at' => now()])->save();
        foreach (['/admin', '/admin/dashboard', '/dashboard'] as $uri) {
            $this->get($uri)->assertRedirect(route('admin.agents.index'));
        }
        $this->get('/admin/agents')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Operations')->where('auth.user.isAdmin', true)
            ->missing('auth.user.two_factor_secret')->missing('auth.user.subscription_plan'));
        $this->assertTrue($admin->refresh()->hasTwoFactorEnabled());
        $admin->forceFill(['banned_at' => now()])->save();
        $this->get('/admin/agents')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_dashboard_ignores_old_session_and_only_switches_between_assigned_agent_businesses(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->get('/dashboard')->assertRedirect(route('landing'));
        $legacy = Customer::factory()->create(['advertising_enabled' => true]);
        $sandbox = Customer::factory()->create(['advertising_enabled' => false, 'is_sandbox' => true]);
        [$first, $second, $unrelated] = Customer::factory()->count(3)->create(['advertising_enabled' => false, 'agent_invite_only' => true]);
        foreach ([$legacy, $sandbox, $first, $second] as $business) {
            $owner->customers()->attach($business, ['role' => 'owner']);
        }
        $this->withSession(['active_customer_id' => $legacy->id])->get('/dashboard')
            ->assertRedirect(route('agents.workspace', $first))->assertSessionHas('active_customer_id', $first->id);
        $this->get(route('agents.workspace', $first))->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Workspace')->has('auth.user.customers', 2)
            ->where('auth.user.customers.0.uuid', $first->uuid)->missing('auth.user.active_customer.advertising_enabled')
            ->missing('business.advertising_enabled')->missing('impersonation'));
        $this->post(route('customers.switch', $second))->assertRedirect(route('agents.workspace', $second));
        foreach ([$legacy, $sandbox, $unrelated] as $hidden) {
            $this->get(route('agents.workspace', $hidden))->assertNotFound();
            $this->post(route('customers.switch', $hidden))->assertNotFound();
        }
        $this->get('/dashboard')->assertRedirect(route('agents.workspace', $second));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }
}
