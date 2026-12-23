<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\SignupFunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\LegacyTestCase;

class SignupFunnelTrafficTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const SITE = 'https://sitetospend.com';

    private function visit(string $path): TestResponse
    {
        $response = $this->get(self::SITE.$path);
        foreach ([config('session.cookie'), 'sts_test'] as $key) {
            if ($cookie = $response->getCookie($key, false)) {
                if ($cookie->getExpiresTime() && $cookie->getExpiresTime() <= now()->timestamp) {
                    unset($this->unencryptedCookies[$key]);
                } else {
                    $this->withUnencryptedCookie($key, $cookie->getValue());
                }
            }
        }

        return $response;
    }

    private function journey(): string
    {
        $id = session('sitetospend_signup_journey');
        $this->assertIsString($id);

        return $id;
    }

    public function test_fetchers_never_create_journeys_or_add_stages_to_an_existing_session(): void
    {
        $before = DB::table('signup_funnel_journeys')->count();
        foreach (['Google-InspectionTool/1.0', 'GoogleOther', 'Lightpanda/1.0', 'Googlebot/2.1',
            'HeadlessChrome/132', 'Meta-ExternalAgent/1.1', 'ChatGPT-User/1.0', 'facebookexternalhit/1.1'] as $ua) {
            $this->withHeader('User-Agent', 'Mozilla/5.0 '.$ua)->visit('/')->assertOk();
        }
        $this->assertDatabaseCount('signup_funnel_journeys', $before);

        $this->withHeader('User-Agent', 'Mozilla/5.0 iPhone Mobile [FBAN/FBIOS;FBAV/500]')->visit('/')->assertOk();
        $id = $this->journey();
        $this->withHeader('User-Agent', 'Lightpanda/1.0')->withCredentials()
            ->postJson(self::SITE.'/funnel/stages', ['stage' => 'preview_succeeded'])->assertNoContent();
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'preview_succeeded']);
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'exclusion_reason' => null]);
    }

    public function test_production_toggle_cleans_the_address_marks_this_guest_and_resumes_on_a_fresh_journey(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->visit('/')->assertOk();
        $id = $this->journey();
        $this->travelTo(now()->startOfSecond());
        $response = $this->visit('/?sts_test=1&utm_source=google')
            ->assertRedirect(self::SITE.'/?utm_source=google')->assertCookie('sts_test', '1');
        $cookie = $response->getCookie('sts_test', false);
        $this->assertNotSame('1', $cookie->getValue());
        $this->assertSame(now()->addDays(30)->timestamp, $cookie->getExpiresTime());
        $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        $this->assertNull($cookie->getDomain());
        $this->visit('/?utm_source=google')->assertOk();
        $this->assertSame($id, $this->journey());
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'exclusion_reason' => 'internal_test']);

        // The persistent flag also applies after a session expires.
        $this->app['session']->invalidate();
        unset($this->unencryptedCookies[config('session.cookie')]);
        $this->visit('/pricing')->assertOk();
        $test = $this->journey();
        $this->assertNotSame($id, $test);
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $test, 'exclusion_reason' => 'internal_test']);

        $before = DB::table('signup_funnel_journeys')->count();
        $this->visit('/?sts_test=0')->assertOk()->assertSee('test mode is off')->assertCookieExpired('sts_test');
        $this->assertDatabaseCount('signup_funnel_journeys', $before);
        $this->visit('/')->assertOk();
        $this->assertNotSame($test, $this->journey());
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $this->journey(), 'exclusion_reason' => null]);
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $test, 'exclusion_reason' => 'internal_test']);
    }

    public function test_header_marks_the_session_through_registration_and_later_payment(): void
    {
        Mail::fake();
        Notification::fake();
        $this->withHeader('X-STS-Test', '1')->visit('/')->assertOk()->assertCookieMissing('sts_test');
        $id = $this->journey();
        $this->flushHeaders();
        $this->withCredentials()->postJson(self::SITE.'/funnel/stages', ['stage' => 'preview_succeeded'])->assertNoContent();
        $this->visit('/register')->assertOk();
        $this->post(self::SITE.'/register', ['name' => 'Test Session', 'email' => 'sts-test@example.test',
            'password' => 'Password!23456', 'password_confirmation' => 'Password!23456'])->assertRedirect();
        $user = User::where('email', 'sts-test@example.test')->sole();
        $this->assertSame($id, $user->signup_funnel_journey_id);
        $this->visit('/?sts_test=0')->assertCookieExpired('sts_test');
        app(SignupFunnel::class)->paid($user, now()->addMinute());
        foreach (['preview_succeeded', 'signup_completed', 'paid_subscription'] as $stage) {
            $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => $stage]);
        }
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'exclusion_reason' => 'internal_test']);
    }

    public function test_toggle_cannot_exclude_a_previous_signup_or_append_test_stages_to_it(): void
    {
        $this->visit('/')->assertOk();
        $id = $this->journey();
        $user = User::factory()->create(['tenant_key' => 'sitetospend', 'signup_funnel_journey_id' => $id]);
        $this->actingAs($user)->withHeader('Sec-Fetch-Site', 'cross-site')->visit('/?sts_test=1')->assertRedirect();
        $this->flushHeaders();
        $this->withCredentials()->postJson(self::SITE.'/funnel/stages', ['stage' => 'preview_succeeded'])->assertNoContent();
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'exclusion_reason' => null]);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'preview_succeeded']);
        $this->assertSame($id, $user->fresh()->signup_funnel_journey_id);
    }

    public function test_staff_signing_in_excludes_only_their_guest_visit(): void
    {
        $admin = User::factory()->create(['tenant_key' => 'sitetospend']);
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->visit('/')->assertOk();
        $other = $this->journey();
        $this->app['session']->invalidate();
        $this->unencryptedCookies = [];
        $this->visit('/')->assertOk();
        $id = $this->journey();
        $this->post(self::SITE.'/login', ['email' => $admin->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($admin);
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'exclusion_reason' => 'internal_test']);
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $other, 'exclusion_reason' => null]);
    }

    public function test_browser_conversion_log_skips_automation_and_internal_testing(): void
    {
        $before = DB::table('spectra_conversion_events')->count();
        foreach ([['User-Agent' => 'Lightpanda/1.0'], ['X-STS-Test' => '1']] as $headers) {
            $this->flushHeaders()->withHeaders($headers)->withCredentials()
                ->postJson(self::SITE.'/spectra/conversion', ['event' => 'pricing_visit'])->assertOk();
            $this->assertDatabaseCount('spectra_conversion_events', $before);
        }
        $this->flushHeaders();
        $this->app['session']->invalidate();
        $this->unencryptedCookies = [];
        $this->withCredentials()->postJson(self::SITE.'/spectra/conversion', ['event' => 'pricing_visit'])->assertOk();
        $this->assertDatabaseCount('spectra_conversion_events', $before + 1);
    }

    public function test_other_hosts_and_privacy_opt_out_cannot_start_testing(): void
    {
        $this->get('https://realpropertyads.com/?sts_test=1')->assertCookieMissing('sts_test');
        $before = DB::table('signup_funnel_journeys')->count();
        $this->withHeader('Sec-GPC', '1')->visit('/?sts_test=1')->assertCookieMissing('sts_test');
        $this->flushHeaders();
        $this->withHeader('X-STS-Test', '1')->visit('/')->assertOk();
        $this->assertDatabaseCount('signup_funnel_journeys', $before);
    }
}
