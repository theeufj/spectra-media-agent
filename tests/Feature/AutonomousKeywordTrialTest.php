<?php

namespace Tests\Feature;

use App\Features\AutoHealing;
use App\Jobs\CheckGoogleSearchDelivery;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\Agents\GoogleSearchReachPlanner;
use App\Services\Agents\GoogleSearchReachRecovery;
use App\Services\GoogleAds\Diagnostics\InspectSearchDelivery;
use App\Services\GoogleAds\KeywordResearch\GenerateKeywordForecast;
use App\Services\GoogleAds\KeywordResearch\KeywordResearchService;
use App\Services\GoogleAds\KeywordResearch\MeasureKeywordTrial;
use App\Services\GoogleAds\KeywordResearch\SubmitSearchKeyword;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Enums\BiddingStrategyTypeEnum\BiddingStrategyType;
use Google\Ads\GoogleAds\V26\Enums\KeywordMatchTypeEnum\KeywordMatchType;
use Google\Ads\GoogleAds\V26\Services\GenerateKeywordForecastMetricsRequest;
use Google\Ads\GoogleAds\V26\Services\GenerateKeywordForecastMetricsResponse;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Google\Ads\GoogleAds\V26\Services\KeywordForecastMetrics;
use Google\Ads\GoogleAds\V26\Services\MutateAdGroupCriteriaRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Pennant\Feature;
use Tests\TestCase;

class AutonomousKeywordTrialTest extends TestCase
{
    use DatabaseTransactions;

    private Campaign $campaign;

    private TrialSearchAccount $account;

    private TrialResearchProvider $research;

