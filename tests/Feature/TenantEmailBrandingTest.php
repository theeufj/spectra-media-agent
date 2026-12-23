<?php

namespace Tests\Feature;

use App\Mail\FirstCampaignReady;
use App\Mail\WelcomeEmail;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\User;
use App\Models\VideoCollateral;
use App\Notifications\DeploymentCompleted;
use App\Services\VideoGeneration\VideoPostCompletion;
use App\Support\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\SentMessage;
use Tests\LegacyTestCase;

/**
 * Lifecycle email must speak the skin the customer signed up under. Every
 * mailable resolves its tenant from the models it carries (AppMailable),
 * notifications via the TenantAware trait — a realpropertyads customer gets
 * Real Property Ads branding and realpropertyads.com links, not Site to
 * Spend. Also pins the per-video email flood fix: VideosGenerated only
 * sends once nothing is left pending.
 */
class TenantEmailBrandingTest extends LegacyTestCase
{
    use DatabaseTransactions;

    public function test_enabled_tenant_sender_reaches_the_transport_for_account_and_lifecycle_mail(): void
    {
        $this->configureSenders(true);
        $user = User::factory()->create(['tenant_key' => 'realpropertyads']);
        $customer = Customer::factory()->create(['tenant_key' => 'realpropertyads']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);

        $user->sendEmailVerificationNotification();
        $user->sendPasswordResetNotification('test-reset-token');
        Mail::to($user->email)->sendNow((new WelcomeEmail($user->name))->withTenant($user->tenant_key));
        Mail::to($user->email)->sendNow(new FirstCampaignReady($campaign, $user->name));
        $user->notifyNow(new DeploymentCompleted($campaign, successCount: 1, failureCount: 0), ['mail']);

        $this->assertSame(array_fill(0, 5, ['hello@realpropertyads.com', 'Real Property Ads']), $this->deliveredSenders());
    }

    public function test_disabled_and_default_tenants_keep_the_global_sender_and_explicit_senders_win(): void
    {
        $this->configureSenders(false);
        $user = User::factory()->create(['tenant_key' => 'realpropertyads']);
        $user->sendEmailVerificationNotification();

        $this->configureSenders(true);
        User::factory()->create(['tenant_key' => 'sitetospend'])->sendPasswordResetNotification('test-reset-token');
        Mail::to($user->email)->sendNow((new WelcomeEmail($user->name))
            ->withTenant($user->tenant_key)
            ->from('founder@example.com', 'Founder'));

        $this->assertSame([
            ['hello@sitetospend.com', 'Site to Spend'],
            ['hello@sitetospend.com', 'Site to Spend'],
            ['founder@example.com', 'Founder'],
        ], $this->deliveredSenders());
    }

    public function test_mailable_for_a_tenant_customer_renders_tenant_brand_and_links(): void
    {
        $customer = Customer::factory()->create(['tenant_key' => 'realpropertyads']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);

        $html = (new FirstCampaignReady($campaign->fresh('customer'), 'Josh'))->render();

        $this->assertStringContainsString('Real Property Ads', $html);
        $this->assertStringContainsString('https://realpropertyads.com/campaigns/'.$campaign->id.'/strategies', $html);
        $this->assertStringNotContainsString('sitetospend.com/campaigns', $html);
    }

    public function test_mailable_for_a_default_customer_keeps_default_brand(): void
    {
        $customer = Customer::factory()->create(['tenant_key' => null]);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);

        $html = (new FirstCampaignReady($campaign->fresh('customer'), 'Josh'))->render();

