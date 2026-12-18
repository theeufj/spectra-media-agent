<?php

namespace Tests\Feature;

use App\Jobs\VerifyGtmInstallation;
use App\Models\AgentActivity;
use App\Models\AgentRun;
use App\Models\Customer;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\CriticalAgentAlert;
use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\Crawling\WebsiteRenderer;
use App\Services\GTM\GTMContainerService;
use App\Services\SignupFunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TrackingVerificationObservabilityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Notification::fake();
        $this->app->instance(PublicWebsiteFetcher::class, new class extends PublicWebsiteFetcher
        {
            protected function addresses(string $url): array
            {
                return ['93.184.216.34'];
            }
        });
    }

    private function ownSite(array $overrides = []): Customer
    {
        config(['conversions.google_ads_customer_id' => '1234567890']);
        Setting::set('conversion_resource_name.signup_import', 'customers/1234567890/conversionActions/22');
        $this->mock(WebsiteRenderer::class)->shouldNotReceive('html');

        return Customer::factory()->create($overrides + [
            'website' => 'https://sitetospend.com/',
            'is_sandbox' => false, 'google_ads_customer_id' => '1234567890',
            'gtm_container_id' => 'GTM-ASSIGNED', 'gtm_installed' => false, 'gtm_last_verified' => null,
            'gtm_config' => ['provisioned_at' => now()->subDays(4)->toIso8601String()],
        ]);
    }

    public function test_wrong_container_is_visible_and_escalated_without_calling_server_delivery_broken(): void
    {
        $customer = $this->ownSite();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        Http::fake(['sitetospend.com/*' => Http::response(<<<'HTML'
            <script src="https://www.googletagmanager.com/gtag/js?id=AW-123"></script>
            <iframe src="https://www.googletagmanager.com/ns.html?id=GTM-OTHER"></iframe>
            <iframe src="https://www.googletagmanager.com/ns.html?id=GTM-SECOND"></iframe>
            HTML)]);

        (new VerifyGtmInstallation)->handle(app(GTMContainerService::class));

        $run = AgentRun::whereJob('VerifyGtmInstallation')->latest('id')->firstOrFail();
        $this->assertSame('attention', $run->status);
        $this->assertSame(0, $run->actions_taken);
        $this->assertSame(1, $run->warnings);
        $evidence = AgentActivity::whereCustomerId($customer->id)->whereAction('gtm_snippet_missing')->sole();
        $this->assertSame($run->getAttribute('run_id'), $evidence->getAttribute('run_id'));
        $this->assertSame('attention', $evidence->status);
        $this->assertSame('container_mismatch', $evidence->details['reason']);
        $this->assertSame(2, $evidence->details['count']);
        $this->assertSame(['direct_google_tag_detected', 'signup_import_configured'], $evidence->details['source']);
        $this->assertSame('GTM-ASSIGNED', $customer->refresh()->gtm_container_id);
        $this->assertFalse($customer->gtm_installed);
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $probe = Request::create($request->url(), 'GET');
            $probe->headers->replace($request->headers());

            return $request->hasHeader('Purpose', 'prefetch') && ! app(SignupFunnel::class)->isPageNavigation($probe);
        });
        Notification::assertSentTo($admin, CriticalAgentAlert::class, fn ($notice) => $notice->alertType === 'gtm_not_installed'
            && str_contains($notice->message, 'separate signup import'));

        // The account becoming due for an extra scan must not duplicate the alert.
        $customer->update(['gtm_last_verified' => null]);
        (new VerifyGtmInstallation)->handle(app(GTMContainerService::class));
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_recent_installation_is_not_chased_and_another_accounts_mapping_is_ignored(): void
    {
        $customer = $this->ownSite(['google_ads_customer_id' => '9876543210',
            'gtm_config' => ['provisioned_at' => now()->subDays(2)->toIso8601String()]]);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        Http::fake(['sitetospend.com/*' => Http::response('<iframe src="https://www.googletagmanager.com/ns.html?id=GTM-OTHER"></iframe>')]);

        (new VerifyGtmInstallation)->handle(app(GTMContainerService::class));
        $evidence = AgentActivity::whereCustomerId($customer->id)->whereAction('gtm_snippet_missing')->sole();
        $this->assertSame([], $evidence->details['source']);
        Notification::assertNothingSent();

        $this->travel(3)->days();
        (new VerifyGtmInstallation)->handle(app(GTMContainerService::class));
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_suppressed_or_unrecognisable_markup_is_inconclusive_and_preserves_previous_state(): void
    {
        $customer = $this->ownSite(['gtm_installed' => true, 'gtm_last_verified' => now()->subDays(12)]);
        Http::fake(['sitetospend.com/*' => Http::response('<html><body>Verification required</body></html>')]);

        (new VerifyGtmInstallation)->handle(app(GTMContainerService::class));

        $this->assertTrue($customer->refresh()->gtm_installed);
        $this->assertSame(now()->subDays(12)->timestamp, $customer->gtm_last_verified->timestamp);
        $this->assertDatabaseHas('agent_activities', ['customer_id' => $customer->id, 'action' => 'gtm_check_unavailable', 'status' => 'failed']);
        $this->assertDatabaseMissing('agent_activities', ['customer_id' => $customer->id, 'action' => 'gtm_snippet_missing']);
        Notification::assertNothingSent();
    }
}
