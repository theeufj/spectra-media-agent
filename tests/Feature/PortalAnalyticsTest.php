<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Invitation;
use App\Models\LearnArticle;
use App\Models\User;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\PortalAnalytics;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class PortalAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_clarity_is_configured_only_for_clean_guest_documents_without_a_script_or_csrf_token(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.portal_analytics.clarity_project_id' => 'abc123demo', 'services.portal_analytics.measurement_id' => null]);
        foreach (['/', '/privacy-policy', '/terms-of-service'] as $path) {
            $this->get('https://sitetospend.com'.$path)->assertOk()
                ->assertSee('window.portalClarityId = "abc123demo"', false)
                ->assertDontSee('name="csrf-token"', false)
                ->assertDontSee('window.portalTag', false)
                ->assertDontSee('clarity.ms/tag/');
        }
        $this->get('https://sitetospend.com/login')->assertOk()
            ->assertDontSee('window.portalClarityId', false)->assertSee('name="csrf-token"', false);
        $this->get('https://sitetospend.com/', ['X-Inertia' => 'true'])->assertDontSee('abc123demo');
        $this->get('https://sitetospend.com/', ['X-Requested-With' => 'XMLHttpRequest'])->assertDontSee('abc123demo');
        foreach (['http://sitetospend.com/', 'https://localhost/', 'https://www.sitetospend.com/',
            'https://sitetospend.com/?utm_campaign=private', 'https://sitetospend.com/privacy-policy?code=private'] as $url) {
            $this->get($url)->assertDontSee('window.portalClarityId', false);
        }
    }

    public function test_named_public_routes_exclude_signed_in_visitors_and_session_messages_from_replay(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.portal_analytics.clarity_project_id' => 'abc123demo']);
        $this->withSession(['flash' => ['message' => 'A private notice']])
            ->get('https://sitetospend.com/')->assertOk()->assertSee('A private notice')->assertDontSee('window.portalClarityId', false);
        $this->flushSession();
        $errors = (new ViewErrorBag)->put('default', new MessageBag(['email' => ['Private error']]));
        $this->withSession(['errors' => $errors])
            ->get('https://sitetospend.com/')->assertOk()->assertSee('Private error')->assertDontSee('window.portalClarityId', false);
        $this->flushSession();
        $this->actingAs(User::factory()->create());
        foreach (['/', '/privacy-policy', '/terms-of-service'] as $path) {
            $this->get('https://sitetospend.com'.$path)->assertOk()
                ->assertDontSee('window.portalClarityId', false)->assertSee('name="csrf-token"', false);
        }
    }

    public function test_clarity_never_reaches_a_guest_invitation_or_signed_in_workspace(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.portal_analytics.clarity_project_id' => 'abc123demo', 'agent_work.enabled' => true]);
        $business = Customer::factory()->create(['advertising_enabled' => false, 'agent_invite_only' => true]);
        Invitation::create([
            'customer_id' => $business->id, 'email' => 'guest@example.test', 'role' => 'agent_owner',
            'token' => WorkspaceInvitations::digest('private-invite'),
        ]);
        $this->get('https://sitetospend.com/agent-invitations/private-invite')->assertOk()
            ->assertSee('guest@example.test')->assertDontSee('window.portalClarityId', false);
        $owner = User::factory()->create();
        $owner->customers()->attach($business, ['role' => 'owner']);
        $this->actingAs($owner)->get("https://sitetospend.com/businesses/{$business->uuid}/agents")->assertOk()
            ->assertSee('name="csrf-token"', false)->assertDontSee('window.portalClarityId', false);
    }

    public function test_clarity_requires_production_and_a_valid_project_id_regardless_of_google_consent(): void
    {
        config(['services.portal_analytics.clarity_project_id' => 'abc123demo', 'services.portal_analytics.measurement_id' => 'G-ABCDEF1234']);
        $this->withUnencryptedCookie('sts_analytics', 'v1.yes')->get('https://sitetospend.com/')->assertOk()
            ->assertSee('window.portalTag', false)->assertDontSee('window.portalClarityId', false);
        $this->app->detectEnvironment(fn () => 'production');
        foreach ([null, '', 'abc123demo/bad', 'abc123demo";bad()'] as $id) {
            config(['services.portal_analytics.clarity_project_id' => $id]);
            $this->get('https://sitetospend.com/')->assertOk()
                ->assertSee('window.portalTag', false)->assertDontSee('window.portalClarityId', false);
        }
    }

    public function test_loader_is_opt_in_and_only_configured_on_the_portal_origin(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-ABCDEF1234']);
        $this->get('https://sitetospend.com/')->assertOk()
            ->assertSee('window.portalTag', false)
            ->assertSee("tag.src = 'https://www.googletagmanager.com/gtag/js?id=G-ABCDEF1234'", false)
            ->assertDontSee('src="https://www.googletagmanager.com', false);
        $this->get('https://sitetospend.com/privacy-policy')->assertOk()->assertSee('id="site-analytics"', false);
        $this->get('https://localhost/')->assertDontSee('window.portalTag', false);
        $this->get('http://sitetospend.com/')->assertDontSee('window.portalTag', false);
        config(['services.portal_analytics.measurement_id' => "G-ABCDEF1234';bad()"]);
        $this->get('https://sitetospend.com/')->assertDontSee('window.portalTag', false);
    }

    public function test_milestones_require_the_opted_in_visitor_and_recognised_action(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-ABCDEF1234']);
        foreach ([null, 'v1.no', 'yes', 'v1.yes', 'v2.yes', 'v2.no', 'v3.yes'] as $cookie) {
            $this->get('https://sitetospend.com/')->assertOk();
            session()->forget('portal_milestone');
            request()->cookies->set('sts_analytics', $cookie);
            PortalAnalytics::milestone('unexpected_data');
            $this->assertFalse(session()->has('portal_milestone'));
            PortalAnalytics::milestone('business_setup_complete');
            $this->assertSame(in_array($cookie, ['v1.yes', 'v2.yes'], true), session()->has('portal_milestone'));
        }
    }

    public function test_a_published_article_has_a_clean_canonical_for_analytics_without_session_replay(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.portal_analytics.measurement_id' => 'G-ABCDEF1234', 'services.portal_analytics.clarity_project_id' => 'abc123demo']);
        $path = LearnArticle::live()->firstOrFail()->path();
        $url = 'https://sitetospend.com'.$path;
        $this->get($url.'?utm_source=external')->assertOk()
            ->assertSee('window.portalTag', false)->assertDontSee('window.portalClarityId', false)
            ->assertInertia(fn ($page) => $page->component('Learn/Show')->where('article.url', $path)->where('meta.canonical', $url));
    }
}
