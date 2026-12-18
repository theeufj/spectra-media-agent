<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\CustomerPage;
use App\Models\Strategy;
use App\Services\Campaigns\SingleGoogleSearchLandingPage;
use App\Services\GoogleAds\CommonServices\LinkCampaignAsset;
use App\Services\GoogleAds\CommonServices\ReadCampaignConfiguration;
use App\Services\GoogleAds\GoogleExtensionReview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class GoogleExtensionReviewTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCOUNT = '1234567890';

    private const RESOURCE = 'customers/1234567890/campaigns/61';

    private const AD = 'customers/1234567890/adGroupAds/19~20';

    private const DESCRIPTIONS = ['Book a consultation. We are open for weekend appointments.', 'Fees start at $39. Local team available.'];

    private Campaign $campaign;

    private Strategy $strategy;

    private array $state;

    private array $links = [];

    private array $ads;

    protected function setUp(): void
    {
        parent::setUp();
        $customer = Customer::factory()->create(['google_ads_customer_id' => self::ACCOUNT, 'is_sandbox' => false, 'website' => 'https://example.com']);
        $this->campaign = Campaign::factory()->create(['status' => 'active', 'customer_id' => $customer->id,
            'landing_page_url' => 'https://example.com/#form', 'google_ads_campaign_id' => self::RESOURCE]);
        $this->strategy = Strategy::factory()->create(['campaign_id' => $this->campaign->id, 'signed_off_at' => now(),
            'platform' => 'Google Ads', 'campaign_type' => 'search', 'google_ads_campaign_id' => '61', 'bidding_strategy' => ['single_landing_page' => true]]);
        $url = SingleGoogleSearchLandingPage::url($this->campaign, $this->strategy);
        $this->strategy->update(['execution_result' => ['metadata' => ['google_search_baseline' => ['single_landing_page_url' => $url, 'ads' => [['resource' => self::AD, 'descriptions' => self::DESCRIPTIONS]]]]]]);
        $this->state = [
            'settings' => [['campaign' => ['resourceName' => self::RESOURCE, 'advertisingChannelType' => 'SEARCH', 'status' => 'ENABLED',
                'assetAutomationSettings' => [['assetAutomationType' => 'FINAL_URL_EXPANSION_TEXT_ASSET_AUTOMATION', 'assetAutomationStatus' => 'OPTED_OUT']],
                'excludedParentAssetFieldTypes' => ['SITELINK']]]],
            'ads' => [['adGroup' => ['type' => 'SEARCH_STANDARD'], 'adGroupAd' => ['ad' => ['type' => 'RESPONSIVE_SEARCH_AD', 'finalUrls' => [$url]]]]],
            'keywords' => [], 'customer_assets' => [], 'campaign_assets' => [], 'group_assets' => [],
            'customer_locations' => [], 'campaign_locations' => [], 'group_locations' => [],
        ];
        $this->ads = [['campaign' => ['status' => 'ENABLED', 'resourceName' => self::RESOURCE], 'adGroup' => ['status' => 'ENABLED'],
            'adGroupAd' => ['resourceName' => self::AD, 'status' => 'ENABLED', 'policySummary' => ['approvalStatus' => 'APPROVED', 'reviewStatus' => 'REVIEWED'],
                'ad' => ['finalUrls' => [$url], 'responsiveSearchAd' => ['descriptions' => array_map(fn ($text) => ['text' => $text], [...self::DESCRIPTIONS, 'Unsigned claim.'])]]]]];
        $reader = $this->createMock(ReadCampaignConfiguration::class);
        $reader->method('singleLandingPageState')->with(self::ACCOUNT, self::RESOURCE)->willReturnCallback(fn () => $this->state);
        $reader->method('campaignTextAssets')->with(self::ACCOUNT, self::RESOURCE)->willReturnCallback(fn () => $this->links);
        $reader->method('ads')->with(self::ACCOUNT, self::RESOURCE)->willReturnCallback(fn () => $this->ads);
        $this->app->bind(ReadCampaignConfiguration::class, fn () => $reader);
        $this->app->bind(LinkCampaignAsset::class, fn () => $this->fail('An extension review must never attach assets.'));
    }

    private function review(): array
    {
        return app(GoogleExtensionReview::class)->review($this->campaign, $this->strategy);
    }

    private function link(string $text, string $primary = 'ELIGIBLE', string $status = 'ENABLED', string $field = 'CALLOUT'): array
    {
        return ['campaign' => ['resourceName' => self::RESOURCE],
            'campaignAsset' => ['status' => $status, 'fieldType' => $field, 'primaryStatus' => $primary],
            'asset' => $field === 'CALLOUT' ? ['calloutAsset' => ['calloutText' => $text]] : ['structuredSnippetAsset' => ['header' => $text]]];
    }

    public function test_single_destination_is_verified_but_only_approved_complete_sentences_are_proposed_without_mutation(): void
    {
        $before = [$this->campaign->fresh()->getAttributes(), $this->strategy->fresh()->getAttributes()];
        $result = $this->review();
        $this->assertTrue($result['single_page_verified']);
        $this->assertSame('staged', $result['status']);
        $this->assertSame(0, $result['eligible_callouts']);
        $this->assertSame(2, $result['proposed_callouts']);
        $this->assertSame(['callouts' => ['Book a consultation', 'Local team available'], 'structured_snippet' => null], $result['proposal']);
        $this->assertSame($result, $this->review());
        $this->assertSame($before, [$this->campaign->fresh()->getAttributes(), $this->strategy->fresh()->getAttributes()]);
    }

    public function test_counts_only_distinct_eligible_links_and_never_reproposes_a_paused_or_pending_link(): void
    {
        $this->links = [$this->link('Local team available', 'PENDING'), $this->link('BOOK A CONSULTATION', 'PAUSED', 'PAUSED'),
            $this->link('In store'), $this->link('in store'), $this->link('On site'), $this->link('Remote')];
        $result = $this->review();
        $this->assertSame(3, $result['eligible_callouts']);
        $this->assertSame('blocked', $result['status']);
        $this->assertTrue($result['single_page_verified']);
        $this->assertSame([], $result['proposal']);
        $this->links[] = $this->link('By appointment');
        $this->links[] = $this->link('Types', field: 'STRUCTURED_SNIPPET');
        $this->assertSame('verified', $this->review()['status']);
    }

    public function test_proposals_must_be_distinct_verified_and_fit_the_remaining_gap(): void
    {
        CustomerPage::create(['customer_id' => $this->campaign->customer_id, 'url' => 'https://example.com',
            'content' => 'Morning appointments. Express support. Repairs, cleaning, maintenance.']);
        $this->strategy->update(['ad_extensions' => ['callouts' => ['Made up', 'Morning appointments', 'Express support', 'https://elsewhere.test/'],
            'structured_snippets' => [['header' => 'Types', 'values' => ['Repairs', 'repairs', 'Maintenance']],
                ['header' => 'Types', 'values' => ['Repairs', 'Consulting', 'Maintenance']],
                ['header' => 'Types', 'values' => ['Repairs', 'Cleaning', 'Maintenance'], 'url' => 'https://elsewhere.test/']]]]);
        $this->links = [$this->link('In store'), $this->link('On site'), $this->link('Remote')];
        $this->assertSame(['callouts' => ['Morning appointments'], 'structured_snippet' => ['header' => 'Types', 'values' => ['Repairs', 'Cleaning', 'Maintenance']]], $this->review()['proposal']);
    }

    public function test_wrong_campaign_or_disabled_serving_state_cannot_verify_the_review(): void
    {
        $this->ads[0]['campaign']['status'] = 'PAUSED';
        $this->assertSame('single_page_serving_ads_unverified', $this->review()['reason']);
        $this->ads[0]['campaign']['status'] = 'ENABLED';
        $this->ads[0]['campaign']['resourceName'] = 'customers/1234567890/campaigns/62';
        $this->assertSame('single_page_serving_ads_unverified', $this->review()['reason']);
        $this->ads[0]['campaign']['resourceName'] = self::RESOURCE;
        $this->links = [$this->link('In store')];
        $this->links[0]['campaign']['resourceName'] = 'customers/1234567890/campaigns/62';
        $this->assertSame('campaign_text_inventory_unverified', $this->review()['reason']);
    }

    public function test_google_reader_rejects_foreign_accounts_before_requesting_inventory(): void
    {
        $reader = new class($this->campaign->customer) extends ReadCampaignConfiguration
        {
            public function __construct(Customer $customer)
            {
                $this->customer = $customer;
            }

            protected function rows(string $customerId, string $query): array
            {
                throw new \LogicException('Unexpected cross-account Google query.');
            }
        };
        $this->expectException(\InvalidArgumentException::class);
        $reader->campaignTextAssets('9876543210', 'customers/9876543210/campaigns/61');
    }

    public function test_changed_destination_unapproved_ad_or_wrong_strategy_cannot_be_treated_as_verified_coverage(): void
    {
        $this->ads[0]['adGroupAd']['policySummary']['reviewStatus'] = 'REVIEW_IN_PROGRESS';
        $this->assertSame('no_unused_verified_text_assets', $this->review()['reason']);
        $this->state['campaign_assets'][] = ['campaignAsset' => ['fieldType' => 'SITELINK']];
        $this->assertFalse($this->review()['single_page_verified']);
        $this->assertSame('single_page_destinations_unverified', $this->review()['reason']);
        $this->state['campaign_assets'] = [];
        $this->campaign->update(['landing_page_url' => 'https://example.com/changed']);
        $this->assertSame('single_page_approval_changed', $this->review()['reason']);
        $this->strategy->google_ads_campaign_id = 'customers/9876543210/campaigns/61';
        $this->assertSame('single_page_approval_unverified', $this->review()['reason']);
    }
}
