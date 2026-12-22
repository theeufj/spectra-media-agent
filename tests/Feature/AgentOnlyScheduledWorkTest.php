<?php

namespace Tests\Feature;

use App\Enums\ProductFeature;
use App\Jobs\CheckSearchIndexing;
use App\Jobs\GenerateExecutiveReport;
use App\Jobs\GenerateMonthlyReport;
use App\Jobs\ProcessDailyAdSpendBilling;
use App\Jobs\RecordSiteConversion;
use App\Jobs\RecordSiteGoogleConversion;
use App\Jobs\Scheduled\DispatchCrmConversionSyncs;
use App\Jobs\Scheduled\DispatchKeywordRankingTracking;
use App\Jobs\Scheduled\DispatchSearchIndexingChecks;
use App\Jobs\Scheduled\RecordSevenDayReturnConversions;
use App\Jobs\Scheduled\RetryOfflineConversions;
use App\Jobs\Scheduled\SyncProductFeeds;
use App\Jobs\SyncCrmConversions;
use App\Jobs\SyncProductFeed;
use App\Jobs\TrackKeywordRankings;
use App\Jobs\UploadOfflineConversions;
use App\Models\AdSpendCredit;
use App\Models\CrmIntegration;
use App\Models\Customer;
use App\Models\OfflineConversion;
use App\Models\ProductFeed;
use App\Models\User;
use App\Services\AdSpendBillingService;
use App\Services\Analytics\AccountReadiness;
use App\Services\FeatureUsage\FeatureRecorder;
use App\Services\Reporting\ExecutiveReportService;
use App\Services\Reporting\ReportPdfService;
use App\Services\SEO\IndexingHealthService;
use App\Services\SEO\SearchConsoleService;
use App\Support\WorkStatus;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentOnlyScheduledWorkTest extends TestCase
{
    use DatabaseTransactions;

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_legacy_search_schedules_stay_with_ad_workspaces_even_after_a_rollout_rollback(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        $agent = Customer::factory()->create(['advertising_enabled' => false]);
        $ads = Customer::factory()->create();
        $setup = Customer::factory()->create(['service_type' => 'setup_only']);
        User::factory()->create()->customers()->attach([$agent->id, $ads->id, $setup->id], ['role' => 'owner']);

        (new DispatchSearchIndexingChecks)->handle();
        (new DispatchKeywordRankingTracking)->handle();

        foreach ([CheckSearchIndexing::class, TrackKeywordRankings::class] as $job) {
            Queue::assertNotPushed($job, fn ($queued) => $queued->customerId === $agent->id);
            Queue::assertPushed($job, fn ($queued) => $queued->customerId === $ads->id);
            Queue::assertPushed($job, fn ($queued) => $queued->customerId === $setup->id);
        }
        $this->assertNull(WorkStatus::get($agent->id, 'indexing'));
    }

    public function test_queued_search_workers_recheck_the_workspace_before_calling_providers(): void
    {
        $business = Customer::factory()->create();
        $indexing = new CheckSearchIndexing($business->id, WorkStatus::start($business->id, 'indexing'));
        $rankings = new TrackKeywordRankings($business->id, WorkStatus::start($business->id, 'rankings'));
        $business->forceFill(['advertising_enabled' => false])->save();
        $health = $this->mock(IndexingHealthService::class);
        $health->shouldNotReceive('auditSite');
        $this->mock(SearchConsoleService::class)->shouldNotReceive('isVerified');

        $indexing->handle($health);
        $rankings->handle();

        $this->assertSame('failed', WorkStatus::get($business->id, 'indexing')['status']);
        $this->assertSame('failed', WorkStatus::get($business->id, 'rankings')['status']);
    }

    public function test_an_agent_workspace_does_not_trigger_an_extra_return_conversion_for_an_advertiser(): void
    {
        $owner = User::factory()->create(['gclid' => 'test-click', 'created_at' => now()->subDays(7)->subHour()]);
        $agent = Customer::factory()->create(['advertising_enabled' => false]);
        $ads = Customer::factory()->create();
        $owner->customers()->attach([$agent->id, $ads->id], ['role' => 'owner']);

        Queue::fake();
        FeatureRecorder::record(ProductFeature::cases()[0], 'viewed', $agent->id, $owner->id);
        (new RecordSevenDayReturnConversions)->handle();
        (new RecordSiteConversion($agent, 'campaign_live'))->handle();
        Queue::assertNotPushed(RecordSiteGoogleConversion::class);

        FeatureRecorder::record(ProductFeature::cases()[0], 'viewed', $ads->id, $owner->id);
        (new RecordSevenDayReturnConversions)->handle();
        Queue::assertPushed(RecordSiteGoogleConversion::class, 1);
    }

    public function test_queued_ad_reports_stop_before_generating_files_or_sending_email(): void
    {
        Mail::fake();
        $agent = Customer::factory()->create(['advertising_enabled' => false]);
        User::factory()->create()->customers()->attach($agent->id, ['role' => 'owner']);
        $reports = $this->mock(ExecutiveReportService::class);
        $reports->shouldNotReceive('generate');
        $pdf = $this->mock(ReportPdfService::class);
        $pdf->shouldNotReceive('generate');

        (new GenerateExecutiveReport($agent->id, 'weekly', WorkStatus::start($agent->id, 'report-weekly')))->handle($reports);
        (new GenerateMonthlyReport($agent->id, WorkStatus::start($agent->id, 'report-monthly')))->handle($reports, $pdf);

        $this->assertSame('failed', WorkStatus::get($agent->id, 'report-weekly')['status']);
        $this->assertSame('failed', WorkStatus::get($agent->id, 'report-monthly')['status']);
        Mail::assertNothingOutgoing();
    }

    public function test_stale_integrations_cannot_trigger_ad_imports_or_uploads(): void
    {
        $agent = Customer::factory()->create(['advertising_enabled' => false]);
        $crm = CrmIntegration::create(['customer_id' => $agent->id, 'provider' => 'test', 'status' => 'connected']);
        $feed = ProductFeed::factory()->for($agent)->create(['source_type' => 'manual', 'sync_frequency' => 'hourly']);
        $conversion = OfflineConversion::create([
            'customer_id' => $agent->id, 'conversion_name' => 'Enquiry', 'conversion_time' => now(),
            'upload_status' => 'pending', 'upload_attempts' => 0, 'gclid' => 'test-click',
        ]);
        Queue::fake();

        (new DispatchCrmConversionSyncs)->handle();
        (new SyncProductFeeds)->handle();
        (new RetryOfflineConversions)->handle();
        Queue::assertNotPushed(SyncCrmConversions::class);
        Queue::assertNotPushed(SyncProductFeed::class);
        Queue::assertNotPushed(UploadOfflineConversions::class);

        (new SyncCrmConversions($crm->id))->handle();
        (new SyncProductFeed($feed->id))->handle();
        (new UploadOfflineConversions($agent->id))->handle();
        $this->assertSame('connected', $crm->fresh()->status);
        $this->assertSame('active', $feed->fresh()->status);
        $this->assertSame(0, $conversion->fresh()->upload_attempts);
    }

    public function test_an_old_credit_record_cannot_enter_ad_billing_or_flag_an_agent_business_as_blocked(): void
    {
        $agent = Customer::factory()->create(['advertising_enabled' => false]);
        $ads = Customer::factory()->create();
        User::factory()->create()->customers()->attach([$agent->id, $ads->id], ['role' => 'owner']);
        foreach ([$ads, $agent] as $business) {
            AdSpendCredit::factory()->for($business)->inGracePeriod()->create();
        }
        $billing = $this->mock(AdSpendBillingService::class);
        $billing->shouldReceive('processBillingForDate')->andReturn(['success' => true, 'actual_spend' => 0]);

        (new ProcessDailyAdSpendBilling)->handle($billing);

        $this->assertDatabaseHas('ad_spend_billing_runs', ['customer_id' => $ads->id, 'status' => 'completed']);
        $this->assertDatabaseMissing('ad_spend_billing_runs', ['customer_id' => $agent->id]);
        $accounts = array_column(app(AccountReadiness::class)->report()['accounts'], 'id');
        $this->assertContains($ads->id, $accounts);
        $this->assertNotContains($agent->id, $accounts);
    }
}
