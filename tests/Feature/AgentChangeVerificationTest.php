<?php

namespace Tests\Feature;

use App\Jobs\EvaluateABTests;
use App\Jobs\OptimizeCampaigns;
use App\Models\ABTest;
use App\Models\AgentRun;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Recommendation;
use App\Models\Strategy;
use App\Services\Agents\ABTestingAgent;
use App\Services\Agents\CampaignOptimizationAgent;
use App\Services\Agents\FacebookAdRelevanceDiagnosticsAgent;
use App\Services\Agents\ManagedCampaignStatus;
use App\Services\Agents\Optimization\RecommendationReadback;
use App\Services\Agents\SelfHealingAgent;
use App\Services\Campaigns\CampaignBudgetService;
use App\Services\LinkedInAds\CampaignService as LinkedIn;
use App\Services\MicrosoftAds\AdGroupService;
use App\Services\MicrosoftAds\KeywordReadback;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AgentChangeVerificationTest extends TestCase
{
    use DatabaseTransactions;

    private function campaign(array $changes = []): Campaign
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => '1234567890', 'facebook_ads_account_id' => 'act_123',
            'linkedin_ads_account_id' => '123', 'microsoft_ads_account_id' => '123', 'is_sandbox' => false]);

        return Campaign::factory()->for($customer)->create($changes + ['daily_budget' => '50.00', 'approved_daily_budget' => '50.00',
            'status' => 'active', 'primary_status' => 'ELIGIBLE', 'last_optimized_at' => null]);
    }

    public function test_successful_http_response_cannot_override_a_divergent_meta_readback(): void
    {
        $campaign = $this->campaign(['facebook_ads_campaign_id' => '456']);
        config(['services.facebook.system_user_token' => 'fake-token']);
        Http::fake([
            'graph.facebook.com/*/act_123*' => Http::response(['id' => 'act_123', 'currency' => 'AUD']),
            'graph.facebook.com/*/456*' => Http::sequence()
                ->push(['id' => '456', 'account_id' => '123', 'daily_budget' => '2500'])
                ->push(['success' => true])
                ->push(['id' => '456', 'account_id' => '123', 'daily_budget' => '2600']),
        ]);
        $result = app(CampaignBudgetService::class)->applyWithChanges($campaign, 50);
        $this->assertFalse($result['success']);
        $this->assertSame([], $result['changes']);
        $step = DB::table('agent_steps')->where('campaign_id', $campaign->id)->where('event', 'platform_write')->sole();
        $this->assertSame('unverified', $step->status);
        $facts = json_decode($step->evidence, true);
        $this->assertSame(50_000_000, $facts['expected']);
        $this->assertSame(26_000_000, $facts['observed']);
        $this->assertStringNotContainsString('fake-token', $step->evidence);
    }

    public function test_linkedin_status_must_match_campaign_and_account_without_retrying_the_write(): void
    {
        $campaign = $this->campaign(['linkedin_campaign_id' => '456']);
        $service = $this->createMock(LinkedIn::class);
        $before = ['id' => '456', 'account' => 'urn:li:sponsoredAccount:123', 'status' => 'ACTIVE'];
        $after = ['status' => 'PAUSED'] + $before;
        $service->expects($this->exactly(4))->method('getCampaign')->with('456')->willReturn($before, ['account' => 'urn:li:sponsoredAccount:999'] + $after, $before, $after);
        $service->expects($this->exactly(2))->method('updateStatus')->with('456', 'PAUSED')->willReturn(['success' => true]);
        $this->assertFalse(ManagedCampaignStatus::linkedIn($campaign, $service, 'PAUSED', 'decline'));
        $this->assertTrue(ManagedCampaignStatus::linkedIn($campaign, $service, 'PAUSED', 'decline'));
        $this->assertSame(['unverified', 'verified'], DB::table('agent_steps')->where('campaign_id', $campaign->id)
            ->where('event', 'platform_write')->orderBy('id')->pluck('status')->all());
    }

    public function test_microsoft_requires_exact_campaign_group_keyword_and_match_type(): void
    {
        $campaign = $this->campaign(['microsoft_ads_campaign_id' => '456']);
        $service = $this->createMock(AdGroupService::class);
        $service->expects($this->exactly(3))->method('getAdGroupsByCampaignId')->with('456')->willReturn([['Id' => 99]], [['Id' => 8]], [['Id' => 8]]);
        $keyword = ['Id' => 17, 'Status' => 'Active', 'MatchType' => 'Exact', 'Text' => 'smart ads'];
        $service->expects($this->exactly(2))->method('getKeywordsByAdGroupId')->with('8')->willReturn([['MatchType' => 'Broad'] + $keyword], [$keyword]);
        $receipt = ['ad_group_resource' => '8', 'criterion' => '17', 'keyword' => 'Smart Ads', 'match_type' => 'Exact'];
        $this->assertFalse(KeywordReadback::positive($campaign, $service, $receipt));
        $this->assertFalse(KeywordReadback::positive($campaign, $service, $receipt));
        $this->assertTrue(KeywordReadback::positive($campaign, $service, $receipt));
        $service->method('getNegativeKeywordsByCampaignIds')->willReturn(['EntityType' => 'Campaign', 'EntityId' => 456,
            'NegativeKeywords' => ['NegativeKeyword' => ['MatchType' => 'Exact', 'Text' => 'jobs']]]);
        $this->assertTrue(KeywordReadback::negative($service, '456', 'Jobs'));
        $this->assertFalse(KeywordReadback::negative($service, '789', 'Jobs'));
    }

    public function test_missing_network_flags_are_unknown_instead_of_false(): void
    {
        $campaign = $this->campaign(['google_ads_campaign_id' => '456']);
        $service = $this->createPartialMock(RecommendationReadback::class, ['rows']);
        (new \ReflectionProperty($service, 'customer'))->setValue($service, $campaign->customer);
        $row = ['campaign' => ['resourceName' => $campaign->googleAdsResourceName(), 'networkSettings' => []]];
        $service->method('rows')->willReturn([$row]);
        $this->assertFalse($service->confirmed($campaign, 'NETWORK_SETTINGS', ['network' => ['target_search_network' => false]]));
    }

    public function test_failed_analysis_leaves_the_campaign_due_and_records_the_error(): void
    {
        $campaign = $this->campaign(['google_ads_campaign_id' => '456']);
        $agent = $this->createMock(CampaignOptimizationAgent::class);
        $agent->method('analyze')->willThrowException(new \RuntimeException('Provider unavailable'));
        (new OptimizeCampaigns)->handle($agent, $this->createMock(FacebookAdRelevanceDiagnosticsAgent::class));
        $this->assertNull($campaign->fresh()->last_optimized_at);
        $this->assertGreaterThan(0, AgentRun::whereJob('OptimizeCampaigns')->latest('id')->firstOrFail()->errors);
    }

    public function test_optimizer_waits_for_readback_before_attempting_a_second_mutation(): void
    {
        $campaign = $this->campaign(['google_ads_campaign_id' => '456']);
        Strategy::factory()->for($campaign)->create(['platform' => 'Google Ads', 'google_ads_campaign_id' => '456']);
        $agent = $this->createMock(CampaignOptimizationAgent::class);
        $agent->method('analyze')->willReturn(['categorized' => ['auto_apply' => [['type' => 'BUDGET', 'suggested_value' => 40]]]]);
        $agent->expects($this->once())->method('applyRecommendation')->willReturn(['applied' => true, 'submitted' => true, 'receipt' => ['budget_cents' => 4000]]);
        $diagnostics = $this->createMock(FacebookAdRelevanceDiagnosticsAgent::class);
        (new OptimizeCampaigns)->handle($agent, $diagnostics);
        $row = Recommendation::whereCampaignId($campaign->id)->sole();
        $this->assertSame('pending_verification', $row->status);
        $this->assertNull($row->verified_at);
        $campaign->fresh()->update(['last_optimized_at' => null]);
        (new OptimizeCampaigns)->handle($agent, $diagnostics);
        $this->assertSame(1, Recommendation::whereCampaignId($campaign->id)->count());
        $this->assertSame('attention', AgentRun::whereJob('OptimizeCampaigns')->latest('id')->firstOrFail()->status);
    }

    public function test_escalations_are_not_credited_as_repairs(): void
    {
        $this->assertSame([], SelfHealingAgent::verifiedRepairs(['actions_taken' => [
            ['type' => 'escalated_recurring_violation'], ['type' => 'budget_alert'],
        ]]));
    }

    public function test_ab_results_count_state_transitions_without_claiming_a_platform_write(): void
    {
        $campaign = $this->campaign();
        $strategy = Strategy::factory()->for($campaign)->create();
        foreach (['learning', 'significant', 'stopped'] as $outcome) {
            ABTest::create(['campaign_id' => $campaign->id, 'strategy_id' => $strategy->id, 'variants' => [],
                'test_type' => ABTest::TYPE_HEADLINE, 'started_at' => now(), 'status' => ABTest::STATUS_RUNNING]);
        }
        $agent = $this->createMock(ABTestingAgent::class);
        $agent->method('evaluateTest')->willReturn(['action' => 'learning'], ['action' => 'significant'], ['action' => 'stopped']);
        (new EvaluateABTests)->handle($agent, $this->createMock(NotificationService::class));
        $run = AgentRun::whereJob('EvaluateABTests')->latest('id')->firstOrFail();
        $this->assertSame(2, $run->actions_taken);
        $this->assertSame(1, $run->details['outcomes']['learning']);
        $this->assertDatabaseMissing('agent_steps', ['campaign_id' => $campaign->id, 'event' => 'platform_write']);
    }
}
