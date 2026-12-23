<?php

namespace Tests\Feature;

use App\Services\GoogleAds\KeywordResearch\GenerateKeywordIdeas;
use App\Services\GoogleAds\MCCAccountManager;
use App\Services\GoogleAds\PlannerLocation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\LegacyTestCase;

class PartnerKeywordPlanTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://review.example.com';

    private const INPUT = ['website' => '8.8.8.8?private=yes#hidden', 'service' => 'AI sales agent for Outlook', 'market' => 'Australia'];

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

    private const AGENT_SEEDS = [
        'ai sales agent for outlook', 'ai sales assistant for outlook', 'outlook ai sales agent', 'outlook ai sales assistant',
        'outlook ai assistant', 'outlook ai agent', 'ai email assistant for outlook', 'ai email agent for outlook',
        'ai sales agent', 'ai sales assistant',
    ];

    public function test_a_scan_preserves_the_product_and_only_prices_the_closest_group(): void
    {
        Http::fake(['https://8.8.8.8' => Http::response(<<<'HTML'
            <title>Sales agent for Outlook | Demo</title>
            <script type="application/ld+json">[
              {"@type":"Organization","name":"Example"},
              {"@type":"WebApplication","name":"Example","description":"Prepare Outlook replies, quotes and proposals using approved prices and track sales follow-ups without a CRM."}
            ]</script>
            <nav><a href="/ai-quoting">AI quoting software</a></nav><h1>Less time quoting</h1>
            HTML, 200, ['Content-Type' => 'text/html'])]);
        $this->withHeader('Origin', self::ORIGIN);
        $this->post($this->link('website'), ['website' => '8.8.8.8'])->assertOk()
            ->assertJsonPath('products.0', self::INPUT['service'])
            ->assertJsonPath('services.0', 'Prepare Outlook replies, quotes and proposals');
        $this->providers('AUD');
        $this->bindIdeas(self::AGENT_SEEDS, [
            ['keyword' => 'outlook login', 'avg_monthly_searches' => 80000, 'average_cpc_micros' => 9000000],
            ['keyword' => 'quotation software', 'avg_monthly_searches' => 300, 'average_cpc_micros' => 4395000],
            ['keyword' => 'proposal software', 'avg_monthly_searches' => 50, 'average_cpc_micros' => 7010000],
            ['keyword' => 'ai sales agent', 'avg_monthly_searches' => 90, 'average_cpc_micros' => 108444437],
            ['keyword' => 'sales agent ai', 'avg_monthly_searches' => 90, 'average_cpc_micros' => 108444437],
            ['keyword' => 'outlook ai assistant', 'avg_monthly_searches' => 40, 'average_cpc_micros' => 28358008],
            ['keyword' => 'ai email assistant for outlook', 'avg_monthly_searches' => 10, 'average_cpc_micros' => 15349281],
            ['keyword' => 'outlook ai agent', 'avg_monthly_searches' => 10, 'high_top_of_page_bid_micros' => 9000000],
        ]);
        $this->post($this->link(), self::INPUT + ['budget_cents' => 111, 'currency' => 'USD'])
            ->assertOk()->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials')->assertExactJson([
                'location' => 'Australia', 'currency' => 'AUD', 'basis' => 'platform', 'cpc_cents' => 2186,
                'keywords' => [
                    ['keyword' => 'outlook ai assistant', 'monthly_searches' => 40, 'cpc_cents' => 2836, 'fit' => 'platform'],
                    ['keyword' => 'ai email assistant for outlook', 'monthly_searches' => 10, 'cpc_cents' => 1535, 'fit' => 'platform'],
                    ['keyword' => 'outlook ai agent', 'monthly_searches' => 10, 'cpc_cents' => null, 'fit' => 'platform'],
                    ['keyword' => 'ai sales agent', 'monthly_searches' => 90, 'cpc_cents' => 10844, 'fit' => 'category'],
                ],
            ]);
        Http::assertSentCount(1);
    }

    public function test_even_one_priced_direct_match_takes_precedence_over_broader_high_volume_comparisons(): void
    {
        $this->providers('AUD');
        $this->bindIdeas(self::AGENT_SEEDS, [
            ['keyword' => 'ai sales assistant', 'avg_monthly_searches' => 1000, 'average_cpc_micros' => 10000000],
            ['keyword' => 'outlook ai assistant', 'avg_monthly_searches' => 400, 'average_cpc_micros' => 5200000],
            ['keyword' => 'AI sales assistant for Microsoft Outlook', 'avg_monthly_searches' => 10, 'average_cpc_micros' => 4395000],
        ]);
        $this->postJson($this->link(), self::INPUT, ['Origin' => self::ORIGIN])->assertOk()
            ->assertJsonPath('basis', 'direct')->assertJsonPath('keywords.0.fit', 'direct')->assertJsonPath('cpc_cents', 440);
    }

    public function test_a_feature_without_the_product_is_never_a_fallback_price(): void
    {
        $this->providers('AUD');
        $unrelated = ['quotes software', 'quoting tool', 'quoting programs', 'quoting system', 'proposals software',
            'outlook', 'ai', 'outlook ai login', 'ai sales assistant jobs', 'ai sales agent for gmail',
            'ai sales assistant for outlook free', 'outlook scheduling assistant', 'ai sales coaching software'];
        $this->bindIdeas(self::AGENT_SEEDS, array_map(fn ($keyword) => [
            'keyword' => $keyword, 'avg_monthly_searches' => 1000, 'average_cpc_micros' => 5000000,
        ], $unrelated));
        $this->postJson($this->link(), self::INPUT, ['Origin' => self::ORIGIN])->assertOk()
            ->assertJsonCount(0, 'keywords')->assertJsonPath('cpc_cents', null)->assertJsonPath('basis', null);
    }

    public function test_explicitly_choosing_quoting_software_still_works(): void
    {
        $this->providers('AUD');
        $this->bindIdeas(['quoting software'], [
            ['keyword' => 'quoting software', 'avg_monthly_searches' => 300, 'average_cpc_micros' => 4395000],
            ['keyword' => 'quotation software', 'avg_monthly_searches' => 300, 'average_cpc_micros' => 4395000],
            ['keyword' => 'car quotes', 'avg_monthly_searches' => 110, 'average_cpc_micros' => 8490000],
        ]);
        $this->postJson($this->link(), ['service' => 'Quoting software'] + self::INPUT, ['Origin' => self::ORIGIN])
            ->assertOk()->assertJsonCount(1, 'keywords')->assertJsonPath('basis', 'direct')->assertJsonPath('cpc_cents', 440);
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

    public function test_competition_and_bid_ranges_are_optional_and_never_inferred_as_click_prices(): void
    {
        $this->providers('AUD');
        $this->bindIdeas(self::AGENT_SEEDS, [
            ['keyword' => 'outlook ai agent', 'avg_monthly_searches' => 50, 'competition_index' => 0,
                'low_top_of_page_bid_micros' => 3075000, 'high_top_of_page_bid_micros' => 12400000],
            ['keyword' => 'ai sales agent', 'avg_monthly_searches' => 80, 'competition_index' => 101,
                'low_top_of_page_bid_micros' => 2000000, 'high_top_of_page_bid_micros' => 1000000],
        ]);
        $this->postJson($this->link(), self::INPUT, ['Origin' => self::ORIGIN])->assertOk()
            ->assertJsonPath('keywords.0.competition_index', 0)->assertJsonPath('keywords.0.top_bid_cents', [308, 1240])
            ->assertJsonMissingPath('keywords.1.competition_index')->assertJsonMissingPath('keywords.1.top_bid_cents')
            ->assertJsonPath('keywords.0.cpc_cents', null)->assertJsonPath('cpc_cents', null);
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
            ->with('1234567890', $seeds, null, 'languageConstants/1000', ['geoTargetConstants/2036'], 80)->willReturn($rows);
        $this->app->bind(GenerateKeywordIdeas::class, fn () => $ideas);
    }
}
