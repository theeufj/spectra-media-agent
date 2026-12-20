<?php

namespace Tests\Feature;

use App\Services\GoogleAds\KeywordResearch\GenerateKeywordIdeas;
use App\Services\GoogleAds\MCCAccountManager;
use App\Services\GoogleAds\PlannerLocation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class PartnerKeywordPlanTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://review.example.com';

    private const INPUT = ['website' => '8.8.8.8?private=yes#hidden', 'service' => 'Sales agent for Outlook', 'market' => 'Australia'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['googleads.mcc_customer_id' => '123-456-7890', 'googleads.mcc_refresh_token' => 'fake']);
    }

    private function link(string $route = 'keywords'): string
    {
        return URL::temporarySignedRoute('partner-review.'.$route, now()->addHour(), ['origin' => self::ORIGIN]);
    }

    public function test_planner_needs_its_own_signature_matching_origin_and_public_url(): void
    {
        $this->mock(GenerateKeywordIdeas::class)->shouldNotReceive('__invoke');
        $this->mock(PlannerLocation::class)->shouldNotReceive('resolve');
        $url = $this->link();
        $this->postJson($url, self::INPUT, ['Origin' => 'https://other.example'])->assertForbidden();
        $this->withHeader('Origin', self::ORIGIN);
        $this->postJson(route('partner-review.keywords'), self::INPUT)->assertForbidden();
        $this->postJson(str_replace('/website?', '/keywords?', $this->link('website')), self::INPUT)->assertForbidden();
        $this->postJson($url, ['website' => '127.0.0.1'] + self::INPUT)->assertUnprocessable();
        $this->postJson($url, ['market' => ['bad']] + self::INPUT)->assertUnprocessable();
        $this->postJson($url, ['service' => 'test@example.com'] + self::INPUT)->assertUnprocessable();
        $this->travel(61)->minutes();
        $this->postJson($url, self::INPUT)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_a_scan_expands_the_product_into_related_seeds_and_uses_only_historical_prices(): void
    {
        Http::fake(['https://8.8.8.8' => Http::response(<<<'HTML'
            <title>Sales agent for Outlook | Demo</title>
            <script type="application/ld+json">[
              {"@type":"Organization","name":"Example"},
              {"@type":"WebApplication","name":"Example","description":"Prepare Outlook replies, quotes and proposals using approved prices and track sales follow-ups without a CRM."}
            ]</script>
            HTML, 200, ['Content-Type' => 'text/html'])]);
        $this->withHeader('Origin', self::ORIGIN);
        $this->post($this->link('website'), ['website' => '8.8.8.8'])->assertOk();
        $this->providers('AUD');
        $this->bindIdeas(['sales agent for outlook', 'outlook replies software', 'quotes software', 'proposals software', 'sales follow ups software'], [
            ['keyword' => 'outlook login', 'avg_monthly_searches' => 80000, 'average_cpc_micros' => 9000000],
            ['keyword' => 'hotmail outlook', 'avg_monthly_searches' => 1000, 'average_cpc_micros' => 1230000],
            ['keyword' => 'quoting software', 'avg_monthly_searches' => 300, 'average_cpc_micros' => 4395000],
            ['keyword' => 'quotation software', 'avg_monthly_searches' => 300, 'average_cpc_micros' => 4395000],
            ['keyword' => 'proposal software', 'avg_monthly_searches' => 50, 'average_cpc_micros' => 7010000],
            ['keyword' => 'proposal apps', 'avg_monthly_searches' => 30, 'high_top_of_page_bid_micros' => 9000000],
        ]);
        $this->post($this->link(), self::INPUT + ['budget_cents' => 111, 'currency' => 'USD'])
            ->assertOk()->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials')->assertExactJson([
                'location' => 'Australia', 'currency' => 'AUD', 'cpc_cents' => 571,
                'keywords' => [
                    ['keyword' => 'quoting software', 'monthly_searches' => 300, 'cpc_cents' => 440],
                    ['keyword' => 'proposal software', 'monthly_searches' => 50, 'cpc_cents' => 701],
                    ['keyword' => 'proposal apps', 'monthly_searches' => 30, 'cpc_cents' => null],
                ],
            ]);
        Http::assertSentCount(1);
    }

    public function test_no_price_leaves_click_cost_blank_and_the_edited_offer_drives_research(): void
    {
        $this->providers('CAD');
        $this->bindIdeas(['roof repair'], [
            ['keyword' => 'roof repairs', 'avg_monthly_searches' => 120, 'high_top_of_page_bid_micros' => 99000000],
            ['keyword' => 'car repairs', 'avg_monthly_searches' => 80, 'average_cpc_micros' => 5000000],
        ]);
        $this->postJson($this->link(), ['service' => 'Roof repair'] + self::INPUT, ['Origin' => self::ORIGIN])
            ->assertOk()->assertJsonCount(1, 'keywords')->assertJsonPath('currency', 'CAD')
            ->assertJsonPath('cpc_cents', null)->assertJsonPath('keywords.0.cpc_cents', null);
    }

    public function test_unrecognised_location_does_not_use_an_unrelated_default(): void
    {
        $this->app->bind(PlannerLocation::class, fn () => $this->createStub(PlannerLocation::class));
        $this->mock(GenerateKeywordIdeas::class)->shouldNotReceive('__invoke');
        $this->postJson($this->link(), self::INPUT, ['Origin' => self::ORIGIN])->assertOk()->assertJsonPath('reason', 'location');
    }

    public function test_currency_must_be_verified_before_requesting_ideas(): void
    {
        $this->providers(null);
        $this->mock(GenerateKeywordIdeas::class)->shouldNotReceive('__invoke');
        $this->postJson($this->link(), self::INPUT, ['Origin' => self::ORIGIN])->assertOk()->assertJsonPath('reason', 'unavailable');
    }

    private function providers(?string $currency): void
    {
        $geo = $this->createMock(PlannerLocation::class);
        $geo->expects($this->once())->method('resolve')->with('Australia')->willReturn(['name' => 'Australia', 'resource' => 'geoTargetConstants/2036']);
        $this->app->bind(PlannerLocation::class, fn () => $geo);
        $manager = $this->createMock(MCCAccountManager::class);
        $manager->expects($this->once())->method('getAccountInfo')->with('1234567890')
            ->willReturn(['account_id' => 1234567890, 'is_manager' => true, 'currency_code' => $currency]);
        $this->app->bind(MCCAccountManager::class, fn () => $manager);
    }

    private function bindIdeas(array $seeds, array $rows): void
    {
        $ideas = $this->createMock(GenerateKeywordIdeas::class);
        $ideas->expects($this->once())->method('__invoke')
            ->with('1234567890', $seeds, 'https://8.8.8.8/', 'languageConstants/1000', ['geoTargetConstants/2036'], 80)->willReturn($rows);
        $this->app->bind(GenerateKeywordIdeas::class, fn () => $ideas);
    }
}
