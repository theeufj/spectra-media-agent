<?php

namespace Tests\Unit\GoogleAds;

use App\Models\Customer;
use App\Services\GeminiService;
use App\Services\GoogleAds\KeywordResearch\GenerateKeywordHistoricalMetrics;
use App\Services\GoogleAds\KeywordResearch\GenerateKeywordIdeas;
use App\Services\GoogleAds\KeywordResearch\KeywordResearchService;
use Tests\TestCase;

class KeywordThemeDiscoveryTest extends TestCase
{
    private const OFFER = 'Design your own garden layout online, preview it free and buy the planting plan.';

    private array $prompts = [];

    private array $lookups = [];

    private array $expansions = [];

    public function test_fresh_seed_queries_are_blind_reviewed_and_measured_even_without_planner_suggestions(): void
    {
        $service = $this->service(['themes' => [
            ['name' => 'PAST-THEME', 'seeds' => ['old direction']],
            ['name' => 'Self-service design', 'seeds' => ['garden plans', 'Prior Suggestion', 'manual term',
                'design my own garden layout online', 'DESIGN   MY own garden layout Online', 'learn garden design',
                'garden planner tool', 'garden planning tools', 'garden layout app']],
            ['name' => 'Plant selection', 'seeds' => ['buy a planting plan', 'garden planner tool', 'garden layouts']],
            ['name' => 'Plant selection', 'seeds' => ['duplicate theme']],
        ]], ['reviews' => [
            $this->review(0), $this->review(1, false), $this->review(2), $this->review(3),
            $this->review(4), $this->review(5), $this->review(6),
        ]], ['success' => true, 'keywords' => [
            'design my own garden layout online' => ['avg_monthly_searches' => 110, 'average_cpc_micros' => 900_000],
            'garden planner tool' => ['avg_monthly_searches' => 250, 'text' => 'garden planner tool'],
            'garden planning tools' => ['avg_monthly_searches' => 250, 'text' => 'garden planner tool'],
            'garden layout app' => ['avg_monthly_searches' => 0],
            'buy a planting plan' => ['avg_monthly_searches' => 10],
            'garden layouts' => ['avg_monthly_searches' => 5000, 'text' => 'garden plans'],
        ]]);

        $result = $service->researchNewThemes('12345', 'Garden Studio', 'Landscaping', 'https://example.test/layout',
            'languageConstants/1000', ['geoTargetConstants/2036'], 3, ['manual term'], [
                'offer' => self::OFFER, 'goals' => 'Sell plans', 'exclusions' => 'DIY tutorials and free credits',
                'previous_themes' => ['past theme'], 'existing_keywords' => ['GardEn-Plans'],
                'failed_candidates' => [['text' => 'prior suggestion']], 'max_cpc_bid_micros' => 4_400_000,
                'reviewed_business_profile' => ['service_lines' => ['Off-campaign unrelated service']],
            ]);

        $this->assertCount(2, $this->prompts);
        [$generator, $review] = $this->prompts;
        foreach ($this->prompts as $prompt) {
            $this->assertStringContainsString(self::OFFER, $prompt);
            $this->assertStringContainsString('Sell plans', $prompt);
            $this->assertStringContainsString('DIY tutorials and free credits', $prompt);
            $this->assertStringNotContainsString('Off-campaign unrelated service', $prompt);
        }
        $this->assertStringContainsString('previous_themes', $generator);
        $this->assertStringContainsString('4400000', $generator);
        $this->assertStringContainsString('Review keyword candidates', $review);
        $this->assertStringContainsString('design my own garden layout online', $review);
        foreach (['4400000', 'Self-service design', 'previous_themes', 'Prior Suggestion', 'manual term', 'old direction', 'garden plans', 'duplicate theme'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $review);
        }
        $this->assertSame([['12345', ['design my own garden layout online', 'garden planner tool', 'garden planning tools',
            'garden layout app', 'buy a planting plan', 'garden layouts'], ['geoTargetConstants/2036'], 'languageConstants/1000']], $this->lookups);
        $this->assertSame('complete', $result['discovery']['status']);
        $this->assertSame(7, $result['discovery']['relevance_review']['candidate_count']);
        $this->assertSame(['Self-service design', 'Plant selection'], array_column($result['themes'], 'name'));
        $this->assertSame(['garden planner tool', 'buy a planting plan', 'design my own garden layout online'], array_column($result['keywords'], 'text'));
        $this->assertSame(['Self-service design', 'Plant selection', 'Self-service design'], array_column($result['keywords'], 'theme'));
        $this->assertSame(['PHRASE', 'PHRASE', 'PHRASE'], array_column($result['keywords'], 'match_type'));
        $this->assertSame(900_000, $result['keywords'][2]['average_cpc_micros']);
        $this->assertSame('Buyer can purchase this plan.', $result['keywords'][2]['selection_reason']);
    }

