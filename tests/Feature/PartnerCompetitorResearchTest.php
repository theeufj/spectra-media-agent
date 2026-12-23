<?php

namespace Tests\Feature;

use App\Services\Profitability\PartnerCompetitorAgent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\LegacyTestCase;

class PartnerCompetitorResearchTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    private const PAGE = self::ORIGIN.'/landingpage-v2';

    private const INPUT = ['website' => 'followforth.com', 'service' => 'AI sales agent for Outlook', 'market' => 'Australia'];

    public function test_free_preview_issues_a_dedicated_cookie_free_research_link(): void
    {
        $result = ['country' => 'AU', 'checked_on' => '2026-12-20', 'competitors' => []];
        $partnerCompetitorAgent = $this->createMock(PartnerCompetitorAgent::class);
        $this->instance(PartnerCompetitorAgent::class, $partnerCompetitorAgent);
        $partnerCompetitorAgent->expects($this->once())->method('research')
            ->with('followforth.com', 'AI sales agent for Outlook', 'Australia')->willReturn($result);

        $page = $this->get(self::PAGE)->assertOk()->assertViewHas('competitorsUrl');
        $url = $page->viewData('competitorsUrl');
        $this->assertStringStartsWith(self::ORIGIN.'/partner-review/competitors?', $url);
        $this->assertEmpty($page->headers->getCookies());

        $response = $this->post($url, self::INPUT, ['Origin' => self::ORIGIN])
            ->assertOk()->assertExactJson($result)
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
        $this->assertEmpty($response->headers->getCookies());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_origin_expiry_and_signature_are_checked_before_research(): void
    {
        $this->mock(PartnerCompetitorAgent::class)->shouldNotReceive('research');
        $page = $this->get(self::PAGE)->assertOk();
        $url = $page->viewData('competitorsUrl');
        $this->postJson($url, self::INPUT)->assertForbidden();
        $this->postJson($url, self::INPUT, ['Origin' => 'https://other.example'])->assertForbidden();

        $this->withHeader('Origin', self::ORIGIN);
        $unsigned = route('partner-review.competitors');
        $this->postJson($unsigned, self::INPUT)->assertForbidden();
        $keywordsQuery = parse_url($page->viewData('keywordsUrl'), PHP_URL_QUERY);
        $this->postJson($unsigned.'?'.$keywordsQuery, self::INPUT)->assertForbidden();
        $this->travel(25)->hours();
        $this->postJson($url, self::INPUT)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_only_a_bare_public_domain_is_accepted_for_research(): void
    {
        $this->mock(PartnerCompetitorAgent::class)->shouldNotReceive('research');
        $url = $this->get(self::PAGE)->assertOk()->viewData('competitorsUrl');
        $this->withHeader('Origin', self::ORIGIN);
        foreach (['8.8.8.8', '127.0.0.1', 'localhost', 'https://followforth.com', 'followforth.com/private'] as $website) {
            $this->postJson($url, ['website' => $website] + self::INPUT)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public function test_invalid_offer_or_market_never_reaches_the_agent(): void
    {
        $this->mock(PartnerCompetitorAgent::class)->shouldNotReceive('research');
        $url = $this->get(self::PAGE)->assertOk()->viewData('competitorsUrl');
        $this->withHeader('Origin', self::ORIGIN);
        foreach ([['service' => ''], ['service' => ['bad']], ['market' => ''], ['market' => ['bad']]] as $bad) {
            $this->postJson($url, $bad + self::INPUT)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }
}