    private TrialForecastProvider $forecast;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-18T08:00:00+11:00'));
        $customer = Customer::factory()->create(['google_ads_customer_id' => '1112223334',
            'name' => 'Harbour Removals', 'business_type' => 'Removalists', 'country' => 'AU',
            'description' => 'Local home and office removals.', 'website' => 'https://removals.example',
            'service_type' => 'managed', 'currency_code' => 'AUD', 'timezone' => 'Australia/Sydney', 'is_sandbox' => false]);
        Feature::for($customer)->activate(AutoHealing::class);
        $this->campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'status' => 'active',
            'google_ads_campaign_id' => 'customers/1112223334/campaigns/61',
            'product_focus' => 'Local home and office removals including weekends', 'target_market' => 'Sydney households and businesses',
            'goals' => ['Bookings'], 'daily_budget' => '22.00', 'approved_daily_budget' => '22.00',
            'budget_confirmed_at' => now()->subDays(20), 'total_budget' => '153.84',
            'start_date' => '2026-11-29', 'end_date' => '2026-12-22',
            'spend_guardrails' => [
                'google_total_budget' => ['currency' => 'AUD', 'total_micros' => 153_840_000,
                    'start_date' => '2026-11-29', 'end_date' => '2026-12-22'],
                'automation_limits' => ['enabled' => true, 'max_cpc_bid_micros' => 4_400_000,
                    'max_daily_budget_micros' => 22_000_000, 'currency_code' => 'AUD',
                    'approved_at' => now()->subDays(20)->toIso8601String(), 'source' => 'owner_cost_repair'],
            ]]);
        Strategy::factory()->create(['campaign_id' => $this->campaign->id, 'platform' => 'Google Ads',
            'campaign_type' => 'search', 'deployment_status' => 'active', 'deployed_at' => now()->subHours(15)]);

        $this->account = new TrialSearchAccount;
        $this->app->bind(InspectSearchDelivery::class, fn () => $this->account);
        $this->app->bind(MeasureKeywordTrial::class, fn () => new class($customer, $this->account) extends MeasureKeywordTrial
        {
            public function __construct(Customer $customer, private TrialSearchAccount $account)
            {
                $this->customer = $customer;
            }

            protected function rows(string $customerId, string $query): iterable
            {
                $this->account->queries[] = $query;
                if ($this->account->reportUnavailable) {
                    throw new \RuntimeException('Keyword results temporarily unavailable.');
                }
                if ($this->account->reportedClicks === 0) {
                    return;
                }
                $row = new GoogleAdsRow;
                $row->mergeFromJsonString(json_encode([
                    'campaign' => ['resourceName' => 'customers/1112223334/campaigns/61'],
                    'customer' => ['timeZone' => 'Australia/Sydney'],
                    'adGroupCriterion' => ['resourceName' => $this->account->keywords[1]['resource_name']],
                    'segments' => ['adNetworkType' => 'SEARCH', 'date' => now('Australia/Sydney')->toDateString()],
                    'metrics' => ['impressions' => 12, 'clicks' => $this->account->reportedClicks, 'costMicros' => 5_100_000],
                ], JSON_THROW_ON_ERROR));
                yield $row;
            }
        });
        $this->research = new TrialResearchProvider($customer);
        $this->forecast = new TrialForecastProvider;
        $planner = new class($this->research, $this->forecast) extends GoogleSearchReachPlanner
        {
            public function __construct(private TrialResearchProvider $research, private TrialForecastProvider $forecast) {}

            protected function historical(Customer $customer, array $texts, array $context): array
            {
                return TrialResearchProvider::metrics($texts);
            }

            protected function researchProvider(Customer $customer): KeywordResearchService
            {
                return $this->research;
            }

            protected function forecastProvider(Customer $customer): GenerateKeywordForecast
            {
                return $this->forecast;
            }
        };
        $this->app->instance(GoogleSearchReachPlanner::class, $planner);
        $this->app->bind(SubmitSearchKeyword::class, fn () => new class($customer, $this->account) extends SubmitSearchKeyword
        {
            public function __construct(Customer $customer, private TrialSearchAccount $account)
            {
                $this->customer = $customer;
            }

            protected function sendRequest(MutateAdGroupCriteriaRequest $request): ?string
            {
                $this->account->requests[] = $request->serializeToJsonString();
                if ($request->getValidateOnly()) {
                    return null;
                }
                $criterion = $request->getOperations()[0]->getCreate();
                $text = $criterion->getKeyword()->getText();
                $match = KeywordMatchType::name($criterion->getKeyword()->getMatchType());
                $bid = $criterion->getCpcBidMicros();
                $this->account->writes[] = [$text, $match, $bid];
                $resource = 'customers/1112223334/adGroupCriteria/7~'.(count($this->account->keywords) + 1);
                $this->account->keywords[] = [...$this->account->keywords[0], 'resource_name' => $resource,
                    'ad_group_resource' => $criterion->getAdGroup(), 'text' => $text,
                    'match_type' => $match, 'cpc_bid_micros' => $bid, 'keyword_cpc_bid_micros' => $bid];

                return $resource;
            }
        });
    }

    private function tick(): array
    {
        $this->app->call([new CheckGoogleSearchDelivery($this->campaign->id), 'handle']);

        return $this->campaign->refresh()->search_delivery_state;
    }

    public function test_hourly_job_finds_tests_and_verifies_a_new_theme_from_the_offer_alone(): void
    {
        $approved = $this->campaign->fresh()->spend_guardrails;
        $state = $this->tick();
        $this->assertSame('verifying', $state['status'], json_encode($state));
        $this->assertSame(12, $state['measurement']['complete_hours']);
        $this->assertSame(8, $state['measurement']['impressions']);
        $this->assertSame(0, $state['measurement']['clicks']);
        $this->assertSame([], $state['diagnosis']['issues']);
        $this->assertSame(4, (int) $state['diagnosis']['forecast']['clicks']);
        $this->assertTrue($state['diagnosis']['theme_discovery']['improved']);
        $this->assertStringContainsString($this->campaign->product_focus, $this->research->prompts[0]);
        $this->assertStringNotContainsString('office movers sydney', $this->research->prompts[0]);
        $this->assertStringContainsString('office movers sydney', $this->research->reviews[0]);
        $this->assertSame([['office movers sydney']], $this->research->measured);
        $this->assertSame([['office movers sydney', 'PHRASE', 4_400_000]], $this->account->writes);
        [$validation, $submission] = array_map(fn ($payload) => json_decode($payload, true), $this->account->requests);
        $this->assertTrue($validation['validateOnly']);
        $this->assertSame('1112223334', $submission['customerId']);
        $this->assertCount(1, $submission['operations']);
        $this->assertSame($validation['operations'], $submission['operations']);
        $this->assertSame('autonomous_theme', $state['repair']['origin']);
        $this->assertSame(153_840_000, $state['repair']['total_budget_micros']);
        $this->assertSame('Office relocation', $state['repair']['added_keywords'][0]['theme']);
        $this->assertSame([], $state['repair']['errors']);
        $this->assertTrue($state['repair']['readback_reach']['reach_gate']['ready']);
        $this->assertSame('verified', $state['cost_protection']['status']);
        $this->assertSame([4_400_000], array_unique($this->forecast->bids));
        $this->assertSame([6_410_000], array_unique($this->forecast->budgets));
        $this->assertContains(['office movers sydney'], $this->forecast->portfolios);
        $this->assertContains(['home removalists', 'office movers sydney'], $this->forecast->portfolios);

        $this->travel(1)->hour();
        $retry = $this->tick();
        $this->assertSame('verifying', $retry['status']);
        $this->assertCount(1, $this->account->writes);
        $this->assertCount(1, $this->research->prompts);

        $this->travel(26)->hours();
        $this->account->reportedClicks = 3;
        $verified = $this->tick();
        $this->assertSame('recovered', $verified['status'], json_encode($verified));
        $result = $verified['repair']['keyword_performance'];
        $this->assertSame('measured', $result['status']);
        $this->assertSame(12, $result['impressions']);
        $this->assertSame(3, $result['clicks']);
        $this->assertSame(5_100_000, $result['cost_micros']);
        $this->assertStringContainsString($state['repair']['added_keywords'][0]['resource'], last($this->account->queries));
        $this->assertStringNotContainsString($this->account->keywords[0]['resource_name'], last($this->account->queries));
        $this->assertCount(1, $this->account->writes);
        $this->assertSame($approved, $this->campaign->spend_guardrails);
        $this->assertSame('22.00', $this->campaign->approved_daily_budget);
        $this->assertSame([4_400_000, 4_400_000], array_column($this->account->keywords, 'cpc_bid_micros'));
    }

    public function test_zero_impressions_waits_for_twelve_complete_hours_before_opening_the_trial(): void
    {
        $this->account->impressions = 0;
        $this->travel(-1)->hour();
        $early = $this->tick();
        $this->assertSame(11, $early['measurement']['complete_hours']);
        $this->assertSame('collecting_complete_hours', $early['blocked_reason']);
        $this->assertSame([], $this->research->prompts);
        $this->assertSame([], $this->account->writes);

        $this->travel(1)->hour();
        $mature = $this->tick();
        $this->assertSame(12, $mature['measurement']['complete_hours']);
        $this->assertSame(0, $mature['measurement']['impressions']);
        $this->assertSame('verifying', $mature['status'], json_encode($mature));
        $this->assertCount(1, $this->research->prompts);
        $this->assertCount(1, $this->account->writes);
    }

    public function test_custom_period_cap_drift_during_forecasting_blocks_the_write_even_below_the_outer_limit(): void
    {
        // A$154.00 would fit the owner's outer ceiling but disagrees with the tighter Google contract.
        $this->forecast->onCombinedForecast = function (): void {
            $this->account->totalBudgetMicros = 154_000_000;
        };
        $state = $this->tick();
        $this->assertTrue($state['diagnosis']['theme_discovery']['improved']);
        $this->assertSame(153_840_000, $state['verified_limits']['total_budget_micros']);
        $this->assertSame('approved_budget_unverified', $state['blocked_reason']);
        $this->assertFalse($state['mutation_allowed']);
        $this->assertSame([], $this->account->writes);
        $this->assertArrayNotHasKey('repair', $state);
        $this->assertSame(153_840_000, $this->campaign->spend_guardrails['google_total_budget']['total_micros']);
    }

    public function test_traffic_on_the_original_keyword_is_never_counted_as_a_theme_click(): void
    {
        $trial = $this->tick();
        $this->assertSame('verifying', $trial['status']);
        $this->travel(6)->hours();
        $this->account->incumbentClicks = 3;
        $state = $this->tick();
        $this->assertSame(3, $state['verification']['clicks']);
        $this->assertSame('verifying', $state['status']);
        $result = $state['repair']['keyword_performance'];
        $this->assertSame('measured', $result['status']);
        $this->assertSame(0, $result['impressions']);
        $this->assertSame(0, $result['clicks']);
        $this->assertSame(0, $result['cost_micros']);
        $this->assertCount(1, $this->account->writes);
    }

    public function test_only_new_keywords_can_be_rolled_back_and_the_weekly_limit_survives(): void
    {
        $recovery = new class(app(GoogleSearchReachPlanner::class), $this->account) extends GoogleSearchReachRecovery
        {
            public array $pauses = [];

            public function __construct(GoogleSearchReachPlanner $planner, private TrialSearchAccount $account)
            {
                parent::__construct($planner);
            }

            protected function pauseNewKeywords(Customer $customer, array $resources, bool $validateOnly): void
            {
                $this->pauses[] = [$validateOnly, $resources];
                if (! $validateOnly) {
                    $this->account->keywords[1]['status'] = 'PAUSED';
                }
            }
        };
        $this->app->instance(GoogleSearchReachRecovery::class, $recovery);
        $trial = $this->tick();
        $resources = array_column($trial['repair']['added_keywords'], 'resource');
        $this->travel(28)->hours();
        $this->account->reportUnavailable = true;
        $this->assertSame('keyword_performance_unavailable', $this->tick()['blocked_reason']);
        $this->assertSame([], $recovery->pauses);
        $this->travel(1)->hour();
        $this->account->reportUnavailable = false;
        $this->assertSame('verified', $this->tick()['repair']['rollback']['status']);
        $this->assertSame([[true, $resources], [false, $resources]], $recovery->pauses);
        $this->assertSame(['ENABLED', 'PAUSED'], array_column($this->account->keywords, 'status'));
        $this->travel(1)->hour();
        $this->assertSame('collecting_complete_hours', $this->tick()['blocked_reason']);
        $this->travel(16)->hours();
        // With two days left, keep the second forecast affordable so the
        // weekly limit is the only reason to decline this portfolio.
        $this->forecast->projectedClicks = 6;
        $next = $this->tick();
        $this->assertSame('repair_attempt_limit', $next['blocked_reason']);
        $this->assertCount(1, $this->account->writes);
        $this->assertCount(2, $recovery->pauses);
        $this->assertSame($resources, $next['last_rolled_back_trial']['rollback']['resources']);
    }

    public function test_offer_change_during_forecasting_invalidates_the_entire_review(): void
    {
        $this->forecast->onCombinedForecast = function (): void {
            $this->campaign->update(['product_focus' => 'Storage only']);
        };
        $state = $this->tick();
        $this->assertSame('approved_automation_limits_changed', $state['blocked_reason']);
        $this->assertSame([], $this->account->requests);
    }

    public function test_revoking_limits_does_not_downgrade_a_cached_proposal_to_a_legacy_repair(): void
    {
        $this->account->impressions = 0;
        $this->forecast->onCombinedForecast = function (): void {
            $approval = $this->campaign->spend_guardrails;
            unset($approval['automation_limits']);
            $this->campaign->update(['spend_guardrails' => $approval]);
        };
        $this->assertSame('approved_automation_limits_changed', $this->tick()['blocked_reason']);
        $this->travel(1)->hour();
        $this->assertSame('approved_automation_limits_changed', $this->tick()['blocked_reason']);
        $this->assertSame([], $this->account->requests);
    }

    public function test_a_barren_first_round_causes_one_more_independent_pass_without_reusing_failed_terms(): void
    {
        $this->research->emptyFirstRound = true;
        $state = $this->tick();
        $this->assertSame('verifying', $state['status'], json_encode($state));
        $this->assertCount(2, $this->research->prompts);
        $this->assertStringContainsString('office movers sydney', $this->research->prompts[1]);
        $this->assertStringContainsString('Office relocation', $this->research->prompts[1]);
        $this->assertSame([0, 1], array_column($state['diagnosis']['theme_discovery']['rounds'], 'measured_candidates'));
        $this->assertSame(['Office relocation', 'Weekend bookings'], $state['theme_history'][0]['names']);
        $this->assertSame([['weekend removalists', 'PHRASE', 4_400_000]], $this->account->writes);
    }

    public function test_google_supplies_a_commercial_query_when_all_generated_terms_have_zero_demand(): void
    {
        $this->research->sparse = true;
        $state = $this->tick();
        $this->assertSame('verifying', $state['status'], json_encode($state));
        $this->assertSame([['office movers sydney']], $this->research->seeds);
        $this->assertCount(2, $this->research->reviews);
        $this->assertStringContainsString('commercial relocation', $this->research->reviews[1]);
        $this->assertSame([['commercial relocation', 'PHRASE', 4_400_000]], $this->account->writes);
        $this->assertSame('Office relocation', $state['repair']['added_keywords'][0]['theme']);
        $this->assertContains('commercial relocation', $state['theme_history'][0]['terms']);
        $this->assertContains(['home removalists', 'commercial relocation'], $this->forecast->portfolios);
    }

    public function test_clicks_arriving_during_research_cancel_the_proposed_trial(): void
    {
        $this->forecast->onCombinedForecast = function (): void {
            $this->account->incumbentClicks = 1;
        };
        $this->assertSame('keyword_stall_unconfirmed', $this->tick()['blocked_reason']);
        $this->assertSame([], $this->account->requests);
    }

    public function test_validation_only_checks_the_real_proposal_without_creating_a_criterion(): void
    {
        $this->account->impressions = 0;
        $snapshot = $this->account->inspect($this->campaign);
        $assessment = app(GoogleSearchReachPlanner::class)->assess($this->campaign, $snapshot, true);
        $submit = app(SubmitSearchKeyword::class, ['customer' => $this->campaign->customer])->dryRun();
        foreach ($assessment['candidate_keywords'] as $keyword) {
            $this->assertNull($submit->add($keyword, $snapshot['actual_cpc_ceiling_micros']));
        }
        $this->assertCount(1, $this->account->requests);
        $this->assertTrue(json_decode($this->account->requests[0], true)['validateOnly']);
        $this->assertSame([], $this->account->writes);
    }

    public function test_no_incremental_traffic_keeps_the_campaign_unchanged_until_fresh_research_is_due(): void
    {
        $this->forecast->lift = false;
        $first = $this->tick();
        $this->assertFalse($first['diagnosis']['theme_discovery']['improved']);
        $this->assertSame([], $this->account->writes);
        $this->travel(23)->hours();
        $this->tick();
        $this->assertCount(1, $this->research->prompts);
        $this->assertSame([], $this->account->writes);

        $this->travel(1)->hour();
        $this->forecast->lift = true;
        $next = $this->tick();
        $this->assertCount(2, $this->research->prompts);
        $this->assertStringContainsString('Office relocation', $this->research->prompts[1]);
        $this->assertStringContainsString('office movers sydney', $this->research->prompts[1]);
        $this->assertSame('verifying', $next['status'], json_encode($next));
        $this->assertSame([['weekend removalists', 'PHRASE', 4_400_000]], $this->account->writes);
    }
}