    public function test_quota_preserves_affordable_alternatives_and_demand_across_themes(): void
    {
        $themes = $metrics = [];
        foreach (range(1, 10) as $theme) {
            $seeds = [];
            foreach (range(1, 12) as $query) {
                $text = "garden plan {$theme} query {$query}";
                $seeds[] = $text;
                $metrics[$text] = ['avg_monthly_searches' => 1000 - $query, 'average_cpc_micros' => 9_000_000 - $query * 1_000_000];
            }
            $themes[] = ['name' => "Task {$theme}", 'seeds' => $seeds];
        }
        $service = $this->service(['themes' => $themes], ['reviews' => array_map($this->review(...), range(0, 39))],
            ['success' => true, 'keywords' => $metrics]);
        $result = $service->researchNewThemes('123', 'Garden Studio', maxKeywords: 10, businessContext: ['offer' => self::OFFER]);

        $this->assertCount(2, $this->prompts);
        $this->assertCount(1, $this->lookups);
        $this->assertCount(40, $this->lookups[0][1]);
        $this->assertCount(5, $result['themes']);
        $this->assertCount(10, $result['keywords']);
        $this->assertSame(['Task 1', 'Task 2', 'Task 3', 'Task 4', 'Task 5'], array_column(array_slice($result['keywords'], 0, 5), 'theme'));
        $this->assertSame('garden plan 1 query 1', $result['keywords'][0]['text']);
        $this->assertSame('garden plan 1 query 8', $result['keywords'][5]['text']);
    }

    public function test_zero_demand_expands_approved_seeds_under_the_campaign_targeting_and_independently_reviews_google_results(): void
    {
        $service = $this->service(['themes' => [
            ['name' => 'Interactive preview', 'seeds' => ['design my outdoor layout', 'garden lessons']],
            ['name' => 'Plant selection', 'seeds' => ['purchase a planting design']],
        ]], ['reviews' => [$this->review(0), $this->review(1, false), $this->review(2)]],
            ['success' => true, 'keywords' => ['design my outdoor layout' => ['avg_monthly_searches' => 0]]],
            [
                [
                    ['keyword' => 'garden plans', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'paused option', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'old design', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'garden lessons', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'purchase a planting design', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'design my outdoor layout', 'avg_monthly_searches' => 1000],
                    ['keyword' => 'layout without evidence', 'avg_monthly_searches' => null],
                    ['keyword' => 'layout without volume', 'avg_monthly_searches' => 0],
                    ['keyword' => '[invalid syntax]', 'avg_monthly_searches' => 5000],
                    ['keyword' => 'garden planner tool', 'avg_monthly_searches' => 90, 'average_cpc_micros' => 1_760_000],
                ],
                [
                    ['keyword' => 'garden planner tool', 'avg_monthly_searches' => 90],
                    ['keyword' => 'buy planting plans', 'avg_monthly_searches' => 140, 'low_top_of_page_bid_micros' => 730_000],
                    ['keyword' => 'gardening jobs', 'avg_monthly_searches' => 9000, 'average_cpc_micros' => 300_000],
                ],
            ],
            function (array $batch): array {
                return ['reviews' => array_map(fn ($item) => $this->review($item['id'], $item['keyword'] !== 'gardening jobs'), $batch)];
            });
        $result = $service->researchNewThemes('12345', 'Garden Studio', 'Landscaping', 'https://example.test/layout',
            'languageConstants/1000', ['geoTargetConstants/2036'], businessContext: [
                'offer' => self::OFFER, 'goals' => 'Sell plans', 'exclusions' => 'DIY tutorials and free credits',
                'existing_keywords' => ['GARDEN-plans', 'Paused option'], 'failed_candidates' => [['text' => 'old design']],
                'max_cpc_bid_micros' => 4_400_000,
            ]);

        $this->assertSame([
            ['12345', ['design my outdoor layout'], null, 'languageConstants/1000', ['geoTargetConstants/2036'], 100],
            ['12345', ['purchase a planting design'], null, 'languageConstants/1000', ['geoTargetConstants/2036'], 100],
        ], $this->expansions);
        $this->assertCount(3, $this->prompts);
        $prompt = $this->prompts[2];
        $this->assertStringContainsString(self::OFFER, $prompt);
        $this->assertStringContainsString('DIY tutorials and free credits', $prompt);
        $this->assertStringContainsString('gardening jobs', $prompt);
        foreach (['Interactive preview', 'Plant selection', '1760000', '4400000', 'garden lessons', 'invalid syntax', 'layout without'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $prompt);
        }
        $report = $result['discovery']['planner_expansion'];
        $this->assertSame(2, $report['queries']);
        $this->assertSame(3, $report['reviewed']);
        $this->assertSame(2, $report['accepted']);
        $keywords = array_column($result['keywords'], null, 'text');
        $this->assertCount(2, $keywords);
        $this->assertSame('Interactive preview', $keywords['garden planner tool']['theme']);
        $this->assertSame('Plant selection', $keywords['buy planting plans']['theme']);
        $this->assertSame('PHRASE', $keywords['garden planner tool']['match_type']);
        $this->assertSame(1_760_000, $keywords['garden planner tool']['average_cpc_micros']);
        $this->assertSame(730_000, $keywords['buy planting plans']['low_top_of_page_bid_micros']);
    }

