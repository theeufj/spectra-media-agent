<?php

namespace Tests\Feature;

use App\Features\AutoHealing;
use App\Jobs\CheckGoogleSearchDelivery;
use App\Jobs\ReviewCampaignFindings;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Models\Role;
use App\Models\Strategy;
use App\Models\User;
use App\Services\GoogleAds\GoogleAdStrengthRepair;
use App\Services\GoogleAds\GoogleExtensionReview;
use App\Services\GoogleAds\GoogleFindingReview;
use App\Services\GoogleAds\GoogleStrengthReview;
use App\Services\Observatory\AgentTrace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Pennant\Feature;
use Tests\LegacyTestCase;

class ReviewCampaignFindingsTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const RESOURCE = 'customers/1234567890/campaigns/91';

    private const AD = 'customers/1234567890/adGroupAds/12~34';

    private Campaign $campaign;

    private Strategy $strategy;

    private AgentTrace $trace;

    private array $ad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        EnabledPlatform::updateOrCreate(['slug' => 'google'], ['name' => 'Google Ads', 'is_enabled' => true]);
        Cache::forget('enabled_platform_slugs');
        $customer = Customer::factory()->create(['is_sandbox' => false, 'service_type' => 'managed', 'google_ads_customer_id' => '1234567890', 'google_ads_link_status' => 'active']);
        Feature::for($customer)->activate(AutoHealing::class);
        $this->campaign = Campaign::factory()->create(['customer_id' => $customer->id, 'google_ads_campaign_id' => self::RESOURCE,
            'status' => 'active', 'platform_status' => 'ENABLED', 'primary_status' => 'ELIGIBLE', 'end_date' => now()->addDays(3),
            'spend_guardrails' => ['automation_limits' => ['max_cpc_bid_micros' => 4400000], 'preserve_approved_search_copy' => true],
            'total_budget' => '153.84', 'daily_budget' => '22.00', 'search_delivery_state' => ['keyword_trial' => ['trial_id' => 'busy']]]);
        $this->ad = ['ad_resource' => self::AD, 'copy_fingerprint' => hash('sha256', 'existing'), 'copy_identity_source' => 'observed',
            'observed_at' => now()->toIso8601String(), 'reason' => 'weak_ad_strength', 'evidence' => ['ad_strength' => 'POOR']];
        $this->strategy = Strategy::factory()->create(['campaign_id' => $this->campaign->id, 'platform' => 'Google Ads (SEM)', 'campaign_type' => 'search',
            'signed_off_at' => now(), 'deployment_status' => 'active', 'google_ads_campaign_id' => '91', 'bidding_strategy' => ['single_landing_page' => true],
            'execution_result' => ['metadata' => ['google_readiness' => ['skip_reason' => GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED,
                'campaign_resource' => self::RESOURCE, 'ad_strength' => ['checked' => true, 'unresolved' => [$this->ad]]]]]]);
        $this->trace = app(AgentTrace::class);
        Queue::fake();
    }

    private function syncQueue(): \Illuminate\Contracts\Queue\Queue
    {
        $queue = new SyncQueue;
        $queue->setContainer($this->app);

        return $queue;
    }

    private function runReview(): string
    {
        $queue = $this->syncQueue();
        $this->trace->scheduled = true;
        $parent = (string) Str::uuid();
        $this->trace->begin('MonitorAgentHealth', ['origin' => 'schedule'], $parent);
        $id = $this->trace->current()['run_id'];
        $this->trace->scheduled = false;
        $queue->push(new ReviewCampaignFindings($this->campaign->id));
        $this->trace->finish($parent);
        $result = DB::table('agent_executions')->where('parent_run_id', $id)->sole();
        $this->assertSame('schedule', $result->origin);
        $this->assertNull($result->actor_id);
        $this->assertNotNull($result->finished_at);

        return $result->run_id;
    }

    public function test_health_scan_dispatches_only_for_a_recent_escalated_copy_lock_and_throttles_followups(): void
    {
        $issue = ['escalate' => true, 'incident' => 'unresolved_runs', 'campaign_id' => $this->campaign->id, 'job' => 'CheckGoogleCampaignReadiness'];
        ReviewCampaignFindings::enqueueFor([$issue]);
        $issue['run_id'] = (string) Str::uuid();
        $this->trace->step('google_readiness', 'needs_review', ['blocked_reason' => GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED], $this->campaign->id);
        ReviewCampaignFindings::enqueueFor([['job' => 'CheckGoogleSearchDelivery'] + $issue, ['escalate' => false] + $issue]);
        ReviewCampaignFindings::enqueueFor([$issue]);
        Queue::assertNothingPushed();
        $issue['run_id'] = DB::table('agent_steps')->where('campaign_id', $this->campaign->id)->where('event', 'google_readiness')->latest('id')->value('run_id');
        ReviewCampaignFindings::enqueueFor([['job' => 'CheckGoogleSearchDelivery'] + $issue, ['escalate' => false] + $issue]);
        Queue::assertNothingPushed();
        ReviewCampaignFindings::enqueueFor([$issue, $issue]);
        Queue::assertPushed(ReviewCampaignFindings::class, 1);
        Queue::assertNotPushed(CheckGoogleSearchDelivery::class);
        $this->trace->begin(ReviewCampaignFindings::class, ['campaign_id' => $this->campaign->id]);
        $this->trace->finish();
        Queue::fake();
        ReviewCampaignFindings::enqueueFor([$issue]);
        $this->travel(7)->hours();
        ReviewCampaignFindings::enqueueFor([$issue]);
        Queue::assertNothingPushed();
    }

    public function test_scheduled_reviews_leave_all_live_settings_and_test_untouched_dedupe_and_link_readback(): void
    {
        $before = $this->campaign->fresh()->getAttributes();
        $signed = $this->strategy->fresh()->getAttributes();
        $extensions = $this->createMock(GoogleExtensionReview::class);
        $this->app->instance(GoogleExtensionReview::class, $extensions);
        $extensions->expects($this->exactly(2))->method('review')->willReturn([
            'status' => 'staged', 'single_page_verified' => true, 'proposed_callouts' => 1, 'reason' => 'single_page_text_assets_for_review',
            'proposal' => ['callouts' => ['Free preview'], 'structured_snippet' => null],
        ]);
        $strength = $this->createMock(GoogleStrengthReview::class);
        $this->app->instance(GoogleStrengthReview::class, $strength);
        $strength->expects($this->once())->method('review')->willReturn([
            'status' => 'staged', 'source' => 'reviewed_draft', 'reason' => 'approved_search_copy_locked',
            'ad_resource' => self::AD, 'copy_fingerprint' => $this->ad['copy_fingerprint'], 'ad_strength' => 'POOR',
            'copy' => ['headlines' => ['Preview an ad'], 'descriptions' => [], 'raw' => 'NEVER_PRIVATE'],
        ]);
        $run = $this->runReview();
        $second = $this->runReview();
        $this->assertSame(2, AgentActivity::where('run_id', $run)->where('status', 'staged')->count());
        $this->assertSame(2, DB::table('agent_steps')->where('run_id', $second)->where('event', 'review_retained')->count());
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run, 'event' => 'sitelink_policy', 'status' => 'verified']);
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run, 'event' => 'strength_review', 'status' => 'needs_review']);
        $this->assertSame($before, $this->campaign->fresh()->getAttributes());
        $this->assertSame($signed, $this->strategy->fresh()->getAttributes());
        Queue::assertNothingPushed();
        $steps = DB::table('agent_steps')->whereIn('run_id', [$run, $second])->get();
        $this->assertEmpty($steps->whereIn('event', ['platform_write', 'write_intent', 'deployment_submission']));
        foreach (['Preview an ad', 'Free preview', 'NEVER_PRIVATE', 'copy_fingerprint'] as $text) {
            $this->assertStringNotContainsString($text, $steps->toJson());
        }
        $this->travel(1)->hour();
        $this->ad['observed_at'] = now()->toIso8601String();
        app(GoogleFindingReview::class)->followUp($this->campaign, $this->strategy, ['ad_strength' => ['checked' => true, 'observations' => [$this->ad]]]);
        $this->assertDatabaseHas('agent_steps', ['event' => 'strength_follow_up', 'evidence->review_run' => $run, 'evidence->reason' => 'original_copy_unchanged', 'evidence->observed' => 'POOR']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $url = route('admin.agent-observatory', ['run' => $run, 'campaign_id' => $this->campaign->id]);
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('Preview an ad')->assertSee('Free preview')->assertDontSee('NEVER_PRIVATE')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('focus.run_id', $run)->where('metrics.writes.recorded', 0));
        $this->get(route('admin.agent-observatory', ['run' => $run, 'campaign_id' => 99999999]))->assertDontSee('Preview an ad');
    }

    public function test_self_healing_clears_only_verified_destination_warning_and_keeps_real_asset_failures_visible(): void
    {
        $extension = $this->createMock(GoogleExtensionReview::class);
        $this->app->instance(GoogleExtensionReview::class, $extension);
        $extension->expects($this->exactly(3))->method('review')->willReturnOnConsecutiveCalls(
            ['status' => 'verified', 'reason' => 'single_page_text_assets_eligible', 'single_page_verified' => true, 'proposal' => []],
            ['status' => 'blocked', 'reason' => 'no_unused_verified_text_assets', 'single_page_verified' => true, 'proposal' => []],
            ['status' => 'blocked', 'reason' => 'single_page_destinations_unverified', 'single_page_verified' => false, 'proposal' => []],
        );
        $this->app->bind(\App\Services\GoogleAds\CommonServices\CreateSitelinkAssets::class, fn () => $this->fail('A restricted campaign cannot enter the sitelink writer'));
        $this->app->bind(\App\Services\GoogleAds\PerformanceMaxServices\HealAssetGroupStrength::class, fn () => $this->fail('No asset group writes'));
        $healing = $this->createStub(\App\Services\Agents\SelfHealingAgent::class);
        $healing->method('heal')->willReturn([]);
        $diagnosis = $this->createStub(\App\Services\Agents\CampaignDiagnosticsAgent::class);
        $diagnosis->method('diagnose')->willReturn([]);
        foreach ([null, 'no_unused_verified_text_assets', 'single_page_destinations_unverified'] as $reason) {
            (new \App\Jobs\RunSelfHealingChecks)->handle(
                $healing, $diagnosis, $this->createStub(\App\Services\Agents\CampaignRemediationAgent::class),
                $this->createStub(\App\Services\Agents\FacebookLearningPhaseAgent::class),
                $this->createStub(\App\Services\Agents\FacebookAdRelevanceDiagnosticsAgent::class),
                $this->createStub(\App\Services\Agents\LinkedInCampaignOptimizationAgent::class)
            );
            $step = DB::table('agent_steps')->where('campaign_id', $this->campaign->id)->where('event', 'self_healing')->latest('id')->first();
            $evidence = json_decode($step->evidence, true);
            $this->assertSame($reason ? 'attention' : 'no_op', $step->status);
            $this->assertSame($reason, $evidence['blocked_reason'] ?? null);
            $this->assertSame($reason ? 1 : 0, $evidence['warnings']);
            $this->assertSame(0, $evidence['actions_taken']);
        }
        Queue::assertNothingPushed();
    }

    public function test_if_destination_check_fails_and_copy_evidence_is_stale_neither_is_cleared_or_queued(): void
    {
        $this->travel(4)->hours();
        $extensions = $this->createMock(GoogleExtensionReview::class);
        $this->app->instance(GoogleExtensionReview::class, $extensions);
        $extensions->expects($this->once())->method('review')->willReturn(['status' => 'blocked', 'reason' => 'destination_unknown', 'proposal' => [], 'single_page_verified' => false]);
        $this->mock(GoogleStrengthReview::class)->shouldNotReceive('review');
        $run = $this->runReview();
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run, 'event' => 'sitelink_policy', 'status' => 'unverified']);
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run, 'event' => 'strength_review', 'status' => 'skipped']);
        $this->assertDatabaseMissing('agent_activities', ['run_id' => $run]);
        Queue::assertNothingPushed();
    }
}
