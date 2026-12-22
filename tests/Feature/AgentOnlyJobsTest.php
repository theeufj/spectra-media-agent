<?php

namespace Tests\Feature;

use App\Jobs\ConfigureSetupConversionGoal;
use App\Jobs\CrawlPage;
use App\Jobs\CrawlSitemap;
use App\Jobs\DiscoverNavigationUrls;
use App\Jobs\ExtractBrandGuidelines;
use App\Jobs\GenerateFirstCampaign;
use App\Jobs\GenerateStrategy;
use App\Jobs\HarvestWebsiteAssets;
use App\Jobs\InvitePaidSetupCustomer;
use App\Jobs\ProvisionGoogleAdsAccount;
use App\Jobs\ScrapeCustomerWebsite;
use App\Jobs\SendGoogleAdsLinkInvitation;
use App\Jobs\SetupConversionTracking;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\KnowledgeBase;
use App\Models\User;
use App\Services\AssetHarvestingService;
use App\Services\BrandGuidelineExtractorService;
use App\Services\ConversionSetupService;
use App\Services\Crawling\WebsiteRenderer;
use App\Services\GeminiService;
use App\Services\GTM\GTMDetectionService;
use App\Services\KnowledgeBase\KnowledgeBaseRetriever;
use App\Services\Onboarding\SetupConversionGoal;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentOnlyJobsTest extends TestCase
{
    use DatabaseTransactions;

    private const WEBSITE = 'https://93.184.216.34';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Mail::fake();
        Notification::fake();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_creating_and_editing_an_agent_only_business_never_starts_advertising(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        $owner = User::factory()->create();
        $customer = Customer::factory()->create(['advertising_enabled' => false, 'website' => self::WEBSITE]);
        $customer->users()->attach($owner, ['role' => 'owner']);
        $this->assertFalse(CrawlSitemap::forCustomer($customer, $owner));
        ProvisionGoogleAdsAccount::dispatchIfNeeded($customer);

        $customer->update(['website' => self::WEBSITE.'/services', 'google_ads_customer_id' => '1234567890']);
        $customer->update(['service_type' => 'setup_only', 'setup_fee_paid_at' => now()]);
        InvitePaidSetupCustomer::dispatchIfReady($customer);

        $this->assertNoAdvertisingActivity();
    }

    public function test_stale_crawl_and_brand_jobs_skip_processing_and_failure_emails(): void
    {
        $owner = User::factory()->create();
        $customer = Customer::factory()->createQuietly(['website' => self::WEBSITE]);
        $customer->users()->attach($owner, ['role' => 'owner']);
        $navigation = new DiscoverNavigationUrls($customer, $owner);
        $brand = new ExtractBrandGuidelines($customer, force: true);
        $extractor = $this->createMock(BrandGuidelineExtractorService::class);
        $extractor->expects($this->never())->method('extractGuidelines');
        $assets = $this->createMock(AssetHarvestingService::class);
        $assets->expects($this->never())->method('extractImageUrls');

        // Keep the original model in memory to simulate work queued before the switch.
        Customer::whereKey($customer->id)->update(['advertising_enabled' => false]);
        (new ScrapeCustomerWebsite($customer))->handle(new GTMDetectionService);
        (new CrawlSitemap($owner, self::WEBSITE.'/sitemap.xml', $customer->id))->handle();
        (new CrawlPage($owner, self::WEBSITE, $customer->id))->handle();
        $navigation->handle();
        $navigation->failed(new \RuntimeException('Stale crawl'));
        $brand->handle($extractor);
        $brand->failed(new \RuntimeException('Stale extraction'));
        (new HarvestWebsiteAssets($customer))->handle($assets);

        $this->assertDatabaseMissing('knowledge_bases', ['customer_id' => $customer->id]);
        $this->assertDatabaseMissing('customer_pages', ['customer_id' => $customer->id]);
        $this->assertNoAdvertisingActivity();
    }

    public function test_losing_access_while_fetching_the_website_discards_tag_detection(): void
    {
        $customer = Customer::factory()->createQuietly(['website' => self::WEBSITE]);
        $renderer = $this->createMock(WebsiteRenderer::class);
        $renderer->expects($this->once())->method('html')->willReturnCallback(function () use ($customer) {
            Customer::whereKey($customer->id)->update(['advertising_enabled' => false]);

            return '<script src="https://www.googletagmanager.com/gtm.js?id=GTM-ABC123"></script>';
        });
        $this->app->instance(WebsiteRenderer::class, $renderer);

        (new ScrapeCustomerWebsite($customer))->handle(new GTMDetectionService);

        $this->assertNull($customer->fresh()->gtm_detected_at);
        $this->assertNoAdvertisingActivity();
    }

    public function test_the_paid_first_campaign_shortcut_cannot_override_an_agent_only_business(): void
    {
        config(['first_campaign.enabled' => true]);
        $owner = User::factory()->create();
        $customer = Customer::factory()->createQuietly(['website' => self::WEBSITE]);
        $customer->users()->attach($owner, ['role' => 'owner']);
        KnowledgeBase::create([
            'customer_id' => $customer->id, 'user_id' => $owner->id, 'url' => self::WEBSITE,
            'title' => 'Repairs', 'content' => str_repeat('We repair bikes and scooters. ', 20),
        ]);
        $this->assertTrue(GenerateFirstCampaign::qualifies($customer, paidFor: true));
        $job = new GenerateFirstCampaign($customer, paidFor: true);
        Customer::whereKey($customer->id)->update(['advertising_enabled' => false]);
        $this->assertFalse(GenerateFirstCampaign::qualifies($customer, paidFor: true));
        $retriever = $this->createMock(KnowledgeBaseRetriever::class);
        $retriever->expects($this->never())->method('search');

        $job->handle($this->createMock(GeminiService::class), $retriever);

        $this->assertDatabaseMissing('campaigns', ['customer_id' => $customer->id]);
        $this->assertNoAdvertisingActivity();
    }

    public function test_stale_account_tracking_and_strategy_jobs_leave_an_existing_account_alone(): void
    {
        $customer = Customer::factory()->createQuietly(['website' => self::WEBSITE, 'google_ads_customer_id' => '1234567890']);
        $campaign = Campaign::factory()->for($customer)->createQuietly();
        $tracking = $this->createMock(ConversionSetupService::class);
        $tracking->expects($this->never())->method('setup');
        $goal = $this->createMock(SetupConversionGoal::class);
        $goal->expects($this->never())->method('configure');
        $goal->expects($this->never())->method('failed');
        $this->app->instance(SetupConversionGoal::class, $goal);
        $configure = new ConfigureSetupConversionGoal($campaign, 'stale');
        Customer::whereKey($customer->id)->update(['advertising_enabled' => false]);
        $before = $customer->fresh()->getAttributes();

        (new ProvisionGoogleAdsAccount($customer))->handle();
        (new SendGoogleAdsLinkInvitation($customer))->handle();
        (new SetupConversionTracking($customer))->handle($tracking);
        $configure->handle($goal);
        $configure->failed(new \RuntimeException('Stale goal'));
        (new GenerateStrategy($campaign))->handle();

        $this->assertSame($before, $customer->fresh()->getAttributes());
        $this->assertNull($campaign->fresh()->strategy_generation_started_at);
        $this->assertNoAdvertisingActivity();
    }

    private function assertNoAdvertisingActivity(): void
    {
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }
}