    public function test_expansion_limits_calls_and_preserves_late_affordable_ideas_for_each_theme(): void
    {
        $themes = $replies = [];
        foreach (range(1, 4) as $theme) {
            $themes[] = ['name' => "Task {$theme}", 'seeds' => array_map(fn ($i) => "outdoor task {$theme} query {$i}", range(1, 8))];
            if ($theme <= 3) {
                $replies[] = array_map(fn ($i) => ['keyword' => "layout {$theme} variant {$i}", 'avg_monthly_searches' => 500 - $i,
                    'average_cpc_micros' => $i === 20 ? 900_000 : 10_000_000], range(1, 20));
            }
        }
        $service = $this->service(['themes' => $themes], ['reviews' => array_map($this->review(...), range(0, 31))],
            ['success' => true, 'keywords' => []], $replies,
            fn (array $batch) => ['reviews' => array_map($this->review(...), array_column($batch, 'id'))]);
        $result = $service->researchNewThemes('123', 'Garden Studio', maxKeywords: 6, businessContext: ['offer' => self::OFFER]);

        $this->assertCount(3, $this->expansions);
        foreach ($this->expansions as $request) {
            $this->assertLessThanOrEqual(8, count($request[1]));
        }
        $this->assertCount(3, $this->prompts);
        $this->assertLessThanOrEqual(36, $result['discovery']['planner_expansion']['reviewed']);
        $this->assertCount(6, $result['keywords']);
        foreach (range(1, 3) as $theme) {
            $this->assertContains("layout {$theme} variant 20", array_column($result['keywords'], 'text'));
        }
    }

    public function test_failed_optional_review_preserves_only_the_verified_direct_query(): void
    {
        foreach (['{"reviews":[', ['reviews' => [$this->review(0), $this->review(99)]]] as $failedReview) {
            $service = $this->service(['themes' => [['name' => 'Plan builder', 'seeds' => ['garden planner']]]],
                ['reviews' => [$this->review(0)]], ['success' => true, 'keywords' => ['garden planner' => ['avg_monthly_searches' => 90]]],
                [[['keyword' => 'landscape planner', 'avg_monthly_searches' => 200]]], $failedReview);
            $result = $service->researchNewThemes('123', 'Garden Studio', businessContext: ['offer' => self::OFFER]);

            $this->assertSame(['garden planner'], array_column($result['keywords'], 'text'));
            $this->assertSame(0, $result['discovery']['planner_expansion']['accepted']);
        }
    }

    public function test_partial_expansion_review_without_direct_demand_leaves_themes_available_for_a_later_retry(): void
    {
        $service = $this->service(['themes' => [['name' => 'Plan builder', 'seeds' => ['garden planner']]]],
            ['reviews' => [$this->review(0)]], ['success' => true, 'keywords' => []],
            [[['keyword' => 'landscape planner', 'avg_monthly_searches' => 200]]],
            ['reviews' => [$this->review(0), $this->review(99)]]);

        $result = $service->researchNewThemes('123', 'Garden Studio', businessContext: ['offer' => self::OFFER]);

        $this->assertSame('unavailable', $result['discovery']['status']);
        $this->assertSame([], $result['keywords']);
        $this->assertSame([], $result['themes']);
    }

