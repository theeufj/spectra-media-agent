<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AgentSuggestionsTest extends TestCase
{
    use DatabaseTransactions;

    private const SITE = 'https://1.1.1.1/shop?campaign=sample';

    private const SHOP = 'https://www.shop.example/shop?campaign=sample';

    private Customer $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_work.enabled' => true,
            'services.google.search_api_key' => '',
            'services.google.search_engine_id' => '',
            'services.google.credentials_path' => '',
            'ai.fallback_chain' => [],
        ]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer', 'competitor_analyst']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
    }

    private function confirmWebsite(): void
    {
        $this->post(route('agents.setup', $this->business), ['website' => self::SITE, 'timezone' => 'Australia/Sydney', 'name' => 'Private workspace'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
    }

    public function test_site_import_is_an_editable_preview_until_the_owner_confirms_the_brief(): void
    {
        $this->confirmWebsite();
        Http::fake([self::SITE => Http::response('<html><head><title>West cycles</title><meta name="description" content="Bike repairs &amp; fittings"></head><body><p>Book</p></body></html>')]);
        $brief = $this->postJson(route('agents.import.brief', $this->business), ['website' => 'https://8.8.8.8/'])
            ->assertOk()->assertExactJson(['brief' => "West cycles\nBike repairs & fittings"])->json('brief');
        Http::assertSentCount(1);
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        Queue::assertNothingPushed();

        $this->post(route('agents.tools.share', [$this->business, 'brief']), [
            'brief' => $brief.' for commuters', 'consent' => true,
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'brief'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($brief.' for commuters', AgentToolGrant::forCustomer($this->business)->sole()->credentials['brief']);
        Queue::assertPushed(RunAgentWork::class, 1);
    }

    private function usePublicDomains(): void
    {
        $this->confirmWebsite();
        $this->business->forceFill(['website' => self::SHOP])->saveQuietly();
        $this->instance(PublicWebsiteFetcher::class, new class extends PublicWebsiteFetcher
        {
            protected function addresses(string $url): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_own_discovery_checks_public_sites_before_offering_a_choice_without_any_search_api(): void
    {
        $this->usePublicDomains();
        // An old key must never send this import down the legacy search path.
        config(['services.google.search_api_key' => 'fixture', 'services.google.search_engine_id' => 'fixture',
            'services.google.project_id' => 'test-project', 'services.google.credentials_path' => __FILE__]);
        Cache::put('gcp_vertex_access_token', 'fixture', 60);
        $text = implode("\n", [
            'shop.example | The shop | Owner',
            'www.google.com | Directory | List',
            '127.0.0.1 | IP | Not a candidate',
            'partner.example | Made up label | Advertises a bike service',
            'www.partner.example | Duplicate | More bicycles',
            'irrelevant.example | No evidence | Bicycle repairs',
            'generic.example | Generic | Bicycle repairs',
            'blocked.example | Blocked | Bicycle repairs',
            'other.example | Other | Bicycle repairs',
        ]);
        $shop = '<html><head><script type="application/ld+json">{"@type":"Service","serviceType":"Bicycle repairs","areaServed":"Perth"}</script></head>'
            .'<body><h1>Shop</h1><p>Unrelated content</p><form>secret@example.org</form></body></html>';
        $headers = ['Content-Type' => 'text/html'];
        Http::fake([
            self::SHOP => Http::response($shop),
            'aiplatform.googleapis.com/*' => Http::response([['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]]),
            'https://partner.example/' => Http::response('<main><h1>Local bicycle repair</h1></main>', 200, $headers),
            'https://irrelevant.example/' => Http::response('<h1>Cars</h1><footer><p>Bicycle repair</p></footer>', 200, $headers),
            'https://generic.example/' => Http::response('<h1>Our services</h1>', 200, $headers),
            'https://blocked.example/' => Http::response('<h1>Bicycle repairs</h1>', 403, $headers),
            'https://other.example/' => Http::response('<h1>Repairs</h1>', 200, $headers),
        ]);
        $this->postJson(route('agents.import.competitors', $this->business), ['query' => 'private search', 'market' => 'private market'])
            ->assertOk()->assertExactJson(['competitors' => [
                ['name' => 'partner.example', 'url' => 'https://partner.example/', 'matches' => ['Bicycle', 'repairs']],
                ['name' => 'other.example', 'url' => 'https://other.example/', 'matches' => ['repairs']],
            ]]);
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'aiplatform.googleapis.com')) {
                return false;
            }
            foreach (['Bicycle repairs', 'shop.example', 'Perth'] as $term) {
                $this->assertStringContainsString($term, $r->body());
            }
            foreach (['googleSearch', 'google_search', 'campaign=sample', '/shop?', 'private search', 'private market', 'Private workspace', 'secret@', 'Unrelated content'] as $excluded) {
                $this->assertStringNotContainsString($excluded, $r->body());
            }

            return true;
        });
        Http::assertSentCount(7);
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        Queue::assertNothingPushed();
    }

    public function test_a_branded_platform_uses_its_public_title_to_identify_the_offer(): void
    {
        $this->usePublicDomains();
        $ai = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $ai);
        $ai->expects($this->once())->method('generateContent')
            ->willReturnCallback(function ($model, $prompt) {
                $this->assertStringContainsString('Compliance scanner', $prompt);
                $this->assertStringNotContainsString('Brand Platform', $prompt);
                $this->assertStringNotContainsString('sales@shop.example', $prompt);

                return ['text' => 'rival.example | Rival | Compliance scanner'];
            });

        $shop = '<html><head><title>Compliance scanner - Brand</title><meta property="og:site_name" content="Brand">
            <meta name="description" content="Contact sales@shop.example">
            <script type="application/ld+json">{"@type":"Product","name":"Brand Platform"}</script>
            </head><body><h1>Welcome</h1></body></html>';
        Http::fake([
            self::SHOP => Http::response($shop),
            'https://rival.example/' => Http::response('<h1>Verify compliance</h1>', 200, ['Content-Type' => 'text/html']),
        ]);
        $this->postJson(route('agents.import.competitors', $this->business))
            ->assertOk()->assertJsonPath('competitors.0.matches', ['Compliance']);
        Queue::assertNothingPushed();
    }

    public function test_page_copy_fallback_never_invents_a_market_or_accepts_a_platform_mismatch(): void
    {
        $this->usePublicDomains();
        $ai = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $ai);
        $ai->expects($this->once())->method('generateContent')
            ->willReturnCallback(function ($model, $prompt, $settings, $system, $thinking, $search, $retries, $image, $mime, $context) {
                $this->assertFalse($search);
                $this->assertStringContainsString('Outlook', $prompt);
                $this->assertStringNotContainsString('Sydney', $prompt);
                $this->assertSame('agent_competitor_suggestions', $context['operation']);
                $this->assertSame($this->business->id, $context['customer_id']);
                $this->assertTrue($context['private_input']);

                return ['text' => 'rival.example | Rival | Drafts email replies in Outlook'];
            });
        Http::fake([
            self::SHOP => Http::response('<main><h1>AI email assistant for Outlook</h1></main>'),
            'https://rival.example/' => Http::response('<h1>AI email assistant for Gmail</h1>', 200, ['Content-Type' => 'text/html']),
        ]);
        $this->postJson(route('agents.import.competitors', $this->business))->assertOk()->assertExactJson(['competitors' => []]);
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_an_unreadable_website_leaves_manual_entry_available_without_contacting_ai(): void
    {
        $this->usePublicDomains();
        Http::fake([self::SHOP => Http::response('site details', 403)]);
        $this->postJson(route('agents.import.competitors', $this->business))
            ->assertUnprocessable()->assertJsonValidationErrors('competitor')->assertDontSee('site details');
        $this->postJson(route('agents.import.brief', $this->business))
            ->assertUnprocessable()->assertJsonValidationErrors('brief')->assertDontSee('site details');
        Http::assertSentCount(2);
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        Queue::assertNothingPushed();
    }

    public function test_manual_confirmation_starts_a_comparison_without_discovery(): void
    {
        $this->confirmWebsite();
        Http::fake();
        $this->post(route('agents.tools.share', [$this->business, 'competitor']), [
            'competitor_url' => 'https://8.8.8.8/', 'consent' => true,
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'competitor'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        Queue::assertPushed(RunAgentWork::class, 1);
        Http::assertNothingSent();
    }

    public function test_only_verified_owners_with_a_confirmed_website_and_relevant_assignment_can_import(): void
    {
        Http::fake();
        $urls = [route('agents.import.brief', $this->business), route('agents.import.competitors', $this->business)];
        foreach ($urls as $url) {
            $this->postJson($url)->assertNotFound();
        }
        $this->confirmWebsite();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $outsider = User::factory()->create();
        foreach ($urls as $url) {
            $this->actingAs($member)->postJson($url)->assertNotFound();
            $this->actingAs($outsider)->postJson($url)->assertNotFound();
        }
        $this->actingAs($this->owner);
        $this->business->agentHires()->update(['status' => 'paused']);
        foreach ($urls as $url) {
            $this->actingAs($this->owner)->postJson($url)->assertNotFound();
        }
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