class TrialSearchAccount extends InspectSearchDelivery
{
    public array $requests = [];

    public array $writes = [];

    public array $queries = [];

    public bool $reportUnavailable = false;

    public int $reportedClicks = 0;

    public int $incumbentClicks = 0;

    public int $impressions = 8;

    public int $totalBudgetMicros = 153_840_000;

    public array $keywords = [['text' => 'home removalists', 'match_type' => 'PHRASE', 'status' => 'ENABLED',
        'ad_group_status' => 'ENABLED', 'ad_group_resource' => 'customers/1112223334/adGroups/7',
        'resource_name' => 'customers/1112223334/adGroupCriteria/7~1', 'cpc_bid_micros' => 4_400_000,
        'ad_group_cpc_bid_micros' => 4_400_000, 'keyword_cpc_bid_micros' => 4_400_000]];

    public function __construct() {}

    public function inspect(Campaign $campaign, ?\DateTimeInterface $since = null): ?array
    {
        $from = CarbonImmutable::instance($since ?? now());
        $through = CarbonImmutable::now()->subHours(3)->max($from);
        $hours = (int) $from->diffInHours($through);
        $clicks = $this->reportedClicks + $this->incumbentClicks;

        return ['status' => 2, 'channel' => 2, 'bidding_strategy' => BiddingStrategyType::MANUAL_CPC,
            'google_search_enabled' => true, 'search_partners_enabled' => false, 'approved_ads' => 1, 'eligible_keywords' => count($this->keywords),
            'budget_period' => 'CUSTOM_PERIOD', 'budget_explicitly_shared' => false, 'provider_daily_budget_micros' => 0,
            'total_budget_micros' => $this->totalBudgetMicros, 'start_date_time' => '2026-11-29 17:43:55', 'end_date_time' => '2026-12-22 23:59:59',
            'currency_code' => 'AUD', 'time_zone' => 'Australia/Sydney', 'account_time_zone_verified' => true,
            'daily_budget_micros' => 6_410_000, 'actual_cpc_ceiling_micros' => 4_400_000, 'cpc_bid_ceiling_micros' => 4_400_000,
            'geo_target_constants' => ['geoTargetConstants/2036'], 'excluded_geo_target_constants' => [],
            'language_constants' => ['languageConstants/1000'], 'negative_keywords' => [],
            'ad_schedule' => [], 'device_bid_modifiers' => [], 'unsupported_targeting' => [],
            'rank_evidence' => ['status' => 'collecting_evidence'], 'keywords' => $this->keywords,
            'measurement' => ['started_at' => $from->toIso8601String(), 'from' => $from->toIso8601String(),
                'through' => $through->toIso8601String(), 'complete_hours' => $hours,
                'impressions' => $clicks ? 24 : ($hours ? $this->impressions : 0), 'clicks' => $clicks,
                'cost_micros' => $clicks * 1_700_000, 'conversions' => 0]];
    }
}

