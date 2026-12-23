<?php

namespace Tests\Feature;

use App\Jobs\RetryBillingCampaignPauses;
use App\Mail\AdSpendCampaignsPaused;
use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Notification;
use App\Models\Strategy;
use App\Models\User;
use App\Services\AdSpendBillingService;
use App\Services\Billing\BillingCampaignRecovery;
use App\Services\GoogleAds\CommonServices\GetCampaignStatus;
use App\Services\GoogleAds\CommonServices\UpdateCampaignStatus;
use Google\Ads\GoogleAds\V26\Enums\CampaignStatusEnum\CampaignStatus as GoogleStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\LegacyTestCase;

class BillingPauseReceiptTest extends LegacyTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Exceptions::fake();
        config(['services.facebook.system_user_token' => 'test-system-token']);
    }

    public function test_only_the_campaigns_billing_stopped_are_restarted_including_secondary_google_ids(): void
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => '123-456-7890']);
        $ownerPaused = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'paused', 'platform_status' => 'PAUSED',
            'google_ads_campaign_id' => '300',
        ]);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'active', 'platform_status' => 'ENABLED',
            'google_ads_campaign_id' => '100',
        ]);
        foreach (['100', '200'] as $id) {
            Strategy::factory()->create([
                'campaign_id' => $campaign->id, 'platform' => 'Google Ads',
                'google_ads_campaign_id' => $id, 'deployment_status' => 'active',
            ]);
        }

        $states = [];
        $writer = $this->createMock(UpdateCampaignStatus::class);
        $writer->expects($this->exactly(2))->method('pause')
            ->willReturnCallback(function ($account, $id) use (&$states) {
                $states[$id] = GoogleStatus::PAUSED;

                return ['success' => true];
            });
        $writer->expects($this->exactly(2))->method('enable')
            ->willReturnCallback(function ($account, $id) use (&$states) {
                $this->assertSame(GoogleStatus::PAUSED, $states[$id]);
                $states[$id] = GoogleStatus::ENABLED;

                return ['success' => true];
            });
        $reader = $this->createMock(GetCampaignStatus::class);
        $reader->method('__invoke')->willReturnCallback(function ($account, $id) use (&$states) {
            return ['status' => $states[$id] ?? GoogleStatus::ENABLED];
        });
        $this->app->bind(UpdateCampaignStatus::class, fn () => $writer);
        $this->app->bind(GetCampaignStatus::class, fn () => $reader);
        $service = app(BillingCampaignRecovery::class);
        $this->assertSame(['paused' => 1, 'failed' => 0], $service->pauseAll($customer));
        $this->assertSame('verified', $campaign->fresh()->billing_pause_receipt['state']);
        $this->assertSame(['resumed' => 1, 'failed' => 0, 'skipped' => 0], $service->resumeAll($customer));
        $this->assertSame([
            'customers/1234567890/campaigns/100' => GoogleStatus::ENABLED,
            'customers/1234567890/campaigns/200' => GoogleStatus::ENABLED,
        ], $states);
        $this->assertSame('paused', $ownerPaused->fresh()->status->value);
        $this->assertSame('active', $campaign->fresh()->status->value);
        $this->assertNull($campaign->fresh()->billing_pause_receipt);
        $this->assertSame(0, $service->resumeAll($customer)['resumed']);
    }

    public function test_a_failed_stop_is_retried_without_claiming_all_ads_stopped(): void
    {
        Mail::fake();
        $customer = Customer::factory()->create(['facebook_ads_account_id' => 'act_123']);
        $owner = User::factory()->create();
        $customer->users()->attach($owner->id, ['role' => 'owner']);
        $credit = AdSpendCredit::factory()->create(['customer_id' => $customer->id, 'failed_charge_count' => 2]);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'active', 'platform_status' => 'ENABLED',
            'facebook_ads_campaign_id' => '456',
        ]);
        Http::fake(['graph.facebook.com/*/456*' => Http::sequence()
            ->push(['id' => '456', 'account_id' => '123', 'status' => 'ACTIVE'])
            ->push(['success' => false])
            ->push(['success' => true])
            ->push(['id' => '456', 'account_id' => '123', 'status' => 'PAUSED'])]);

        $billing = app(AdSpendBillingService::class);
        (new \ReflectionMethod($billing, 'handlePaymentFailure'))->invoke($billing, $customer, $credit, 'Declined');
        $this->assertSame('active', $campaign->fresh()->status->value);
        $this->assertSame('pending', $campaign->fresh()->billing_pause_receipt['state']);
        Queue::assertPushed(RetryBillingCampaignPauses::class, fn ($job) => $job->customerId === $customer->id);
        Mail::assertQueued(AdSpendCampaignsPaused::class, fn ($mail) => $mail->summary['failed'] === 1
            && str_contains($mail->render(), 'Some ads may still be spending'));
        $this->assertStringContainsString('may still spend', Notification::where('user_id', $owner->id)->sole()->message);

        $job = new RetryBillingCampaignPauses($customer->id);
        $job->handle(app(BillingCampaignRecovery::class));
        $this->assertSame('paused', $campaign->fresh()->status->value);
        $this->assertSame('verified', $campaign->fresh()->billing_pause_receipt['state']);
        $credit->restoreAccount();
        $campaign->applyPlatformStatus('ENABLED');
        $job->handle(app(BillingCampaignRecovery::class));
        Http::assertSentCount(4);
    }

    public function test_an_ad_paused_by_the_owner_on_the_platform_does_not_gain_restart_permission(): void
    {
        $customer = Customer::factory()->create(['facebook_ads_account_id' => 'act_123']);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'active', 'platform_status' => 'ENABLED',
            'facebook_ads_campaign_id' => '456',
        ]);
        $stopped = ['id' => '456', 'account_id' => '123', 'status' => 'PAUSED'];
        Http::fake(['graph.facebook.com/*/456*' => Http::sequence()
            ->push($stopped)->push(['success' => true])->push($stopped)]);
        $service = app(BillingCampaignRecovery::class);
        $this->assertSame(1, $service->pauseAll($customer)['paused']);
        $this->assertSame(1, $service->resumeAll($customer)['skipped']);
        $this->assertSame('paused', $campaign->fresh()->status->value);
        Http::assertSentCount(3);
    }

    public function test_recovery_will_not_enable_a_campaign_id_added_after_billing_paused_it(): void
    {
        $customer = Customer::factory()->create(['facebook_ads_account_id' => 'act_123']);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'paused', 'platform_status' => 'PAUSED',
            'facebook_ads_campaign_id' => '999',
            'billing_pause_receipt' => ['state' => 'verified', 'targets' => [['facebook', '123', '456']]],
        ]);
        Http::fake([]);
        $this->assertSame(1, app(BillingCampaignRecovery::class)->resumeAll($customer)['failed']);
        $this->assertSame('paused', $campaign->fresh()->status->value);
        Http::assertNothingSent();
    }

    public function test_an_accepted_restart_whose_readback_is_still_paused_requires_review(): void
    {
        $customer = Customer::factory()->create(['facebook_ads_account_id' => 'act_123']);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'paused', 'platform_status' => 'PAUSED',
            'facebook_ads_campaign_id' => '456',
            'billing_pause_receipt' => ['state' => 'verified', 'targets' => [['facebook', '123', '456']]],
        ]);
        Http::fake(['graph.facebook.com/*/456*' => Http::sequence()
            ->push(['success' => true])
            ->push(['id' => '456', 'account_id' => '123', 'status' => 'PAUSED'])]);
        $service = app(BillingCampaignRecovery::class);
        $this->assertSame(1, $service->resumeAll($customer)['failed']);
        $this->assertSame('UNKNOWN', $campaign->fresh()->platform_status);
        $this->assertSame(1, $service->resumeAll($customer)['skipped']);
        Http::assertSentCount(2);
    }
}
