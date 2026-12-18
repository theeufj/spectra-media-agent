<?php

namespace Tests\Feature;

use App\Features\AutoHealing;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\AdminMonitorService;
use App\Services\Campaigns\SingleGoogleSearchLandingPage;
use App\Services\GeminiService;
use App\Services\GoogleAds\CommonServices\ReadCampaignConfiguration;
use App\Services\GoogleAds\CommonServices\UpdateResponsiveSearchAd;
use App\Services\GoogleAds\GenerateReviewedRsaCopy;
use App\Services\GoogleAds\GoogleAdStrengthRepair;
use App\Services\GoogleAds\GoogleStrengthReview;
use App\Services\GoogleAds\RsaCopyReviewUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\TestCase;

class GoogleStrengthReviewTest extends TestCase
{
    use DatabaseTransactions;

    private const TARGET = 'customers/123/campaigns/9';

    private const AD = 'customers/123/adGroupAds/456~789';

    private const EXISTING = [
        'headlines' => ['Google Ads for Small Business', 'Search Ads Written for You', 'Find Local Customers', 'Track Enquiries', 'See Your Ad Before You Sign Up'],
        'descriptions' => ['See a free Google ad draft for your website. Sign up to save your ad.',
            'Get a preview free. Google Ads management is US$99/month. Ad spend is separate.',
            'We research keywords for local campaigns. You choose the ad budget.'],
    ];

    private Campaign $campaign;

    private Strategy $strategy;

    private array $row;