class TrialResearchProvider extends KeywordResearchService
{
    public array $prompts = [];

    public array $reviews = [];

    public array $measured = [];

    public array $seeds = [];

    public bool $sparse = false;

    public bool $emptyFirstRound = false;

    protected function expandWithKeywordPlanner(string $customerId, array $seedKeywords, ?string $url, ?string $language, array $geoTargets, int $maxResults): array
    {
        $this->seeds[] = $seedKeywords;

        return $this->sparse ? [
            ['keyword' => 'commercial relocation', 'avg_monthly_searches' => 400, 'average_cpc_micros' => 1_700_000],
            ['keyword' => 'real estate agent', 'avg_monthly_searches' => 5000],
        ] : [];
    }

    protected function generateResearchText(string $prompt, array $settings): ?array
    {
        if (str_starts_with($prompt, 'Find distinct buyer-intent themes')) {
            $this->prompts[] = $prompt;
            $theme = count($this->prompts) === 1
                ? ['name' => 'Office relocation', 'seeds' => ['office movers sydney', 'office furniture suppliers']]
                : ['name' => 'Weekend bookings', 'seeds' => ['weekend removalists']];

            return ['text' => json_encode(['themes' => [$theme]])];
        }
        if (str_starts_with($prompt, 'Review keyword candidates')) {
            $this->reviews[] = $prompt;

            return ['text' => json_encode(['reviews' => [['id' => 0, 'relevant' => true, 'commercial_intent' => true,
                'reason' => 'A buyer booking a local move covered by this offer.']]])];
        }

        throw new \LogicException('Unexpected research request');
    }