        $this->assertStringContainsString('Site to Spend', $html);
        $this->assertStringNotContainsString('realpropertyads.com', $html);
    }

    public function test_notification_links_and_salutation_follow_the_tenant(): void
    {
        $customer = Customer::factory()->create(['tenant_key' => 'realpropertyads']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);
        $user = User::factory()->create();

        $mail = (new DeploymentCompleted($campaign->fresh('customer'), successCount: 1, failureCount: 0, strategies: []))
            ->toMail($user);

        $this->assertSame('https://realpropertyads.com'.route('campaigns.deployment-status', $campaign, false), $mail->actionUrl);
        $this->assertStringContainsString('Real Property Ads Team', $mail->salutation);
    }

    public function test_notification_mail_renders_through_the_branded_layout(): void
    {
        // Notification emails used to render through Laravel's stock grey
        // template — customers read that as a misconfigured system email.
        $customer = Customer::factory()->create(['tenant_key' => 'realpropertyads']);
        $user = User::factory()->create();

        $html = (new \App\Notifications\SiteScanCompleted($customer, 12))->toMail($user)->render();

        $this->assertStringContainsString('Real Property Ads', $html);
        $this->assertStringContainsString('#1B3C6B', $html); // the skin's own palette, not the stock template
        $this->assertStringContainsString('https://realpropertyads.com/brand-guidelines', $html);
    }

    public function test_notification_lines_render_markdown_not_literal_asterisks(): void
    {
        // The notification strings were written for the stock CommonMark
        // template; the branded view must keep rendering **bold** as bold.
        $customer = Customer::factory()->create();
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'name' => 'Spring Launch']);
        $user = User::factory()->create();

        $html = (new DeploymentCompleted($campaign->fresh('customer'), successCount: 1, failureCount: 0, strategies: [['platform' => 'Google Ads', 'daily_budget' => 40]]))
            ->toMail($user)->render();

        $this->assertStringNotContainsString('**', $html);
        $this->assertStringContainsString('<strong>', $html);
    }

    public function test_failure_notifications_keep_their_error_styling(): void
    {
        $customer = Customer::factory()->create();
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);
        $user = User::factory()->create();

        $html = (new \App\Notifications\DeploymentFailed($campaign->fresh('customer'), 'quota exceeded'))
            ->toMail($user)->render();

        $this->assertStringContainsString('#dc2626', $html); // red button, not the success gradient
    }

    public function test_maintenance_summary_wears_the_tenant_skin(): void
    {
        // The one customer-facing notification the original branding sweep
        // missed — it hardcoded '— Site to Spend' for every tenant.
        $customer = Customer::factory()->create(['tenant_key' => 'realpropertyads']);
        $user = User::factory()->create();

        $html = (new \App\Notifications\MaintenanceSummaryNotification(
            $customer,
            ['My Campaign' => ['total_changes' => 2, 'healed' => 1, 'keywords_added' => 1]],
            1,
        ))->toMail($user)->render();

        $this->assertStringContainsString('Real Property Ads Team', $html);
        $this->assertStringNotContainsString('— Site to Spend', $html);
    }

    public function test_tenant_url_helper_defaults_to_app_url(): void
    {
        $this->assertSame(url('/dashboard'), Tenant::url(null, '/dashboard'));
        $this->assertSame('https://realpropertyads.com/dashboard', Tenant::url('realpropertyads', '/dashboard'));
    }

    public function test_video_email_waits_for_the_whole_batch(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = Customer::factory()->create();
        $user = User::factory()->create();
        $customer->users()->attach($user->id, ['role' => 'owner']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);

        $done = VideoCollateral::create([
            'campaign_id' => $campaign->id, 'platform' => 'Facebook Ads',
            'status' => 'completed', 's3_path' => 'x.mp4', 'is_active' => true,
        ]);
        $pending = VideoCollateral::create([
            'campaign_id' => $campaign->id, 'platform' => 'Facebook Ads',
            'status' => 'generating', 'is_active' => true,
        ]);

        (new VideoPostCompletion)($done);
        Mail::assertNothingSent();

        $pending->update(['status' => 'completed']);
        (new VideoPostCompletion)($pending->fresh());
        Mail::assertSent(\App\Mail\VideosGenerated::class, 1);
    }

    private function configureSenders(bool $enableTenantSender): void
    {
        $tenants = config('tenants');
        $tenants['realpropertyads.com']['mail_from_enabled'] = $enableTenantSender;

        config([
            'mail.default' => 'array',
            'mail.from' => ['address' => 'hello@sitetospend.com', 'name' => 'Site to Spend'],
            'tenants' => $tenants,
        ]);
    }

    private function deliveredSenders(): array
    {
        $transport = Mail::getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return $transport->messages()->map(function (SentMessage $message) {
            $sender = $message->getEnvelope()->getSender();

            return [$sender->getAddress(), $sender->getName()];
        })->all();
    }
}
