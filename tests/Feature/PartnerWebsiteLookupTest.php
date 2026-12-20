<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PartnerWebsiteLookupTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://review.example.com';

    private function link(): string
    {
        return URL::temporarySignedRoute('partner-review.website', now()->addHour(), ['origin' => self::ORIGIN]);
    }

    public function test_only_an_expiring_link_from_its_own_review_origin_can_fetch(): void
    {
        Http::fake();
        $body = ['website' => '8.8.8.8'];
        $link = $this->link();
        $this->postJson($link, $body)->assertForbidden();
        $this->postJson($link, $body, ['Origin' => 'https://other.example'])->assertForbidden();
        $this->withHeader('Origin', self::ORIGIN);
        $this->postJson(route('partner-review.website'), $body)->assertForbidden();
        $this->postJson($link.'&extra=1', $body)->assertForbidden();
        $this->postJson(URL::signedRoute('partner-review.website', ['origin' => self::ORIGIN]), $body)->assertForbidden();
        $this->travel(61)->minutes();
        $this->postJson($link, $body)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_single_origin_form_reads_actual_labels_without_cookies_or_query_parameters(): void
    {
        Http::fake([
            'https://8.8.8.8/work' => Http::response(
                '<script type="application/ld+json">{"@type":"Product","name":"Rain tank"}</script><a href="/contact?debug=yes">Contact us</a><a href="https://1.1.1.1/">Our locations</a>',
                200, ['Content-Type' => 'text/html; charset=utf-8']),
            'https://8.8.8.8/contact' => Http::response(
                '<script type="application/ld+json">{"@type":"Organization","areaServed":["Sydney","Wollongong"]}</script>',
                200, ['Content-Type' => 'text/html']),
        ]);
        $response = $this->withHeader('Origin', self::ORIGIN)->post($this->link(), [
            'website' => '8.8.8.8/work?private=removed#target', 'service' => 'ignored',
        ])->assertOk()->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertJsonPath('products', ['Rain tank'])
            ->assertJsonPath('locations', ['Sydney', 'Wollongong'])->assertDontSee('ignored');
        $this->assertEmpty($response->headers->getCookies());
        Http::assertSentCount(2);
    }

    public function test_signed_preview_does_not_allow_unsafe_sites_or_redirects(): void
    {
        Http::fake(['https://8.8.8.8' => Http::response('', 302, ['Location' => 'http://127.0.0.1/admin'])]);
        $this->withHeader('Origin', self::ORIGIN);
        foreach (['', 'localhost', '127.0.0.1', 'file:///etc/hosts', 'http://user:pass@8.8.8.8', 'http://169.254.169.254/', '8.8.8.8:8123', []] as $site) {
            $this->postJson($this->link(), ['website' => $site])->assertUnprocessable();
        }
        Http::assertNothingSent();
        $this->postJson($this->link(), ['website' => '8.8.8.8'])->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_non_html_response_does_not_expose_a_response_body(): void
    {
        Http::fake(['*' => Http::response('private text', 200, ['Content-Type' => 'text/plain'])]);
        $this->withHeader('Origin', self::ORIGIN)->postJson($this->link(), ['website' => '1.1.1.1'])
            ->assertUnprocessable()->assertDontSee('private text');
    }
}
