<?php

namespace Tests\Feature;

use App\Jobs\ReviewCompetitiveCampaigns;
use App\Jobs\RunCompetitorIntelligence;
use App\Models\AgentRun;
use App\Models\Customer;
use App\Models\KnowledgeBase;
use App\Models\User;
use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\GeminiService;
use App\Services\GoogleSearchService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CompetitorDiscoveryFallbackTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['services.google.search_api_key' => null, 'services.google.search_engine_id' => null, 'services.firecrawl.api_key' => null]);
        $this->app->instance(PublicWebsiteFetcher::class, new class extends PublicWebsiteFetcher
        {
            protected function addresses(string $url): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    public function test_unconfigured_search_uses_grounding_and_traces_real_discovery_analysis_and_strategy(): void
    {
        $this->assertFalse(app(GoogleSearchService::class)->isConfigured());
        $customer = Customer::factory()->create(['website' => 'https://company.example']);
        $user = User::factory()->create();
        $customer->users()->attach($user, ['role' => 'owner']);
        KnowledgeBase::factory()->create(['source_type' => 'url', 'processing_status' => 'ready', 'user_id' => $user->id, 'customer_id' => $customer->id, 'content' => 'This company context']);
        KnowledgeBase::factory()->create(['source_type' => 'url', 'processing_status' => 'ready', 'user_id' => $user->id, 'customer_id' => $customer->id, 'content' => 'Excluded page', 'excluded_at' => now()]);
        KnowledgeBase::factory()->create(['source_type' => 'url', 'processing_status' => 'ready', 'user_id' => $user->id, 'content' => 'Unrelated account']);

        Http::fake(['rival.example/*' => Http::response('<html><body><h1>Rival product</h1></body></html>')]);
        $ai = $this->createMock(GeminiService::class);
        $this->app->instance(GeminiService::class, $ai);
        $ai->expects($this->exactly(3))->method('generateContent')->willReturnCallback(function ($model, $prompt, $config, $system, $thinking = false, $grounded = false, $retries = null, $image = null, $mime = null, $context = []) use ($customer) {
            $this->assertSame($customer->id, $context['customer_id']);
            if ($context['operation'] === 'competitor_discovery') {
                $this->assertTrue($grounded);
                $this->assertTrue($context['require_search_grounding']);
                $this->assertStringContainsString('This company context', $prompt);
                $this->assertStringNotContainsString('Unrelated account', $prompt);
                $this->assertStringNotContainsString('Excluded page', $prompt);

                return ['web_source_count' => 1, 'text' => '{"competitors":[{"url":"https://rival.example/","name":"Rival"}]}'];
            }

            return ['text' => $context['operation'] === 'competitor_analysis'
                ? '{"messaging":{"positioning":"Alternative"}}' : '{"executive_summary":"Test our product."}'];
        });

        (new RunCompetitorIntelligence($customer))->handle();

        $run = AgentRun::whereJob('RunCompetitorIntelligence')->latest('id')->firstOrFail();
        $this->assertSame('attention', $run->status);
        $this->assertSame('custom_search_not_configured', $run->note);
        $this->assertSame(0, $run->errors);
        $this->assertNotNull($customer->fresh()->competitor_analysis_at);
        $this->assertSame('gemini_grounded_search', $customer->competitors()->sole()->getAttribute('discovery_source'));
        $this->assertSame('Test our product.', $customer->fresh()->competitive_strategy['executive_summary']);
        $this->assertDatabaseHas('agent_executions', ['run_id' => $run->getAttribute('run_id'), 'customer_id' => $customer->id]);
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run->getAttribute('run_id'), 'event' => 'competitor_discovery', 'status' => 'degraded']);
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run->getAttribute('run_id'), 'event' => 'competitor_discovery', 'status' => 'completed']);
        Queue::assertPushed(ReviewCompetitiveCampaigns::class);
        Http::assertSentCount(2);
    }

    public function test_grounding_is_checked_in_stream_metadata_without_retrying_unsubstantiated_text(): void
    {
        config(['services.google.project_id' => 'fixture', 'services.openrouter.api_key' => 'configured', 'ai.fallback_chain' => []]);
        Cache::put('gcp_vertex_access_token', 'fake-token', 60);
        $text = ['candidates' => [['content' => ['parts' => [['text' => 'results']]]]]];
        $evidence = ['candidates' => [['groundingMetadata' => ['groundingChunks' => [
            ['web' => ['uri' => 'https://rival.example/']],
            ['web' => ['uri' => 'https://rival.example/']],
        ]]]]];
        Http::fake(['aiplatform.googleapis.com/*' => Http::sequence()
            ->push([$text, $evidence])->push([$text])->push([], 429)]);

        $search = fn () => app(GeminiService::class)->generateContent(config('ai.models.default'), 'Find competitors.',
            enableGoogleSearch: true, context: ['require_search_grounding' => true]);

        $this->assertSame(['text' => 'results', 'web_source_count' => 1], $search());
        $this->assertNull($search());
        $this->assertNull($search());
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'openrouter'));
    }

    public function test_failed_sources_preserve_the_last_strategy_and_do_not_request_campaign_reviews(): void
    {
        config(['services.google.search_api_key' => 'private-fixture', 'services.google.search_engine_id' => 'test']);
        Http::fake(['www.googleapis.com/*' => Http::response('unavailable', 503)]);
        $customer = Customer::factory()->create(['competitive_strategy' => ['previous' => true]]);
        $customer->competitors()->create(['url' => 'https://older.example/', 'domain' => 'older.example']);
        $ai = $this->createMock(GeminiService::class);
        $this->app->instance(GeminiService::class, $ai);
        $ai->expects($this->once())->method('generateContent')->willReturn(null);

        (new RunCompetitorIntelligence($customer))->handle();

        $run = AgentRun::whereJob('RunCompetitorIntelligence')->latest('id')->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('discovery_failed', $run->note);
        $this->assertContains('custom_search_unavailable', $run->details['issue_code']);
        $this->assertNull($customer->fresh()->competitor_analysis_at);
        $this->assertSame(['previous' => true], $customer->fresh()->competitive_strategy);
        $this->assertStringNotContainsString('private-fixture', DB::table('agent_steps')->where('run_id', $run->getAttribute('run_id'))->pluck('evidence')->join(''));
        Queue::assertNotPushed(ReviewCompetitiveCampaigns::class);
        Http::assertSentCount(1);
    }
}
