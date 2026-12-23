<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\LegacyTestCase;

class LandingPageV2Test extends LegacyTestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    private const PAGE = self::ORIGIN.'/landingpage-v2';

    public function test_plain_url_serves_preview_without_an_invite_session_or_tracker(): void
    {
        $response = $this->get(self::PAGE)->assertOk()->assertViewIs('landingpage-v2')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('name="robots" content="noindex,nofollow"', false)
            ->assertSee('Free Google Ads Profitability Calculator')
            ->assertSee('id="calculator-preview"', false)
            ->assertSee('data-website="https://sitetospend.com/partner-review/website?', false)
            ->assertSee('data-keywords="https://sitetospend.com/partner-review/keywords?', false)
            ->assertDontSee('<script>', false)
            ->assertDontSee('stripe.com')->assertDontSee('googletagmanager.com')
            ->assertDontSee('clarity.ms')->assertDontSee('data-page=', false);

        $this->assertEmpty($response->headers->getCookies());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertStringContainsString("form-action 'none'", $response->headers->get('Content-Security-Policy'));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_only_the_lookup_urls_expire_and_reloading_renews_them(): void
    {
        Http::fake(['https://8.8.8.8' => Http::response('<h1>Roof repairs</h1>', 200, ['Content-Type' => 'text/html'])]);
        $page = $this->get(self::PAGE)->assertOk();
        $website = $page->viewData('websiteUrl');
        $keywords = $page->viewData('keywordsUrl');
        $this->post($website, ['website' => '8.8.8.8'], ['Origin' => 'https://example.com'])->assertForbidden();
        $this->withHeader('Origin', self::ORIGIN);
        $this->post($website, ['website' => '8.8.8.8'])->assertOk()->assertJsonPath('services.0', 'Roof repairs');
        $this->post($keywords, ['market' => ''])->assertUnprocessable()->assertJsonPath('reason', 'details');
        $this->travel(25)->hours();
        $this->post($website, ['website' => '8.8.8.8'])->assertForbidden();
        $this->post($keywords)->assertForbidden();
        $new = $this->get(self::PAGE)->assertOk();
        $this->post($new->viewData('keywordsUrl'))->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_page_is_specific_to_site_to_spend_and_has_no_payment_submission(): void
    {
        $this->get('https://realpropertyads.com/landingpage-v2')->assertNotFound();
        $this->post(self::PAGE)->assertStatus(405);
        $this->post(self::PAGE.'/checkout')->assertNotFound();
        Http::assertNothingSent();
    }
}