    private string $fingerprint;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::factory()->create(['google_ads_customer_id' => '123', 'google_ads_link_status' => 'active', 'service_type' => 'managed']);
        Feature::for($customer)->activate(AutoHealing::class);
        $this->campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'status' => 'active',
            'google_ads_campaign_id' => self::TARGET, 'landing_page_url' => 'https://example.test/#preview',
            'spend_guardrails' => ['preserve_approved_search_copy' => true, 'automation_limits' => ['max_cpc_bid_micros' => 4400000]],
            'daily_budget' => '22.00', 'total_budget' => '153.84']);
        $this->strategy = Strategy::factory()->create(['campaign_id' => $this->campaign->id, 'platform' => 'Google Ads',
            'signed_off_at' => now(), 'google_ads_ad_group_id' => 'customers/123/adGroups/456',
            'campaign_type' => 'search', 'bidding_strategy' => ['single_landing_page' => true]]);
        $url = SingleGoogleSearchLandingPage::url($this->campaign, $this->strategy);
        $this->strategy->update(['execution_result' => ['metadata' => ['google_search_baseline' => [
            'single_landing_page_url' => $url, 'ads' => [['resource' => self::AD, 'final_urls' => [$url], ...self::EXISTING]],
        ]]]]);
        $this->row = ['campaign' => ['resourceName' => self::TARGET, 'status' => 'ENABLED'], 'adGroup' => ['status' => 'ENABLED'],
            'adGroupAd' => ['resourceName' => self::AD, 'status' => 'ENABLED', 'adStrength' => 'POOR',
                'actionItems' => ['Add unique headlines.'], 'policySummary' => ['approvalStatus' => 'APPROVED', 'reviewStatus' => 'REVIEWED'],
                'ad' => ['id' => '789', 'finalUrls' => [$url], 'responsiveSearchAd' => array_map(
                    fn ($texts) => array_map(fn ($text) => ['text' => $text], $texts), self::EXISTING)]]];
        $this->fingerprint = GoogleAdStrengthRepair::copyFingerprint(GoogleAdStrengthRepair::ad($this->row));
        Queue::fake(); // Ignore the fixture's onboarding jobs.
        $this->app->bind(UpdateResponsiveSearchAd::class, fn () => $this->fail('A staged review must never resolve the Google ad writer.'));
    }

    private function observations(array ...$observations): void
    {
        $reader = $this->createMock(ReadCampaignConfiguration::class);
        $reader->expects($this->exactly(count($observations)))->method('ads')->with('123', self::TARGET)
            ->willReturnOnConsecutiveCalls(...array_map(fn ($row) => [$row], array_values($observations)));
        $this->app->bind(ReadCampaignConfiguration::class, fn () => $reader);
    }

    private function review(): array
    {
        return app(GoogleStrengthReview::class)->review($this->campaign, $this->strategy, $this->fingerprint);
    }

    public function test_real_generation_and_review_only_stage_new_non_price_options_that_fit_beside_the_originals(): void
    {
        $before = [$this->campaign->fresh()->getAttributes(), $this->strategy->fresh()->getAttributes()];
        $this->observations($this->row, $this->row);
        $gemini = $this->createMock(GeminiService::class);
        $gemini->expects($this->once())->method('generateContent')->with(config('ai.models.default'), $this->stringContains('Add unique headlines.'))
            ->willReturn(['text' => json_encode(['headlines' => ['Track enquiries!', 'Google Search Ad Preview', 'Preview at example.com', 'See Your Ad Draft'],
                'descriptions' => ['Google Ads management for US$99/month.', 'Preview a Search ad built from your website.', 'Review your draft online.']])]);
        $this->app->instance(GeminiService::class, $gemini);
        $reviewer = $this->createMock(AdminMonitorService::class);
        $reviewer->expects($this->once())->method('reviewAdCopy')->willReturn(['overall_status' => 'approved',
            'programmatic_validation' => ['is_valid' => true, 'fee_scope' => ['is_valid' => true]],
            'gemini_feedback' => ['overall_score' => 88, 'factual_accuracy' => true, 'intent_relevance' => true,
                'feedback' => ['headlines' => [], 'descriptions' => []], 'blocking_issues' => []]]);
        $this->app->instance(AdminMonitorService::class, $reviewer);

        $result = $this->review();

        $this->assertSame('staged', $result['status']);
        $this->assertSame('reviewed_draft', $result['source']);
        $this->assertSame(88, $result['reviewer_score']);
        $this->assertSame(['headlines' => ['Google Search Ad Preview', 'See Your Ad Draft'], 'descriptions' => ['Preview a Search ad built from your website.']], $result['copy']);
        $this->assertSame([5, 3, 'POOR', 1], [$result['existing_headlines'], $result['existing_descriptions'], $result['ad_strength'], $result['attempts']]);
        $this->assertSame($before, [$this->campaign->fresh()->getAttributes(), $this->strategy->fresh()->getAttributes()]);
        $this->assertSame(0, $this->strategy->adCopies()->count());
        $this->assertSame(0, app(GoogleAdStrengthRepair::class)->attemptCount($this->campaign, self::AD));
        Queue::assertNothingPushed();
    }

    public function test_review_unavailable_allows_only_exact_sentences_from_matching_signed_descriptions(): void
    {
        $this->observations($this->row, $this->row, $this->row, $this->row);
        $generator = $this->createMock(GenerateReviewedRsaCopy::class);
        $generator->expects($this->exactly(2))->method('generate')->willThrowException(new RsaCopyReviewUnavailable);
        $this->app->instance(GenerateReviewedRsaCopy::class, $generator);

        $result = $this->review();
        $this->assertSame('approved_description', $result['source']);
        $this->assertSame('review_unavailable', $result['fallback_reason']);
        $this->assertNull($result['reviewer_score']);
        $this->assertSame(['Sign up to save your ad.', 'Get a preview free.', 'You choose the ad budget.'], $result['copy']['headlines']);
        $this->assertSame([], $result['copy']['descriptions']);

        $metadata = $this->strategy->execution_result;
        $metadata['metadata']['google_search_baseline']['ads'][0]['descriptions'][0] = 'Different approved text.';
        $this->strategy->update(['execution_result' => $metadata]);
        $this->assertSame('blocked', $this->review()['status']);
    }

    public function test_stale_and_wrong_account_or_unreviewed_targets_never_request_generation(): void
    {
        $this->mock(GenerateReviewedRsaCopy::class)->shouldNotReceive('generate');
        $other = $this->row;
        $other['campaign']['resourceName'] = 'customers/999/campaigns/9';
        $changed = $this->row;
        $changed['adGroupAd']['ad']['responsiveSearchAd']['headlines'][0]['text'] = 'New text';
        $pending = $this->row;
        $pending['adGroupAd']['policySummary']['reviewStatus'] = 'REVIEW_IN_PROGRESS';
        $healthy = $this->row;
        $healthy['adGroupAd']['adStrength'] = 'GOOD';
        $wrongUrl = $this->row;
        $wrongUrl['adGroupAd']['ad']['finalUrls'] = ['https://example.test/other'];
        $this->observations($other, $changed, $pending, $healthy, $wrongUrl);
        foreach ([$other, $changed, $pending, $healthy] as $_) {
            $this->assertSame('weak_ad_not_confirmed', $this->review()['reason']);
        }
        $this->assertSame('ad_destination_changed', $this->review()['reason']);
    }

    public function test_disabled_automation_and_unsigned_or_unlocked_copy_do_not_request_a_review(): void
    {
        $this->mock(GenerateReviewedRsaCopy::class)->shouldNotReceive('generate');
        $this->app->bind(ReadCampaignConfiguration::class, fn () => $this->fail('Disabled review must not contact Google.'));
        Feature::for($this->campaign->customer)->deactivate(AutoHealing::class);
        $this->assertSame('auto_healing_disabled', $this->review()['reason']);
        Feature::for($this->campaign->customer)->activate(AutoHealing::class);
        $this->campaign->update(['spend_guardrails' => []]);
        $this->assertSame('skipped', $this->review()['status']);
        $this->strategy->update(['signed_off_at' => null]);
        $this->assertSame('signed_search_strategy_required', $this->review()['reason']);
    }

    public function test_provider_pin_changed_while_generating_discards_reviewed_assets(): void
    {
        $changed = $this->row;
        $changed['adGroupAd']['ad']['responsiveSearchAd']['headlines'][0]['pinnedField'] = 'HEADLINE_1';
        $this->observations($this->row, $changed);
        $generator = $this->createMock(GenerateReviewedRsaCopy::class);
        $generator->expects($this->once())->method('generate')->willReturn(['copy' => ['headlines' => ['Preview a Search Ad'], 'descriptions' => []],
            'review' => ['gemini_feedback' => ['overall_score' => 89]]]);
        $this->app->instance(GenerateReviewedRsaCopy::class, $generator);

        $result = $this->review();

        $this->assertSame('ad_changed_during_review', $result['reason']);
        $this->assertArrayNotHasKey('copy', $result);
    }
}
