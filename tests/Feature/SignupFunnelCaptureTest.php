<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Tests\LegacyTestCase;

class SignupFunnelCaptureTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const SITE = 'https://sitetospend.com';

    private const PAID = '/?utm_source=google&utm_medium=performance_max&utm_campaign=spectra_9&utm_content=strategy_11';

    private const MOBILE_RECOVERY_STAGES = ['mobile_website_invalid', 'mobile_website_corrected', 'mobile_recovery_shown'];

    private function visit(string $path): TestResponse
    {
        $res = $this->get(self::SITE.$path);
        $session = $res->getCookie(config('session.cookie'), false);
        if ($session) {
            $this->withUnencryptedCookie(config('session.cookie'), $session->getValue());
        }

        return $res;
    }

    private function currentJourneyId(): string
    {
        $id = session('sitetospend_signup_journey');
        $this->assertIsString($id);

        return $id;
    }

    private function stage(string $stage, array $other = []): TestResponse
    {
        return $this->withCredentials()->postJson(self::SITE.'/funnel/stages', ['stage' => $stage, ...$other]);
    }

    public function test_visible_homepage_is_measurable_before_react_and_never_from_a_get_alone(): void
    {
        $this->visit(self::PAID)->assertOk()->assertSeeInOrder(['media="print"', 'visibleHomepage-', 'assets/app-', '<main'], false);
        $id = $this->currentJourneyId();
        $this->assertSame(['landing_view'], DB::table('signup_funnel_stages')->where('journey_id', $id)->pluck('stage')->all());
        $this->stage('landing_visible')->assertNoContent()->assertHeader('X-Funnel-Status', 'recorded');
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'home_preview_ready']);

        foreach ([['Purpose' => 'prefetch'], ['Sec-Purpose' => 'prerender'], ['User-Agent' => 'Googlebot/2.1'], ['DNT' => '1']] as $headers) {
            $this->flushHeaders()->withHeaders($headers)->visit('/')->assertOk()->assertDontSee('visibleHomepage-');
        }
    }

    public function test_form_ready_recovers_a_dropped_visibility_post_and_replays_stay_in_one_paid_session(): void
    {
        $this->visit(self::PAID)->assertOk();
        $id = $this->currentJourneyId();
        foreach (['home_preview_ready', 'home_preview_ready', 'landing_visible'] as $stage) {
            $response = $this->stage($stage)->assertNoContent()->assertHeader('X-Funnel-Status', 'recorded');
            $this->assertSame([], $response->headers->getCookies());
        }
        $this->assertSame(['landing_view', 'landing_visible', 'home_preview_ready'],
            DB::table('signup_funnel_stages')->where('journey_id', $id)->orderBy('id')->pluck('stage')->all());
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'source' => 'google', 'campaign_key' => 'spectra_9']);
    }

    public function test_a_visible_form_interaction_that_wins_the_race_precedes_later_retries_in_the_funnel(): void
    {
        $this->visit(self::PAID)->assertOk();
        $this->withHeader('X-Preview-Visible', '1')->stage('preview_submitted')->assertNoContent();
        $this->flushHeaders()->stage('landing_visible')->assertNoContent();
        $this->stage('home_preview_ready')->assertNoContent();
        $this->stage('preview_started')->assertNoContent();
        $this->assertSame(['landing_view', 'landing_visible', 'home_preview_ready', 'preview_started', 'preview_submitted'],
            DB::table('signup_funnel_stages')->where('journey_id', $this->currentJourneyId())->orderBy('id')->pluck('stage')->all());
    }

    public function test_missing_sessions_and_non_home_marks_are_ignored_and_never_create_visibility(): void
    {
        $this->stage('landing_visible')->assertNoContent()->assertHeader('X-Funnel-Status', 'ignored');
        $this->visit('/pricing')->assertOk()->assertDontSee('visibleHomepage-');
        $this->stage('home_preview_ready')->assertNoContent()->assertHeader('X-Funnel-Status', 'ignored');
        $this->visit('/')->assertOk();
        $this->stage('preview_started')->assertNoContent();
        $this->stage('home_preview_ready', ['reason' => 'validation'])->assertUnprocessable();
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $this->currentJourneyId(), 'stage' => 'landing_visible']);
        $this->stage('home_preview_ready')->assertNoContent()->assertHeader('X-Funnel-Status', 'recorded');
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $this->currentJourneyId(), 'stage' => 'home_preview_ready']);
    }

    public function test_failed_visibility_write_is_retryable_and_does_not_damage_the_session(): void
    {
        $this->visit(self::PAID)->assertOk();
        $id = $this->currentJourneyId();
        \Illuminate\Support\Facades\Schema::rename('signup_funnel_stages', 'isolated_funnel_stage_fixture');
        $this->stage('landing_visible')->assertStatus(503)->assertHeader('X-Funnel-Status', 'unavailable');
        \Illuminate\Support\Facades\Schema::rename('isolated_funnel_stage_fixture', 'signup_funnel_stages');
        $this->stage('landing_visible')->assertNoContent()->assertHeader('X-Funnel-Status', 'recorded');
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'landing_visible']);
    }

    public function test_tracking_scripts_and_noscript_pixels_stay_off_excluded_pages(): void
    {
        config(['microsoftads.uet_tag_id' => '12345']);
        $this->visit('/')->assertOk()->assertSee('googletagmanager.com/gtag/js')
            ->assertSee('googletagmanager.com/ns.html')->assertSee('bat.bing.com');
        foreach ([['User-Agent' => 'Google-InspectionTool/1.0'], ['X-STS-Test' => '1'], ['Sec-GPC' => '1']] as $headers) {
            $this->flushHeaders()->withHeaders($headers);
            $this->visit('/')->assertOk()->assertDontSee('googletagmanager.com')->assertDontSee('bat.bing.com');
        }
    }

    public static function entryDevices(): array
    {
        return [
            'mobile hint' => [['Sec-CH-UA-Mobile' => '?1'], 'phone'],
            'iPhone Safari' => [['User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)'], 'phone'],
            'Android phone' => [['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Mobile Safari/537.36'], 'phone'],
            'desktop' => [['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)'], 'desktop'],
            'Android tablet' => [['Sec-CH-UA-Mobile' => '?0', 'User-Agent' => 'Mozilla/5.0 (Linux; Android 14) Safari/537.36'], 'tablet'],
            'iPad' => [['User-Agent' => 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Mobile/15E148'], 'tablet'],
            'unrecognised' => [['User-Agent' => 'unrecognised'], 'unknown'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('entryDevices')]
    public function test_only_the_initial_device_category_is_retained(array $headers, string $expected): void
    {
        $headers['User-Agent'] = ($headers['User-Agent'] ?? '').' private@example.test';
        $this->withHeaders($headers)->visit('/?entry_device=private-tag')->assertOk();
        $id = $this->currentJourneyId();
        $this->flushHeaders();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64)')->visit('/register')->assertOk();
        $row = DB::table('signup_funnel_journeys')->where('id', $id)->sole();
        $this->assertSame($expected, $row->entry_device);
        $this->assertStringNotContainsString('private', json_encode($row, JSON_THROW_ON_ERROR));
    }

    public static function referrals(): array
    {
        return [
            'regional Google' => ['https://www.google.com.au/search?q=private', '', 'organic_google'],
            'Google with tag' => ['', '?utm_source=google&utm_medium=organic', 'organic_google'],
            'Bing' => ['https://www.bing.com/', '', 'organic_bing'],
            'ChatGPT tag' => ['', '?utm_source=chatgpt.com&utm_campaign=spectra_77', 'chatgpt'],
            'ChatGPT' => ['https://chatgpt.com/c/private', '', 'chatgpt'],
            'Perplexity' => ['https://www.perplexity.ai/', '', 'perplexity'],
            'Gemini distinct from Google' => ['https://gemini.google.com/', '', 'gemini'],
            'Copilot' => ['https://copilot.microsoft.com/', '', 'copilot'],
            'Claude' => ['https://claude.ai/', '', 'claude'],
            'paid wins' => ['https://www.google.com/', '?utm_source=google&utm_medium=cpc&gclid=private', 'google'],
            'Meta tagged' => ['https://www.google.com/', '?utm_source=facebook&utm_medium=paid_social', 'meta'],
            'unknown campaign' => ['https://www.google.com/', '?utm_source=private&utm_medium=cpc', 'unattributed'],
            'missing campaign source' => ['https://www.google.com/', '?utm_campaign=spectra_77', 'unattributed'],
            'malformed source' => ['https://www.google.com/', '?utm_source[]=private', 'unattributed'],
            'untagged Google click' => ['https://www.google.com/', '?gclid=private', 'unattributed'],
            'untagged Microsoft click' => ['https://www.bing.com/', '?msclkid=private', 'unattributed'],
            'paid marker over tag' => ['', '?utm_source=chatgpt.com&wbraid=private', 'unattributed'],
            'lookalike' => ['https://chatgpt.com.private/', '', 'unattributed'],
            'subdomain' => ['https://private.www.google.com/', '', 'unattributed'],
            'internal' => ['https://sitetospend.com/', '', 'unattributed'],
            'direct' => ['', '', 'unattributed'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('referrals')]
    public function test_only_the_first_source_family_and_published_guide_slug_are_retained(string $referrer, string $query, string $source): void
    {
        $this->withHeader('Referer', $referrer)->visit('/blog/what-is-smart-bidding'.$query)->assertOk();
        $id = $this->currentJourneyId();
        $this->flushHeaders();
        $this->visit('/blog/how-ai-agents-work?utm_source=chatgpt.com')->assertOk();
        $this->visit('/')->assertOk();
        $row = DB::table('signup_funnel_journeys')->where('id', $id)->sole();
        $this->assertSame($source, $row->source);
        $this->assertSame('what-is-smart-bidding', $row->entry_guide);
        $this->assertNull($row->campaign_key);
        $this->assertStringNotContainsString('private', json_encode($row, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'home_preview_viewed']);
    }

    public function test_non_article_pages_never_store_guide_input_from_query_parameters(): void
    {
        $this->visit('/blog?article=private&entry_guide=what-is-smart-bidding')->assertOk();
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $this->currentJourneyId(), 'entry_guide' => null]);
    }

    public static function sitelinkPages(): array
    {
        return [
            ['/google-ads-management', 'google_ads_service', null],
            ['/blog/how-conversion-tracking-works', 'guides', 'how-conversion-tracking-works'],
            ['/blog/what-is-smart-bidding', 'guides', 'what-is-smart-bidding'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sitelinkPages')]
    public function test_search_sitelinks_keep_the_original_destination_through_a_later_homepage_preview(string $path, string $surface, ?string $guide): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-20T23:59:58+11:00'));
        $this->visit($path.'?utm_source=google&utm_medium=search&utm_campaign=spectra_15&utm_content=sitelink&gclid=private')->assertOk();
        $id = $this->currentJourneyId();
        $this->stage('landing_visible')->assertNoContent();
        $this->travel(5)->seconds();
        $this->visit('/')->assertOk();
        foreach (['home_preview_ready', 'preview_started', 'preview_submitted', 'preview_succeeded'] as $event) {
            $this->stage($event)->assertNoContent();
        }
        $this->assertSame($id, $this->currentJourneyId());
        $this->assertDatabaseHas('signup_funnel_journeys', [
            'id' => $id, 'source' => 'google', 'campaign_key' => 'spectra_15', 'entry_surface' => $surface, 'entry_guide' => $guide,
        ]);
        $daily = app(\App\Services\Analytics\DailySignupFunnel::class)->forDate('2026-12-20');
        $this->assertSame([], $daily['paid_home_deliveries']['by_source']);
        $this->assertSame(['spectra_15' => [[
            'entry_surface' => $surface, 'entry_guide' => $guide, 'served' => 1, 'visible_same_day' => 1,
            'visible' => 1, 'ready' => 1, 'submitted' => 1, 'displayed' => 1,
        ]]], $daily['paid_sitelink_deliveries']['by_campaign']);
        $this->assertSame(0, $daily['by_source']['google']['submitted']);
        $this->assertStringNotContainsString('private', json_encode($daily, JSON_THROW_ON_ERROR));
    }

    public function test_a_later_sitelink_or_invalid_content_cannot_relabel_a_main_ad_click(): void
    {
        $base = '?utm_source=google&utm_medium=search&utm_campaign=spectra_15&utm_content=';
        $this->visit('/'.$base.'sitelink_untrusted')->assertOk();
        $this->visit('/google-ads-management'.$base.'sitelink')->assertOk();
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $this->currentJourneyId(), 'stage' => 'landing_view', 'reason' => null]);
    }

    public function test_campaign_survives_navigation_and_reloads_and_no_untrusted_dimensions_are_retained(): void
    {
        $this->visit(self::PAID.'&utm_term=someone%40private.example')->assertOk();
        $this->stage('landing_visible')->assertNoContent();
        $this->stage('landing_visible')->assertNoContent();
        $this->stage('preview_started')->assertNoContent();
        $this->stage('preview_failed', ['reason' => 'timeout'])->assertNoContent();
        $this->stage('preview_failed', ['reason' => 'unavailable'])->assertNoContent();
        $this->visit('/google-ads-management?utm_source=facebook&utm_medium=social&utm_campaign=spectra_28')->assertOk();
        $this->visit('/register')->assertOk();
        $cohort = DB::table('signup_funnel_journeys')->where('id', $this->currentJourneyId())->sole();
        $this->assertSame('google', $cohort->source);
        $this->assertSame('spectra_9', $cohort->campaign_key);
        $this->assertSame('home_preview', $cohort->entry_surface);
        $events = DB::table('signup_funnel_stages')->where('journey_id', $cohort->id)->pluck('reason', 'stage')->all();
        $this->assertEqualsCanonicalizing(['landing_view', 'landing_visible', 'preview_started', 'preview_failed', 'signup_viewed'], array_keys($events));
        $this->assertSame('timeout', $events['preview_failed']);
        Http::assertNothingSent();
    }

    public function test_preview_validation_captures_the_first_bounded_reason_without_the_address(): void
    {
        $this->visit('/')->assertOk();
        $this->stage('preview_failed', ['reason' => 'website_format', 'url' => 'private.example'])->assertUnprocessable();
        $this->stage('signup_failed', ['reason' => 'website_format'])->assertUnprocessable();
        $this->stage('preview_failed', ['reason' => 'website_empty'])->assertNoContent();
        $this->stage('preview_failed', ['reason' => 'website_format'])->assertNoContent();
        $this->stage('preview_failed', ['reason' => 'website_too_long'])->assertNoContent();

        $this->assertDatabaseHas('signup_funnel_stages', [
            'journey_id' => $this->currentJourneyId(),
            'stage' => 'preview_failed',
            'reason' => 'website_empty',
        ]);
    }

    public function test_phone_website_correction_retains_the_first_validation_reason(): void
    {
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->visit('/')->assertOk();
        $id = $this->currentJourneyId();

        $this->stage('mobile_website_invalid', ['reason' => 'website_empty'])->assertNoContent();
        $this->stage('mobile_website_invalid', ['reason' => 'website_format'])->assertNoContent();
        $this->stage('mobile_website_corrected', ['reason' => 'website_empty'])->assertNoContent();

        $this->assertDatabaseHas('signup_funnel_stages', [
            'journey_id' => $id, 'stage' => 'mobile_website_invalid', 'reason' => 'website_empty',
        ]);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'mobile_website_corrected']);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'mobile_recovery_shown']);
    }

    public function test_out_of_order_and_replayed_phone_events_record_one_ordered_recovery(): void
    {
        // Safari does not send the mobile client hint.
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1')
            ->visit('/')->assertOk();
        $id = $this->currentJourneyId();

        $this->stage('mobile_recovery_shown', ['reason' => 'website_rejected'])->assertNoContent();
        $initial = DB::table('signup_funnel_stages')->where('journey_id', $id)
            ->whereIn('stage', self::MOBILE_RECOVERY_STAGES)->orderBy('occurred_at')->orderBy('id')
            ->pluck('reason', 'stage')->all();
        $this->assertSame(self::MOBILE_RECOVERY_STAGES, array_keys($initial));
        $this->assertSame('website_rejected', $initial['mobile_website_invalid']);

        $this->travel(1)->minutes();
        foreach (self::MOBILE_RECOVERY_STAGES as $stage) {
            $this->stage($stage, ['reason' => 'website_too_long'])->assertNoContent();
        }

        $this->assertSame($initial, DB::table('signup_funnel_stages')->where('journey_id', $id)
            ->whereIn('stage', self::MOBILE_RECOVERY_STAGES)->orderBy('occurred_at')->orderBy('id')
            ->pluck('reason', 'stage')->all());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outsideMobileHomepage')]
    public function test_recovery_events_are_ignored_outside_phone_homepage_journeys(string $path, array $headers): void
    {
        $this->withHeaders($headers)->visit($path)->assertOk();
        $id = $this->currentJourneyId();

        foreach (self::MOBILE_RECOVERY_STAGES as $stage) {
            $this->stage($stage, ['reason' => 'website_format'])->assertNoContent();
            $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => $stage]);
        }
    }

    public function test_phone_journey_can_recover_on_the_homepage_after_entering_via_pricing(): void
    {
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->visit('/pricing')->assertOk();
        $id = $this->currentJourneyId();
        $this->visit('/')->assertOk();

        $this->stage('mobile_recovery_shown', ['reason' => 'website_format'])->assertNoContent();

        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'entry_surface' => 'pricing']);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'home_preview_viewed']);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'mobile_recovery_shown']);
    }

    public static function outsideMobileHomepage(): array
    {
        return [
            'desktop homepage' => ['/', ['Sec-CH-UA-Mobile' => '?0', 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/131.0.0.0 Safari/537.36']],
            'phone pricing entry' => ['/pricing', ['Sec-CH-UA-Mobile' => '?1']],
        ];
    }

    public function test_mobile_recovery_rejects_unbounded_reasons_and_website_values(): void
    {
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->visit('/')->assertOk();
        $id = $this->currentJourneyId();

        foreach (self::MOBILE_RECOVERY_STAGES as $stage) {
            $this->stage($stage)->assertUnprocessable();
            $this->stage($stage, ['reason' => 'private.example'])->assertUnprocessable();
            $this->stage($stage, ['reason' => 'website_format', 'url' => 'private.example'])->assertUnprocessable();
            $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => $stage]);
        }
    }

    public function test_mobile_recovery_cannot_recreate_a_journey_after_privacy_opt_out(): void
    {
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->visit('/')->assertOk();
        $id = $this->currentJourneyId();
        $this->stage('mobile_website_invalid', ['reason' => 'website_empty'])->assertNoContent();
        $this->withHeader('Sec-GPC', '1')->stage('mobile_website_corrected', ['reason' => 'website_empty'])->assertNoContent();
        $this->flushHeaders();
        $this->withHeader('Sec-CH-UA-Mobile', '?1')->stage('mobile_recovery_shown', ['reason' => 'website_empty'])->assertNoContent();

        $this->assertDatabaseMissing('signup_funnel_journeys', ['id' => $id]);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id]);
    }

    public function test_endpoint_requires_a_real_landing_and_rejects_fabricated_server_stages_private_fields_and_cross_site_requests(): void
    {
        $originalCount = DB::table('signup_funnel_journeys')->count();
        $this->stage('landing_visible')->assertNoContent();
        $this->assertDatabaseCount('signup_funnel_journeys', $originalCount);
        $this->visit('/register?utm_source=google&utm_medium=cpc&utm_campaign=abc%40private.example')->assertOk();
        $id = $this->currentJourneyId();
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'source' => 'google', 'campaign_key' => null]);
        foreach (['signup_completed', 'signup_saved_draft', 'paid_subscription', 'email_verified', 'signup_submitted', 'landing_view', 'signup_viewed'] as $serverStage) {
            $this->stage($serverStage)->assertUnprocessable();
        }
        $this->stage('signup_started', ['email' => 'private@example.test'])->assertUnprocessable();
        $this->stage('signup_failed', ['reason' => 'raw arbitrary message'])->assertUnprocessable();
        $this->stage('signup_failed', ['reason' => 'email_taken'])->assertUnprocessable();
        $this->stage('preview_started')->assertNoContent();
        $this->assertSame(['signup_viewed'], DB::table('signup_funnel_stages')->where('journey_id', $id)->pluck('stage')->all());
        $this->withHeader('Origin', 'https://outside.example')->stage('signup_started')->assertForbidden();
    }

    public function test_browser_save_click_requires_a_displayed_preview_and_counts_once_even_after_draft_expiry(): void
    {
        $this->visit('/')->assertOk();
        $id = $this->currentJourneyId();
        $this->stage('save_clicked')->assertNoContent();
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'save_clicked']);
        $this->stage('preview_succeeded')->assertNoContent();
        $this->travel(3)->hours();
        $this->stage('save_clicked')->assertNoContent();
        $this->stage('save_clicked')->assertNoContent();
        $this->assertSame(1, DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'save_clicked')->count());
    }

    public function test_password_registration_and_signed_verification_in_separate_session_are_observed_once_without_ad_consent(): void
    {
        Mail::fake();
        Notification::fake();
        $this->visit(self::PAID.'&gclid=fixtureClickIdentifier1234567890')->assertOk();
        $beforeLogin = $this->visit('/register')->assertOk();
        $cookieName = config('session.cookie');
        $beforeLogin->assertCookie($cookieName);
        $oldSession = $beforeLogin->getCookie($cookieName, false)->getValue();
        $this->post(self::SITE.'/register', ['name' => 'Funnel Fixture', 'email' => 'funnel@example.test', 'password' => 'Password!23456',
            'password_confirmation' => 'Password!23456', 'ad_measurement_consent' => false])->assertRedirect();
        $user = User::where('email', 'funnel@example.test')->sole();
        $cohort = DB::table('signup_funnel_journeys')->where('id', $this->currentJourneyId())->sole();
        $this->assertSame((string) $cohort->id, $user->signup_funnel_journey_id);
        $this->assertArrayNotHasKey('signup_funnel_journey_id', $user->toArray());
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $cohort->id, 'stage' => 'signup_completed']);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $cohort->id, 'stage' => 'email_verified']);
        // A slow diagnostics request holding the old session cookie may complete
        // after registration; its response cannot replace the new auth or CSRF cookie.
        $this->withUnencryptedCookie(config('session.cookie'), $oldSession);
        $late = $this->stage('signup_started');
        $this->assertSame([], $late->headers->getCookies());
        // The verifying session has no diagnostic identifier. Only the actual
        // authenticated, signed verification may finish the originating journey.
        $this->app['session']->invalidate();
        $this->unencryptedCookies = [];
        $this->actingAs($user);
        $signed = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)], false);
        $this->get(self::SITE.$signed)->assertRedirect();
        $this->get(self::SITE.$signed)->assertRedirect();
        $this->assertSame($cohort->id, $user->fresh()->signup_funnel_journey_id);
        $this->assertSame(1, DB::table('signup_funnel_stages')->where('journey_id', $cohort->id)->where('stage', 'email_verified')->count());
        $this->withHeader('Sec-GPC', '1')->visit('/pricing')->assertOk();
        $this->assertDatabaseMissing('signup_funnel_journeys', ['id' => $cohort->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'signup_funnel_journey_id' => null]);
    }

    public function test_stage_post_requires_valid_legacy_session_csrf_and_cannot_refresh_its_cookie(): void
    {
        // Laravel skips CSRF only while running in the testing environment.
        $this->app->detectEnvironment(fn () => 'production');
        $this->visit(self::PAID)->assertOk();
        $token = $this->app['session']->token();
        $this->stage('landing_visible')->assertStatus(419);
        $res = $this->withHeader('X-CSRF-TOKEN', $token)->stage('landing_visible');
        $res->assertNoContent();
        $this->assertSame([], $res->headers->getCookies());
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $this->currentJourneyId(), 'stage' => 'landing_visible']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('additionalEntryPages')]
    public function test_public_entry_pages_accept_visible_visits(string $path, string $surface): void
    {
        $this->visit($path)->assertOk();
        $id = $this->currentJourneyId();
        $this->stage('landing_visible')->assertNoContent();
        $this->assertDatabaseHas('signup_funnel_journeys', ['id' => $id, 'entry_surface' => $surface]);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'landing_visible']);
    }

    public static function additionalEntryPages(): array
    {
        return [['/pricing', 'pricing'], ['/register', 'register'], ['/features', 'other_marketing'],
            ['/how-it-works', 'other_marketing'], ['/about', 'other_marketing'], ['/ai-ads-management', 'other_marketing'],
            ['/blog', 'guides']];
    }

    public function test_supported_meta_and_service_entry_are_classified_without_recording_other_utm_values(): void
    {
        $this->visit('/google-ads-management?utm_source=facebook&utm_medium=display&utm_campaign=spectra_20&utm_content=private-tag')->assertOk();
        $cohort = DB::table('signup_funnel_journeys')->where('id', $this->currentJourneyId())->sole();
        $this->assertSame('meta', $cohort->source);
        $this->assertSame('spectra_20', $cohort->campaign_key);
        $this->assertSame('google_ads_service', $cohort->entry_surface);
        $this->assertNull($cohort->exclusion_reason);
        $this->assertEqualsCanonicalizing(['id', 'source', 'campaign_key', 'entry_surface', 'entry_device', 'entry_guide', 'exclusion_reason', 'started_at'], array_keys((array) $cohort));
    }

    public function test_new_google_oauth_signup_completes_and_verifies_but_login_to_existing_account_does_neither(): void
    {
        Mail::fake();
        $social = $this->createMock(\Laravel\Socialite\Two\GoogleProvider::class);
        $identities = ['existing-oauth@example.test', 'fresh-oauth@example.test'];
        $social->method('user')->willReturnCallback(function () use (&$identities) {
            return (new \Laravel\Socialite\Two\User)->setRaw(['email_verified' => true])
                ->map(['email' => array_shift($identities), 'name' => 'Funnel fixture']);
        });
        $social->method('redirect')->willReturn(redirect('https://accounts.google.com/'));
        \Laravel\Socialite\Facades\Socialite::shouldReceive('driver')->with('google')->andReturn($social);
        User::factory()->create(['email' => 'existing-oauth@example.test', 'tenant_key' => 'sitetospend']);
        $this->visit('/register')->assertOk();
        $id = $this->currentJourneyId();
        $this->post(self::SITE.'/auth/google/register', ['ad_measurement_consent' => false])->assertRedirect();
        $this->visit('/auth/google/callback')->assertRedirect();
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'signup_completed']);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'email_verified']);
        $this->post(self::SITE.'/logout')->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->unencryptedCookies = [];
        $this->visit('/register')->assertOk();
        $id = $this->currentJourneyId();
        $this->post(self::SITE.'/auth/google/register', ['ad_measurement_consent' => false])->assertRedirect();
        $this->visit('/auth/google/callback')->assertRedirect();
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'signup_completed']);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'email_verified']);
        $this->assertSame($id, User::where('email', 'fresh-oauth@example.test')->sole()->signup_funnel_journey_id);
    }

    public function test_missing_diagnostics_table_cannot_abort_an_outer_application_transaction(): void
    {
        $originalCount = DB::table('signup_funnel_journeys')->count();
        \Illuminate\Support\Facades\Schema::rename('signup_funnel_stages', 'isolated_funnel_stage_fixture');
        $this->visit(self::PAID)->assertOk();
        $this->assertSame(1, (int) DB::selectOne('SELECT 1 AS usable')->usable);
        $this->assertDatabaseCount('signup_funnel_journeys', $originalCount);
    }

    public function test_failed_signup_records_deduplicated_categories_without_marking_signup_complete(): void
    {
        User::factory()->create(['email' => 'existing@example.test']);
        $this->visit('/register')->assertOk();
        $id = $this->currentJourneyId();
        $this->stage('signup_failed', ['reason' => 'validation'])->assertNoContent();
        $this->post(self::SITE.'/register', ['email' => 'existing@example.test'])->assertSessionHasErrors('email');
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'signup_failed', 'reason' => 'email_taken']);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'signup_submitted']);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id, 'stage' => 'signup_completed']);
    }

    public function test_other_hosts_purpose_prefetch_known_bots_and_privacy_signals_do_not_create_a_cohort(): void
    {
        $originalCount = DB::table('signup_funnel_journeys')->count();
        $this->get('https://realpropertyads.com/')->assertOk();
        $this->postJson('https://realpropertyads.com/funnel/stages', ['stage' => 'landing_visible'])->assertNotFound();
        $this->withHeader('Sec-Purpose', 'prefetch;prerender')->visit(self::PAID)->assertOk();
        $this->flushHeaders();
        $this->withHeader('User-Agent', 'Googlebot/2.1')->visit(self::PAID)->assertOk();
        $this->flushHeaders();
        $this->withHeader('DNT', '1')->visit(self::PAID)->assertOk();
        $this->flushHeaders();
        $this->visit('/register')->assertOk();
        $this->assertDatabaseCount('signup_funnel_journeys', $originalCount);
    }

    public function test_explicit_privacy_signal_retires_existing_cohort_and_stage_submission_cannot_restore_it(): void
    {
        $this->visit(self::PAID)->assertOk();
        $id = $this->currentJourneyId();
        $this->withHeader('Sec-GPC', '1')->stage('preview_started')->assertNoContent();
        $this->flushHeaders();
        $this->stage('preview_started')->assertNoContent();
        $this->assertDatabaseMissing('signup_funnel_journeys', ['id' => $id]);
        $this->assertDatabaseMissing('signup_funnel_stages', ['journey_id' => $id]);
    }
}
