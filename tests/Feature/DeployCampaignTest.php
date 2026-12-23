<?php

namespace Tests\Feature;

use App\Jobs\DeployCampaign;
use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\User;
use App\Notifications\DeploymentCompleted;
use App\Notifications\DeploymentFailed;
use App\Services\AdSpendBillingService;
use App\Services\Campaigns\CampaignMarketResearchWorkflow;
use App\Services\Deployment\GoogleAdsDeploymentStrategy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\LegacyTestCase;

class DeployCampaignTest extends LegacyTestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected Customer $customer;

    protected Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        // Without a google_ads_customer_id, DeployCampaign tries to provision a
        // sub-account under the MCC — a real gRPC call to the Google Ads API that
        // Http::preventStrayRequests() cannot intercept. It fails with
        // CREATION_DENIED_INELIGIBLE_MCC and the deploy never reaches success.
        // These tests are about the deployment flow, not account provisioning.
        $this->customer = Customer::factory()->create([
            'google_ads_customer_id' => '1234567890',
            'facebook_ads_account_id' => 'act_1234567890',
            'facebook_pixel_id' => '9876543210',
        ]);
        $this->user->customers()->attach($this->customer->id, ['role' => 'owner']);
        $this->campaign = Campaign::factory()->create(['customer_id' => $this->customer->id]);
    }

    public function test_deployment_fails_without_customer(): void
    {
        $campaign = Campaign::factory()->make(['customer_id' => null]);

        $job = new DeployCampaign($campaign);

        $billingService = $this->app->make(AdSpendBillingService::class);

        // Should return early without throwing since there's no customer
        $job->handle($billingService);

        // No crash is the assertion — the job handles missing customer gracefully
        $this->assertTrue(true);
    }

    public function test_deployment_fails_when_payment_issue(): void
    {
        $this->user->forceFill(['subscription_status' => 'active'])->save();
        Setting::set('managed_billing_enabled', true, 'boolean');
        $credit = AdSpendCredit::factory()->paused()->create([
            'customer_id' => $this->customer->id,
        ]);

        Strategy::factory()->create(['campaign_id' => $this->campaign->id, 'platform' => 'Google Ads',
            'campaign_type' => 'search', 'signed_off_at' => now()]);
        // The campaign has passed proposal approval; this regression begins
        // at the next boundary, where an unpaid credit account still refuses.
        $workflow = $this->createMock(CampaignMarketResearchWorkflow::class);
        $workflow->expects($this->once())->method('assertApproved');
        $this->app->instance(CampaignMarketResearchWorkflow::class, $workflow);

        $job = new DeployCampaign($this->campaign);
        $billingService = $this->app->make(AdSpendBillingService::class);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Cannot deploy campaign: Payment issue');

        $job->handle($billingService);
    }

    private function deployWithPlatformResult(bool $success): void
    {
        Notification::fake();
        Setting::set('managed_billing_enabled', true, 'boolean');
        $this->user->forceFill(['subscription_status' => 'active'])->save();
        $this->campaign->update(['daily_budget' => 20, 'approved_daily_budget' => 20, 'budget_confirmed_at' => now()]);
        AdSpendCredit::factory()->for($this->customer)->create();
        Strategy::factory()->for($this->campaign)->create([
            'platform' => 'Google Ads', 'campaign_type' => 'display', 'signed_off_at' => now(), 'daily_budget' => 20,
        ]);

        $workflow = $this->createMock(CampaignMarketResearchWorkflow::class);
        $workflow->expects($this->exactly(2))->method('assertApproved');
        $this->app->instance(CampaignMarketResearchWorkflow::class, $workflow);

        // Exercise both the job and deployment service. Fake only the strategy
        // that would otherwise initialise a Google SDK client.
        $platform = $this->createMock(GoogleAdsDeploymentStrategy::class);
        $platform->expects($this->once())->method('deploy')->willReturnCallback(
            function (Campaign $campaign, Strategy $strategy) use ($success) {
                $this->assertTrue($campaign->is($this->campaign));
                if ($success) {
                    $strategy->update([
                        'deployment_status' => 'verified', 'deployed_at' => now(),
                        'execution_result' => ['metadata' => ['display_initial_bidding' => [
                            'verified_platform_status' => 'PAUSED', 'activation_ready' => false,
                        ]]],
                    ]);
                }

                return $success;
            }
        );
        $this->app->bind(GoogleAdsDeploymentStrategy::class, fn () => $platform);
        (new DeployCampaign($this->campaign, useAgents: false))->handle(app(AdSpendBillingService::class));
    }

    public function test_deployment_notifies_users_on_complete_failure(): void
    {
        $this->deployWithPlatformResult(false);
        Notification::assertSentTo($this->user, DeploymentFailed::class);
        Notification::assertNotSentTo($this->user, DeploymentCompleted::class);
    }

    public function test_deployment_notifies_users_on_success_after_settlement(): void
    {
        $this->deployWithPlatformResult(true);
        Notification::assertSentTo($this->user, DeploymentCompleted::class, function (DeploymentCompleted $notice) {
            $this->assertSame('paused', $this->campaign->fresh()->status->value);
            $this->assertStringContainsString('paused', $notice->toArray($this->user)['message']);
            $this->assertStringNotContainsString('live', $notice->toMail($this->user)->subject);

            return true;
        });
        Notification::assertNotSentTo($this->user, DeploymentFailed::class);
    }
}