    protected function themeMetrics(string $customerId, array $terms, array $geoTargets, ?string $language): array
    {
        $this->measured[] = $terms;

        return $this->sparse || ($this->emptyFirstRound && count($this->prompts) === 1)
            ? ['success' => true, 'keywords' => []] : self::metrics($terms);
    }

    public static function metrics(array $texts): array
    {
        $keywords = [];
        foreach ($texts as $text) {
            $keywords[$text] = ['text' => $text, 'avg_monthly_searches' => 250, 'average_cpc_micros' => 1_700_000];
        }

        return ['success' => true, 'checked_at' => now()->toIso8601String(), 'keywords' => $keywords];
    }
}

class TrialForecastProvider extends GenerateKeywordForecast
{
    public bool $lift = true;

    public int $projectedClicks = 12;

    public ?\Closure $onCombinedForecast = null;

    public array $bids = [];

    public array $budgets = [];

    public array $portfolios = [];

    public function __construct() {}

    protected function sendRequest(GenerateKeywordForecastMetricsRequest $request): GenerateKeywordForecastMetricsResponse
    {
        $campaign = $request->getCampaign();
        $strategy = $campaign->getBiddingStrategy()->getManualCpcBiddingStrategy();
        $this->bids[] = (int) $strategy->getMaxCpcBidMicros();
        $this->budgets[] = (int) $strategy->getDailyBudgetMicros();
        $terms = [];
        foreach ($campaign->getAdGroups() as $group) {
            foreach ($group->getKeywords() as $keyword) {
                $terms[] = $keyword->getText();
            }
        }
        $this->portfolios[] = $terms;
        if (count($terms) > 1 && $this->onCombinedForecast) {
            ($this->onCombinedForecast)();
        }
        $clicks = $this->lift && count($terms) > 1 ? $this->projectedClicks : 4;

        return new GenerateKeywordForecastMetricsResponse(['campaign_forecast_metrics' => new KeywordForecastMetrics([
            'clicks' => $clicks, 'cost_micros' => $clicks * 1_500_000,
        ])]);
    }
}