    public function test_broken_generation_review_or_provider_evidence_never_admits_a_theme_or_burns_it_for_future_attempts(): void
    {
        $generated = ['themes' => [['name' => 'Garden preview', 'seeds' => ['garden planner']]]];
        foreach ([
            ['{"themes":[', null, null],
            [$generated, '{"reviews":[', null],
            [$generated, ['reviews' => [$this->review(0), $this->review(1)]], null],
            [$generated, ['reviews' => [$this->review(0), $this->review(0, false)]], null],
            [$generated, ['reviews' => [$this->review(0)]], ['success' => false]],
        ] as [$generation, $review, $metrics]) {
            $service = $this->service($generation, $review, $metrics);
            $result = $service->researchNewThemes('123', 'Garden Studio', businessContext: ['offer' => self::OFFER]);
            $this->assertSame('unavailable', $result['discovery']['status']);
            $this->assertSame([], $result['themes']);
            $this->assertSame([], $result['keywords']);
        }
    }

    public function test_no_offer_or_no_reviewed_demand_never_falls_back_to_manual_or_unverified_terms(): void
    {
        $missing = $this->service(null, null, null)->researchNewThemes('123', 'Garden Studio', userSeedKeywords: ['manual term']);
        $this->assertSame('missing_offer', $missing['discovery']['status']);
        $this->assertSame([], $missing['keywords']);

        $generated = ['themes' => [['name' => 'Task', 'seeds' => ['[invalid]', 'single', 'garden planner']]]];
        foreach ([
            [['reviews' => []], null],
            [['reviews' => [$this->review(0, false)]], null],
            [['reviews' => [$this->review(0)]], ['success' => true, 'keywords' => []]],
        ] as [$review, $metrics]) {
            $result = $this->service($generated, $review, $metrics, $metrics === null ? [] : [[]])
                ->researchNewThemes('123', 'Garden Studio', businessContext: ['offer' => self::OFFER]);
            $this->assertSame('complete', $result['discovery']['status']);
            $this->assertSame(['garden planner'], $result['themes'][0]['seeds']);
            $this->assertSame([], $result['keywords']);
        }
    }

    private function review(int $id, bool $commercial = true): array
    {
        return ['id' => $id, 'relevant' => true, 'commercial_intent' => $commercial, 'reason' => 'Buyer can purchase this plan.'];
    }

    private function service(array|string|null $generation, array|string|null $review, ?array $metrics,
        array $plannerReplies = [], array|string|\Closure|null $expandedReview = null): KeywordResearchService
    {
        $replies = array_values(array_filter([$generation, $review, $expandedReview], fn ($reply) => $reply !== null));
        $gemini = $this->createMock(GeminiService::class);
        $gemini->expects($this->exactly(count($replies)))->method('generateContent')
            ->willReturnCallback(function ($model, $prompt) use (&$replies) {
                $this->prompts[] = $prompt;
                $reply = array_shift($replies);
                if ($reply instanceof \Closure) {
                    preg_match('/Candidates: (\[.*?\])/', $prompt, $matches);
                    $reply = $reply(json_decode($matches[1], true, 32, JSON_THROW_ON_ERROR));
                }

                return ['text' => is_array($reply) ? json_encode($reply, JSON_THROW_ON_ERROR) : $reply];
            });
        $this->app->instance(GeminiService::class, $gemini);
        $history = $this->createMock(GenerateKeywordHistoricalMetrics::class);
        $history->expects($this->exactly($metrics === null ? 0 : 1))->method('__invoke')
            ->willReturnCallback(function (...$args) use ($metrics) {
                $this->lookups[] = $args;

                return $metrics;
            });
        $this->app->bind(GenerateKeywordHistoricalMetrics::class, fn () => $history);
        $planner = $this->createMock(GenerateKeywordIdeas::class);
        $planner->expects($this->exactly(count($plannerReplies)))->method('__invoke')
            ->willReturnCallback(function (...$args) use (&$plannerReplies) {
                $this->expansions[] = $args;

                return array_shift($plannerReplies);
            });
        $this->app->bind(GenerateKeywordIdeas::class, fn () => $planner);

        return new KeywordResearchService(new Customer(['name' => 'Garden Studio']));
    }
}
