<?php

namespace Tests\Feature;

use App\Jobs\CrawlSitemap;
use App\Jobs\ExtractBrandGuidelines;
use App\Jobs\ProvisionGoogleAdsAccount;
use App\Jobs\ScrapeCustomerWebsite;
use App\Jobs\SendGoogleAdsLinkInvitation;
use App\Jobs\SetupConversionTracking;
use App\Models\Customer;
use App\Models\SpectraConversionEvent;
use App\Models\User;
use App\Notifications\VerifyEmailAddress;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\LegacyTestCase;

class AgentOnboardingRegressionTest extends LegacyTestCase
{
    use DatabaseTransactions;

    // A public IP literal exercises SafePublicUrl without a real DNS lookup.
    private const WEBSITE = 'https://1.1.1.1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Http::fake();
        Mail::fake();
        Notification::fake();
        Queue::fake();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_verified_signup_reaches_quick_start_before_starting_advertising_work(bool $enabled): void
    {
        // The invitation-only portal replaces public signup on SiteToSpend.
        // Advertising registration remains available on the vertical domain.
        config(['tenants.override' => $enabled ? 'realpropertyads.com' : 'sitetospend.com']);
        config(['agent_work.enabled' => $enabled, 'services.cloudflare.turnstile_site_key' => null]);

        $this->post(route('register'), [
            'name' => 'Business Owner',
            'email' => 'quick-start-owner@example.test',
            'password' => 'Long-enough-password-1!',
            'password_confirmation' => 'Long-enough-password-1!',
            'demo_url' => self::WEBSITE,
        ])->assertRedirect(route('verification.notice'));

        $user = User::where('email', 'quick-start-owner@example.test')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertDatabaseHas(SpectraConversionEvent::class, ['user_id' => $user->id, 'event' => 'signup']);

        $verification = Notification::sent($user, VerifyEmailAddress::class)->sole();
        $this->get($verification->toMail($user)->actionUrl)->assertRedirect(route('quick-start'));
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->get(route('quick-start'))->assertInertia(fn (Assert $page) => $page
            ->component('QuickStart')
            ->where('demoUrl', self::WEBSITE));

        $this->assertFalse($user->customers()->exists());
        Queue::assertNotPushed(CrawlSitemap::class);
        Queue::assertNotPushed(ScrapeCustomerWebsite::class);
        Queue::assertNotPushed(SetupConversionTracking::class);

        $this->post(route('quick-start.process'), [
            'website_url' => self::WEBSITE,
            'timezone' => 'Australia/Sydney',
        ])->assertRedirect(route('quick-start.scanning'));

        $customer = $user->customers()->get()->sole();
        $this->assertSame('owner', $customer->pivot->role);
        $this->assertSame('managed', $customer->service_type);
        $this->assertSame('AUD', $customer->currency_code);
        $this->get(route('quick-start.scanning'))
            ->assertSessionHas('active_customer_id', $customer->id)
            ->assertInertia(fn (Assert $page) => $page
                ->component('QuickStart/Scanning')
                ->where('auth.user.active_customer.id', $customer->id)
                ->where('website', self::WEBSITE)
                ->where('setupOnly', false));

        $this->assertAdvertisingScanStarted($customer, $user);
        Queue::assertNotPushed(SendGoogleAdsLinkInvitation::class);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_manual_advertising_workspace_selects_the_business_and_links_its_existing_account(bool $enabled): void
    {
        // The invitation-only portal replaces public signup on SiteToSpend.
        // Advertising registration remains available on the vertical domain.
        config(['tenants.override' => $enabled ? 'realpropertyads.com' : 'sitetospend.com']);
        config(['agent_work.enabled' => $enabled]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('customers.store'), [
            'name' => 'Sydney Dental',
            'website' => self::WEBSITE,
            'country' => 'AU',
            'timezone' => 'Australia/Sydney',
            'google_ads_customer_id' => '123-456-7890',
        ])->assertRedirect(route('dashboard'));

        $customer = $user->customers()->get()->sole();
        $response->assertSessionHas('active_customer_id', $customer->id);
        $this->assertSame('owner', $customer->pivot->role);
        $this->assertSame('1234567890', $customer->google_ads_customer_id);
        $this->assertAdvertisingScanStarted($customer, $user);
        Queue::assertPushed(SendGoogleAdsLinkInvitation::class, 1);
    }

    private function assertAdvertisingScanStarted(Customer $customer, User $user): void
    {
        Queue::assertPushed(CrawlSitemap::class, 1);
        Queue::assertPushed(CrawlSitemap::class, fn (CrawlSitemap $job) => $job->customerId === $customer->id
            && $job->user->is($user) && $job->sitemapUrl === self::WEBSITE.'/sitemap.xml');
        Queue::assertPushed(ScrapeCustomerWebsite::class, 1);
        Queue::assertPushed(SetupConversionTracking::class, 1);
        Queue::assertNotPushed(ExtractBrandGuidelines::class);
        Queue::assertNotPushed(ProvisionGoogleAdsAccount::class);
    }
}
