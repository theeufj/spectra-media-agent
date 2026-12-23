<?php

namespace Tests\Feature;

use App\Features\AutoHealing;
use App\Jobs\CheckGoogleCampaignReadiness;
use App\Jobs\Scheduled\DispatchGoogleCampaignReadinessChecks;
use App\Models\AdSpendCredit;
use App\Models\AgentActivity;
use App\Models\AgentRun;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Models\Role;
use App\Models\Setting;
use App\Models\Strategy;
use App\Models\User;
use App\Notifications\CriticalAgentAlert;
use App\Services\Agents\QualityScoreImprovementAgent;
use App\Services\Deployment\DeploymentVerifier;
use App\Services\GoogleAds\ReconcileCampaignConversionGoals;
use App\Services\GoogleAds\ReconcileSearchAudienceObservation;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\LegacyTestCase;

class GoogleCampaignReadinessTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private int $customerSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Notification::fake();
        Cache::forget('enabled_platform_slugs');
        EnabledPlatform::updateOrCreate(['slug' => 'google'], ['name' => 'Google Ads', 'is_enabled' => true]);
        Setting::set('managed_billing_enabled', true, 'boolean');
        $audience = $this->createMock(ReconcileSearchAudienceObservation::class);
        $observed = ['status' => 'ready', 'ready' => true, 'applicable' => true,
            'actions' => [], 'issues' => [], 'ad_groups' => []];
        $audience->method('inspect')->willReturn($observed);
        $audience->method('reconcile')->willReturn($observed);
        $this->app->bind(ReconcileSearchAudienceObservation::class, fn () => $audience);
    }

    private function workspace(array $campaignAttributes = [], array $customerAttributes = [], array $strategyAttributes = []): array
    {
        $account = (string) (1234567890 + $this->customerSequence++);
        $resource = 'customers/'.$account.'/campaigns/61';
        $customer = Customer::factory()->create(array_merge(['website' => null, 'service_type' => 'managed', 'google_ads_customer_id' => $account, 'google_ads_link_status' => null], $customerAttributes));
        Feature::for($customer)->activate(AutoHealing::class);
        AdSpendCredit::factory()->create(['customer_id' => $customer->id]);
        $campaign = Campaign::factory()->create(array_merge(['customer_id' => $customer->id, 'status' => 'active', 'platform_status' => 'ENABLED', 'primary_status' => 'NOT_ELIGIBLE', 'google_ads_campaign_id' => $resource, 'daily_budget' => 50, 'end_date' => now()->addMonth()], $campaignAttributes));
        $strategy = Strategy::factory()->create(array_merge(['campaign_id' => $campaign->id, 'platform' => 'Google Ads (SEM)', 'campaign_type' => 'search', 'signed_off_at' => now(), 'deployment_status' => 'verified', 'google_ads_campaign_id' => '61', 'conversion_goals' => ['primary_goal' => 'Sign-up'], 'execution_result' => ['platform_ids' => ['campaign' => $resource], 'metadata' => ['search_campaign_baseline' => ['approved_budget' => 50], 'conversion_goal_readiness' => ['old' => true]]]], $strategyAttributes));

        return [$campaign, $customer, $strategy];
    }

    private function goals(array $overrides = []): array
    {
        return array_merge(['status' => 'ready', 'ready' => true, 'intent' => ['category' => 'SIGNUP'], 'actions' => [], 'issues' => [], 'repairable' => false], $overrides);
    }

    private function strength(array $overrides = []): array
    {
        return array_merge(['checked' => true, 'verified' => true, 'actions' => [], 'errors' => [], 'unresolved' => []], $overrides);
    }

    private function waitingStrength(array $overrides = []): array
    {
        return $this->strength(['verified' => false, 'unresolved' => [array_merge([
            'ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'strength_pending',
            'copy_fingerprint' => 'current-copy', 'evidence' => ['approval_status' => 'APPROVED', 'review_status' => 'REVIEWED', 'ad_strength' => 'PENDING'],
        ], $overrides)]]);
    }

    private function adminRecipient(): User
    {
        $role = Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin']));
        $admin = User::factory()->create();
        $admin->roles()->attach($role);

        return $admin;
    }

    private function services(): array
    {
        $goals = $this->createMock(ReconcileCampaignConversionGoals::class);
        // Explicit constructor parameters in app() require a binding, rather
        // than instance(), to prevent construction of the real Google client.
        $this->app->bind(ReconcileCampaignConversionGoals::class, fn () => $goals);

        return [$goals, $this->createMock(QualityScoreImprovementAgent::class), $this->createMock(DeploymentVerifier::class)];
    }

    private function snapshot(Strategy $strategy): array
    {
        return $strategy->fresh()->execution_result['metadata']['google_readiness'];
    }

    private function expectReportedError(string $message): void
    {
        $handler = $this->createMock(ExceptionHandler::class);
        $handler->expects($this->once())->method('report')->with($this->callback(fn (\Throwable $error) => $error->getMessage() === $message));
        $this->app->instance(ExceptionHandler::class, $handler);
    }

    public function test_dispatcher_includes_paused_and_ineligible_campaigns_and_strategy_only_ids(): void
    {
        [$paused] = $this->workspace(['status' => 'paused', 'platform_status' => 'PAUSED']);
        [$ineligible] = $this->workspace();
        [$strategyOnly] = $this->workspace(['google_ads_campaign_id' => null]);
        $notDeployed = Campaign::factory()->create(['google_ads_campaign_id' => null]);
        [$deleted, $customer] = $this->workspace();
        $customer->delete();

        (new DispatchGoogleCampaignReadinessChecks)->handle();

        Queue::assertPushed(CheckGoogleCampaignReadiness::class, 3);
        foreach ([$paused, $ineligible, $strategyOnly] as $campaign) {
            Queue::assertPushed(CheckGoogleCampaignReadiness::class, fn ($job) => $job->campaignId === $campaign->id);
        }
        Queue::assertNotPushed(CheckGoogleCampaignReadiness::class, fn ($job) => in_array($job->campaignId, [$notDeployed->id, $deleted->id], true));
        $this->assertStringContainsString("DispatchGoogleCampaignReadinessChecks)->name('check-google-campaign-readiness')->hourly()", file_get_contents(base_path('routes/legacy/console.php')));
        Http::assertNothingSent();
    }

    public function test_conversion_failure_cannot_skip_ad_strength_and_metadata_is_preserved(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->with($this->isInstanceOf(Strategy::class), 'customers/1234567890/campaigns/61')->willThrowException(new \RuntimeException('goals offline'));
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength(['actions' => ['repaired headlines']]));
        $this->expectReportedError('goals offline');

        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);

        $state = $this->snapshot($strategy);
        $this->assertSame('unknown', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertTrue($state['ad_strength']['verified']);
        $this->assertSame('conversion_readiness_unavailable', $state['errors'][0]['code']);
        $step = \Illuminate\Support\Facades\DB::table('agent_steps')->where('campaign_id', $campaign->id)
            ->where('event', 'google_readiness')->sole();
        $evidence = json_decode($step->evidence, true);
        $this->assertContains('conversion_readiness_unavailable', $evidence['issue_code']);
        $this->assertSame('ad_strength', $evidence['result'][2]['operation']);
        $this->assertTrue($evidence['result'][2]['verified']);
        $this->assertStringNotContainsString('goals offline', $step->evidence);
        $execution = $strategy->fresh()->execution_result;
        $this->assertSame(['campaign' => 'customers/1234567890/campaigns/61'], $execution['platform_ids']);
        $this->assertSame(['approved_budget' => 50], $execution['metadata']['search_campaign_baseline']);
        $this->assertSame(['old' => true], $execution['metadata']['conversion_goal_readiness']);
        Http::assertNothingSent();
    }

    public function test_inactive_campaign_findings_remain_available_without_routine_readiness_emails(): void
    {
        $this->adminRecipient();
        foreach (['paused', 'draft', 'ended', 'completed', 'pending_admin_deployment'] as $status) {
            [$campaign, , $strategy] = $this->workspace(['status' => $status]);
            [$goals, $strength, $verifier] = $this->services();
            $issue = ['code' => 'conversion_goal_intent_missing', 'message' => 'Choose an explicit supported conversion goal before using conversion bidding.'];
            $goals->expects($this->once())->method('inspect')->willReturn($this->goals(['ready' => false,
                'status' => 'needs_review', 'issues' => [$issue]]));
            $goals->expects($this->never())->method('reconcile');
            $strength->expects($this->never())->method('checkAdStrength');
            // Even a delayed after-activation check cannot override a later pause.
            (new CheckGoogleCampaignReadiness($campaign->id, afterActivation: true))->handle($strength, $verifier);

            $this->assertContains($issue, $this->snapshot($strategy)['issues']);
            $this->assertSame('needs_review', $this->snapshot($strategy)['status']);
            $this->assertSame(0, AgentActivity::where('campaign_id', $campaign->id)->where('action', 'google_readiness_alerted')->count());
        }
        Notification::assertNothingSent();
    }

    public function test_known_remote_pause_suppresses_routine_mail_when_local_status_is_stale_active(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $issue = ['code' => 'conversion_goal_intent_missing', 'message' => 'Select a conversion goal.'];
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals(['ready' => false,
            'status' => 'needs_review', 'issues' => [$issue]]));
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength([
            'checked' => true, 'verified' => false, 'skipped' => 'google_campaign_not_enabled',
            'unresolved' => [['reason' => 'google_campaign_paused']],
        ]));
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);

        $this->assertContains($issue, $this->snapshot($strategy)['issues']);
        $this->assertSame('active', $campaign->fresh()->status->value);
        $this->assertSame('ENABLED', $campaign->fresh()->platform_status);
        Notification::assertNothingSent();
    }

    public function test_pause_during_readiness_checks_prevents_escalation_of_the_completed_goal_observation(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $issue = ['code' => 'missing_goal', 'message' => 'The selected goal needs review.'];
        $goals->expects($this->once())->method('reconcile')->willReturnCallback(function () use ($campaign, $issue): array {
            $campaign->update(['status' => 'paused']);

            return $this->goals(['ready' => false, 'status' => 'needs_review', 'issues' => [$issue]]);
        });
        $strength->expects($this->never())->method('checkAdStrength');
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);

        $this->assertContains($issue, $this->snapshot($strategy)['issues']);
        Notification::assertNothingSent();
    }

    public function test_strength_failure_preserves_completed_goal_work_and_is_reported(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals(['actions' => [['type' => 'set_campaign_custom_goal']]]));
        $strength->expects($this->once())->method('checkAdStrength')->willThrowException(new \RuntimeException('strength offline'));
        $this->expectReportedError('strength offline');

        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);

        $state = $this->snapshot($strategy);
        $this->assertSame('unknown', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertTrue($state['conversion_goals']['ready']);
        $this->assertSame('set_campaign_custom_goal', $state['conversion_goals']['actions'][0]['type']);
        $this->assertSame('ad_strength_unavailable', $state['errors'][0]['code']);
    }

    public function test_mutation_guards_use_read_only_goal_checks_and_preserve_pause_and_budget(): void
    {
        $cases = ['local_pause' => 'campaign_not_active', 'google_pause' => 'google_campaign_paused', 'setup_only' => 'setup_only', 'billing_paused' => 'ad_spend_unfunded', 'suspended' => 'ad_spend_unfunded', 'depleted' => 'ad_spend_unfunded', 'auto_healing_disabled' => 'auto_healing_disabled', 'ended' => 'campaign_ended', 'unsigned' => 'strategy_not_approved'];
        foreach ($cases as $case => $reason) {
            [$campaign, $customer, $strategy] = $this->workspace();
            $job = new CheckGoogleCampaignReadiness($campaign->id);
            match ($case) {
                'local_pause' => $campaign->update(['status' => 'paused']),
                'google_pause' => $campaign->update(['platform_status' => 'PAUSED']),
                'setup_only' => $customer->update(['service_type' => 'setup_only']),
                'billing_paused' => $customer->adSpendCredit()->update(['payment_status' => AdSpendCredit::PAYMENT_PAUSED]),
                'suspended' => $customer->adSpendCredit()->update(['status' => AdSpendCredit::STATUS_SUSPENDED]),
                'depleted' => $customer->adSpendCredit()->update(['current_balance' => 0]),
                'auto_healing_disabled' => Feature::for($customer)->deactivate(AutoHealing::class),
                'ended' => $campaign->update(['end_date' => now()->subDays(2)]),
                'unsigned' => $strategy->update(['signed_off_at' => null]),
            };
            $before = $campaign->fresh();
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->never())->method('reconcile');
            $goals->expects($this->once())->method('inspect')->willReturn($this->goals());
            $strength->expects($this->never())->method('checkAdStrength');
            $verifier->expects($this->never())->method('verify');
            $job->handle($strength, $verifier);
            $state = $this->snapshot($strategy);
            $this->assertFalse($state['mutation_allowed'], $case);
            $this->assertFalse($state['ready'], $case);
            $this->assertSame($reason, $state['skip_reason'], $case);
            $this->assertSame($before->status, $campaign->fresh()->status, $case);
            $this->assertSame($before->platform_status, $campaign->fresh()->platform_status, $case);
            $this->assertEquals(50, $campaign->fresh()->daily_budget, $case);
        }
        Http::assertNothingSent();
    }

    public function test_sandbox_revoked_missing_account_and_disabled_platform_skip_api_calls(): void
    {
        foreach (['sandbox', 'google_management_unavailable', 'missing_google_account', 'google_disabled'] as $reason) {
            [$campaign, $customer, $strategy] = $this->workspace();
            match ($reason) {
                'sandbox' => $customer->update(['is_sandbox' => true]),
                'google_management_unavailable' => $customer->update(['google_ads_link_status' => 'revoked']),
                'missing_google_account' => $customer->update(['google_ads_customer_id' => null]),
                'google_disabled' => EnabledPlatform::where('slug', 'google')->firstOrFail()->update(['is_enabled' => false]),
            };
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->never())->method('reconcile');
            $goals->expects($this->never())->method('inspect');
            $strength->expects($this->never())->method('checkAdStrength');
            (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
            $this->assertSame($reason, $this->snapshot($strategy)['skip_reason']);
            $this->assertSame('skipped', $this->snapshot($strategy)['status']);
        }
        Http::assertNothingSent();
    }

    public function test_self_funded_customer_does_not_need_prepaid_ad_credit(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace([], ['google_ads_link_status' => 'active']);
        $customer->adSpendCredit()->delete();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength());
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $this->assertSame('ready', $this->snapshot($strategy)['status']);
        $this->assertTrue($this->snapshot($strategy)['ready']);
    }

    public function test_eligibility_is_refreshed_between_goal_and_strength_repairs(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturnCallback(function () use ($campaign) {
            $campaign->update(['status' => 'paused']);

            return $this->goals();
        });
        $strength->expects($this->never())->method('checkAdStrength');
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $this->assertFalse($this->snapshot($strategy)['ready']);
        $this->assertSame('campaign_not_active', $this->snapshot($strategy)['skip_reason']);
        $this->assertSame('paused', $campaign->fresh()->status->value);
    }

    public function test_each_google_strategy_checks_its_own_campaign_resource(): void
    {
        [$campaign, $customer, $first] = $this->workspace();
        $second = Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Google Ads (SEM)', 'campaign_type' => 'search', 'google_ads_campaign_id' => '222', 'deployment_status' => 'verified', 'signed_off_at' => now(), 'conversion_goals' => ['primary_goal' => 'Sign-up']]);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'platform' => 'Facebook Ads', 'deployment_status' => 'verified']);
        [$goals, $strength, $verifier] = $this->services();
        $goalTargets = $strengthTargets = [];
        $goals->expects($this->exactly(2))->method('reconcile')->willReturnCallback(function (Strategy $strategy, ?string $resource) use (&$goalTargets) {
            $goalTargets[$strategy->id] = $resource;

            return $this->goals();
        });
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturnCallback(function (Campaign $target) use (&$strengthTargets) {
            $strengthTargets[$target->strategies->sole()->id] = $target->google_ads_campaign_id;

            return $this->strength();
        });
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $expected = [$first->id => 'customers/1234567890/campaigns/61', $second->id => 'customers/1234567890/campaigns/222'];
        $this->assertSame($expected, $goalTargets);
        $this->assertSame($expected, $strengthTargets);
        $this->assertSame('customers/1234567890/campaigns/61', $campaign->fresh()->google_ads_campaign_id);
    }

    public function test_repaired_unverified_deployment_requires_configuration_verification(): void
    {
        foreach ([false, true] as $verified) {
            [$campaign, $customer, $strategy] = $this->workspace([], [], ['deployment_status' => 'deploy_unverified']);
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
            $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength());
            $verifier->expects($this->once())->method('supports')->willReturn(true);
            $verifier->expects($this->once())->method('verify')->willReturn($verified);
            (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
            $this->assertSame($verified ? 'verified' : 'deploy_unverified', $strategy->fresh()->deployment_status);
            $this->assertSame($verified, $this->snapshot($strategy)['ready']);
            $this->assertSame($verified ? 'ready' : 'needs_review', $this->snapshot($strategy)['status']);
        }
    }

    public function test_unresolved_ad_strength_keeps_readiness_unverified_and_alerts_once_per_issue(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        $role = Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin']));
        $admin = User::factory()->create();
        $admin->roles()->attach($role);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturn($this->strength(['verified' => false, 'unresolved' => [['ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'rating_pending', 'rating' => 'PENDING']]]));
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertFalse($state['ready']);
        $this->assertSame('needs_review', $state['status']);
        $this->assertSame('ad_strength_rating_pending', $state['issues'][0]['code']);
        $this->assertSame('customers/1234567890/adGroupAds/1~2', $state['ad_strength']['unresolved'][0]['ad_resource']);
        $this->assertSame(1, AgentActivity::where('campaign_id', $campaign->id)->where('action', 'google_readiness_alerted')->count());
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_copy_failure_is_one_issue_and_cooldown_does_not_send_another_alert(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        $issue = ['code' => 'ad_strength_copy_invalid', 'message' => 'Replacement copy failed validation after three attempts. Current ad copy was not changed.'];
        $row = ['ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'repair_failed',
            'error_code' => $issue['code'], 'error_message' => $issue['message']];
        [$goals, $strength, $verifier] = $this->services();
        $goals->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(3))->method('checkAdStrength')->willReturnOnConsecutiveCalls(
            $this->strength(['verified' => false, 'errors' => [$issue], 'unresolved' => [$row]]),
            $this->strength(['verified' => false, 'unresolved' => [$row]]),
            $this->strength(['verified' => false, 'unresolved' => [[...$row, 'reason' => 'repair_limit_reached']]])
        );
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        for ($i = 0; $i < 3; $i++) {
            $job->handle($strength, $verifier);
            $this->assertSame([$issue], $this->snapshot($strategy)['issues']);
            $this->assertFalse($this->snapshot($strategy)['ready']);
        }
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
        $this->assertSame(50.0, (float) $campaign->fresh()->daily_budget);
        $this->assertSame('active', $campaign->fresh()->status->value);
    }

    public function test_reordered_ad_issues_do_not_repeat_the_alert(): void
    {
        [$campaign] = $this->workspace();
        $admin = $this->adminRecipient();
        $rows = [
            ['ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'policy_disapproved'],
            ['ad_resource' => 'customers/1234567890/adGroupAds/1~3', 'reason' => 'copy_changed'],
        ];
        [$goals, $strength, $verifier] = $this->services();
        $goals->method('reconcile')->willReturn($this->goals());
        $strength->method('checkAdStrength')->willReturnOnConsecutiveCalls(
            $this->strength(['verified' => false, 'unresolved' => $rows]),
            $this->strength(['verified' => false, 'unresolved' => array_reverse($rows)])
        );
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_terminal_ad_alert_is_not_repeated_by_readiness_but_other_ads_and_goals_still_alert(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        $customer->users()->attach($admin);
        $issue = ['code' => 'ad_strength_copy_invalid', 'message' => 'Replacement copy failed validation.'];
        $row = ['ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'repair_failed',
            'error_code' => $issue['code'], 'error_message' => $issue['message']];
        $state = app(\App\Services\GoogleAds\GoogleAdStrengthRepair::class);
        $state->escalate($campaign, $row['ad_resource'], 'Automatic repairs exhausted: '.$issue['message'], $issue['code']);
        [$goals, $strength, $verifier] = $this->services();
        $goals->method('reconcile')->willReturnOnConsecutiveCalls($this->goals(), $this->goals(),
            $this->goals(['ready' => false, 'status' => 'needs_review', 'issues' => [['code' => 'purchase_missing', 'message' => 'Purchase action is missing.']]])
        );
        $strength->method('checkAdStrength')->willReturnOnConsecutiveCalls(
            $this->strength(['verified' => false, 'errors' => [$issue], 'unresolved' => [$row]]),
            $this->strength(['verified' => false, 'unresolved' => [$row, [...$row, 'ad_resource' => 'customers/1234567890/adGroupAds/1~3']]]),
            $this->strength(['verified' => false, 'unresolved' => [$row]])
        );
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
        $this->assertSame([$issue], $this->snapshot($strategy)['issues']);
        $job->handle($strength, $verifier);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 2);
        $job->handle($strength, $verifier);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 3);
        Notification::assertSentTo($admin, CriticalAgentAlert::class, fn ($alert) => $alert->alertType === 'google_campaign_readiness'
            && $alert->details['issues'] === [['code' => 'purchase_missing', 'message' => 'Purchase action is missing.']]
            && str_contains($alert->message, 'Conversion goals') && ! str_contains($alert->message, 'Ad strength'));
    }

    public function test_a_new_read_error_alerts_without_repeating_the_retained_exhausted_copy_issue(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        $resource = 'customers/1234567890/adGroupAds/1~2';
        app(\App\Services\GoogleAds\GoogleAdStrengthRepair::class)->escalate($campaign, $resource, 'Copy repairs exhausted.', 'ad_strength_copy_invalid');
        $copyIssue = ['code' => 'ad_strength_copy_invalid', 'message' => 'Replacement copy failed validation.'];
        $readIssue = ['code' => 'google_read_failed', 'message' => 'Google was unavailable.'];
        [$goals, $strength, $verifier] = $this->services();
        $goals->method('reconcile')->willReturn($this->goals());
        $strength->method('checkAdStrength')->willReturnOnConsecutiveCalls(
            $this->strength(['verified' => false, 'unresolved' => [['ad_resource' => $resource, 'reason' => 'repair_failed',
                'error_code' => $copyIssue['code'], 'error_message' => $copyIssue['message']]]]),
            $this->strength(['checked' => false, 'verified' => false, 'errors' => [$readIssue]])
        );
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 2);
        Notification::assertSentTo($admin, CriticalAgentAlert::class, fn ($alert) => $alert->alertType === 'google_campaign_readiness' && $alert->details['issues'] === [$readIssue]);
        $this->assertContains($copyIssue, $this->snapshot($strategy)['issues']);
        $this->assertContains($readIssue, $this->snapshot($strategy)['issues']);
    }

    public function test_separate_sitelink_escalation_does_not_suppress_copy_failure_on_the_same_ad(): void
    {
        [$campaign] = $this->workspace();
        $admin = $this->adminRecipient();
        $state = app(\App\Services\GoogleAds\GoogleAdStrengthRepair::class);
        $resource = 'customers/1234567890/adGroupAds/1~2';
        $state->escalate($campaign, $resource, 'Sitelinks need review.', 'ad_strength_sitelink_coverage_unresolved');
        $state->escalate($campaign, $resource, 'Copy repairs exhausted.', 'ad_strength_copy_invalid');
        $state->escalate($campaign, $resource, 'Copy repairs exhausted.', 'ad_strength_copy_invalid');
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 2);
        $this->assertSame(2, AgentActivity::where('campaign_id', $campaign->id)->where('action', 'ad_strength_escalated')->count());
    }

    public function test_campaign_lock_prevents_overlapping_checks(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        $lock = Cache::lock('google-readiness:campaign:'.$campaign->id, 650);
        $this->assertTrue($lock->get());
        try {
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->never())->method('reconcile');
            $strength->expects($this->never())->method('checkAdStrength');
            (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
            $this->assertArrayNotHasKey('google_readiness', $strategy->fresh()->execution_result['metadata']);
        } finally {
            $lock->release();
        }
    }

    public function test_activation_refresh_is_unique_from_a_delayed_check_and_retries_an_inflight_campaign_lock(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $ordinary = new CheckGoogleCampaignReadiness($campaign->id);
        $urgent = (new CheckGoogleCampaignReadiness($campaign->id, afterActivation: true))->withFakeQueueInteractions();
        $this->assertNotSame($ordinary->uniqueId(), $urgent->uniqueId());
        $this->assertSame('google-readiness:'.$campaign->id, $ordinary->uniqueId());
        $lock = Cache::lock('google-readiness:campaign:'.$campaign->id, 650);
        $this->assertTrue($lock->get());
        try {
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->never())->method('reconcile');
            $strength->expects($this->never())->method('checkAdStrength');
            $urgent->handle($strength, $verifier);
            $urgent->assertReleased(60);
            $this->assertArrayNotHasKey('google_readiness', $strategy->fresh()->execution_result['metadata']);
        } finally {
            $lock->release();
        }
    }

    public function test_fresh_post_activation_google_review_evidence_replaces_a_stale_inactive_hold_without_claiming_readiness(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $execution = $strategy->execution_result;
        $execution['metadata']['google_readiness'] = ['status' => 'skipped', 'ready' => false,
            'skip_reason' => 'campaign_not_active', 'checked_at' => now()->subHour()->toIso8601String(),
            'ad_strength' => ['checked' => false, 'verified' => false, 'skipped' => 'campaign_not_active'], 'issues' => []];
        $strategy->update(['execution_result' => $execution]);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->waitingStrength([
            'reason' => 'review_pending', 'evidence' => ['approval_status' => 'UNKNOWN', 'review_status' => 'REVIEW_IN_PROGRESS', 'ad_strength' => 'PENDING'],
        ]));
        (new CheckGoogleCampaignReadiness($campaign->id, afterActivation: true))->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertNull($state['skip_reason']);
        $this->assertSame('pending', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertTrue($state['ad_strength']['checked']);
        $this->assertArrayNotHasKey('skipped', $state['ad_strength']);
        $this->assertSame('ad_strength_review_pending', $state['pending'][0]['code']);
        $this->assertSame(['approved_budget' => 50], $strategy->fresh()->execution_result['metadata']['search_campaign_baseline']);
    }

    public function test_confirmed_pending_strength_is_recorded_without_a_critical_alert_or_false_readiness(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturn($this->waitingStrength());
        $verifier->expects($this->never())->method('verify');
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $first = $this->snapshot($strategy);
        $this->travel(1)->hours();
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('pending', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertTrue($state['conversion_goals']['ready']);
        $this->assertTrue($state['audience_observation']['ready']);
        $this->assertSame([], $state['issues']);
        $this->assertSame([], $state['errors']);
        $this->assertSame('ad_strength_strength_pending', $state['pending'][0]['code']);
        $this->assertSame($first['checked_at'], $state['ad_strength']['pending_since']);
        $this->assertSame($first['ad_strength']['expires_at'], $state['ad_strength']['expires_at']);
        $this->assertDatabaseHas('agent_activities', ['campaign_id' => $campaign->id, 'action' => 'google_readiness_checked', 'status' => 'pending']);
        $this->assertDatabaseMissing('agent_activities', ['campaign_id' => $campaign->id, 'action' => 'google_readiness_alerted']);
        Notification::assertNothingSent();
    }

    public function test_pending_evaluation_escalates_after_72_hours_and_does_not_restart_its_clock_on_status_changes(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(4))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(4))->method('checkAdStrength')->willReturnOnConsecutiveCalls(
            $this->waitingStrength(['reason' => 'review_pending']), $this->waitingStrength(), $this->waitingStrength(), $this->waitingStrength());
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $first = $this->snapshot($strategy);
        $this->travel(71)->hours();
        $job->handle($strength, $verifier);
        $this->assertSame($first['checked_at'], $this->snapshot($strategy)['ad_strength']['pending_since']);
        Notification::assertNothingSent();
        $this->travel(1)->hours();
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('needs_review', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertSame([], $state['pending']);
        $this->assertSame('ad_strength_google_evaluation_delayed', $state['issues'][0]['code']);
        $this->assertSame($first['checked_at'], $state['ad_strength']['unresolved'][0]['pending_since']);
        Notification::assertSentTo($admin, CriticalAgentAlert::class, fn ($alert) => str_starts_with($alert->message, 'Review Ad strength')
            && ! str_contains($alert->message, 'Conversion goals') && str_contains($alert->details['issues'][0]['message'], '72 hours'));
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
        $this->assertEquals(50, $campaign->fresh()->daily_budget);
        $this->assertSame('ENABLED', $campaign->fresh()->platform_status);
    }

    public function test_a_different_ad_copy_gets_its_own_pending_window(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturnOnConsecutiveCalls($this->waitingStrength(), $this->waitingStrength(['copy_fingerprint' => 'changed-copy']));
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $this->travel(73)->hours();
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('pending', $state['status']);
        $this->assertSame($state['checked_at'], $state['ad_strength']['pending_since']);
        Notification::assertNothingSent();
    }

    public function test_an_error_on_another_ad_does_not_reset_the_observed_pending_copys_clock(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(3))->method('reconcile')->willReturn($this->goals());
        $withError = $this->waitingStrength();
        $withError['errors'] = [['code' => 'another_ad_failed', 'message' => 'Repairing a different ad failed.']];
        $strength->expects($this->exactly(3))->method('checkAdStrength')->willReturnOnConsecutiveCalls($this->waitingStrength(), $withError, $this->waitingStrength());
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $first = $this->snapshot($strategy);
        $this->travel(71)->hours();
        $job->handle($strength, $verifier);
        $mixed = $this->snapshot($strategy);
        $this->assertSame('unknown', $mixed['status']);
        $this->assertSame('another_ad_failed', $mixed['issues'][0]['code']);
        $this->assertSame($first['checked_at'], $mixed['ad_strength']['pending_since']);
        $this->travel(1)->hours();
        $job->handle($strength, $verifier);
        $this->assertSame('ad_strength_google_evaluation_delayed', $this->snapshot($strategy)['issues'][0]['code']);
    }

    public function test_real_conversion_problem_still_alerts_while_strength_is_pending_and_names_only_that_check(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals(['status' => 'needs_review', 'ready' => false,
            'issues' => [['code' => 'missing_signup_goal', 'message' => 'The approved signup goal is missing.']]]));
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->waitingStrength());
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('needs_review', $state['status']);
        $this->assertSame('missing_signup_goal', $state['issues'][0]['code']);
        $this->assertCount(1, $state['issues']);
        $this->assertCount(1, $state['pending']);
        Notification::assertSentTo($admin, CriticalAgentAlert::class, fn ($alert) => str_starts_with($alert->message, 'Review Conversion goals')
            && ! str_contains($alert->message, 'Ad strength') && count($alert->details['issues']) === 1);
    }

    public function test_unknown_disapproved_and_exhausted_verification_are_not_silenced_as_waiting(): void
    {
        $admin = $this->adminRecipient();
        foreach ([['reason' => 'ad_status_unknown'], ['reason' => 'policy_disapproved'], ['reason' => 'verification_pending', 'verification_status' => 'needs_review'],
            ['reason' => 'strength_pending', 'copy_fingerprint' => null]] as $row) {
            [$campaign, , $strategy] = $this->workspace();
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
            $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->waitingStrength($row));
            (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
            $state = $this->snapshot($strategy);
            $this->assertSame('needs_review', $state['status']);
            $this->assertFalse($state['ready']);
            $this->assertSame([], $state['pending']);
            $this->assertCount(1, $state['issues']);
        }
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 4);
    }

    public function test_bounded_trial_checks_are_read_only_and_still_observe_google_evaluation(): void
    {
        [$campaign, , $strategy] = $this->workspace(['spend_guardrails' => ['enabled' => true, 'max_daily_budget_micros' => 50_000_000]]);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->never())->method('reconcile');
        $goals->expects($this->once())->method('inspect')->willReturn($this->goals());
        $audience = $this->createMock(ReconcileSearchAudienceObservation::class);
        $audience->expects($this->never())->method('reconcile');
        $audience->expects($this->once())->method('inspect')->willReturn(['status' => 'ready', 'ready' => true, 'actions' => [], 'issues' => []]);
        $this->app->bind(ReconcileSearchAudienceObservation::class, fn () => $audience);
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->waitingStrength());
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('pending', $state['status']);
        $this->assertFalse($state['mutation_allowed']);
        $this->assertSame('approved_bounded_trial', $state['skip_reason']);
        $this->assertEquals(50, $campaign->fresh()->daily_budget);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyMutationHoldFeedback')]
    public function test_legacy_mutation_hold_rows_are_classified_from_actual_google_feedback(string $hold, array $evidence, ?string $issueCode, string $expectedStatus): void
    {
        [$campaign, , $strategy] = $this->workspace(['spend_guardrails' => ['enabled' => true]]);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('inspect')->willReturn($this->goals());
        $goals->expects($this->never())->method('reconcile');
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength(['verified' => false,
            'unresolved' => [['reason' => $hold, 'ad_resource' => 'customers/1234567890/adGroupAds/1~2',
                'copy_fingerprint' => 'held-copy', 'evidence' => $evidence]]]));
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $state = $this->snapshot($strategy);

        $this->assertSame($expectedStatus, $state['status']);
        $this->assertFalse($state['mutation_allowed']);
        $this->assertSame($hold, $state['ad_strength']['mutation_holds'][0]['reason']);
        $this->assertNotContains('ad_strength_'.$hold, array_column($state['issues'], 'code'));
        if ($issueCode === null) {
            $this->assertSame([], $state['issues']);
        } else {
            $this->assertContains($issueCode, array_column($state['issues'], 'code'));
            $this->assertFalse($state['ready']);
        }
        if ($expectedStatus === 'ready') {
            $this->assertTrue($state['ready']);
            $this->assertTrue($state['ad_strength']['verified']);
        }
        Http::assertNothingSent();
    }

    public static function legacyMutationHoldFeedback(): array
    {
        $approved = ['approval_status' => 'APPROVED', 'review_status' => 'REVIEWED'];

        return [
            ['approved_bounded_trial', $approved + ['ad_strength' => 'AVERAGE'], 'ad_strength_weak_ad_strength', 'needs_review'],
            ['ad_rank_replacement_pending', $approved + ['ad_strength' => 'POOR'], 'ad_strength_weak_ad_strength', 'needs_review'],
            ['approved_bounded_trial', $approved + ['ad_strength' => 'GOOD'], null, 'ready'],
            ['approved_bounded_trial', $approved + ['ad_strength' => 'UNKNOWN'], 'ad_strength_ad_status_unknown', 'needs_review'],
            ['approved_bounded_trial', ['approval_status' => 'DISAPPROVED', 'review_status' => 'REVIEWED', 'ad_strength' => 'GOOD'], 'ad_strength_policy_disapproved', 'needs_review'],
            ['approved_bounded_trial', [], 'ad_strength_ad_status_unknown', 'needs_review'],
            ['approved_bounded_trial', $approved + ['ad_strength' => 'PENDING'], null, 'pending'],
        ];
    }

    public function test_pause_retains_pending_evidence_without_claiming_a_fresh_check_and_resume_retains_the_timeout(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $goals->expects($this->exactly(2))->method('inspect')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturn($this->waitingStrength());
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $first = $this->snapshot($strategy);
        $campaign->update(['status' => 'paused']);
        $this->travel(73)->hours();
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertFalse($state['ready']);
        $this->assertFalse($state['ad_strength']['checked']);
        $this->assertSame('skipped', $state['status']);
        $this->assertSame([], $state['issues']);
        $this->assertSame([], $state['pending']);
        $this->assertSame($first['ad_strength']['pending_since'], $state['ad_strength']['last_known']['pending_since']);
        $this->assertArrayNotHasKey('last_known', $state['ad_strength']['last_known']);
        Notification::assertNothingSent();
        $campaign->update(['status' => 'active']);
        $job->handle($strength, $verifier);
        $this->assertSame('ad_strength_google_evaluation_delayed', $this->snapshot($strategy)['issues'][0]['code']);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_read_failure_after_pending_still_alerts_and_preserves_last_observed_copy(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $admin = $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturnOnConsecutiveCalls($this->waitingStrength(),
            $this->strength(['checked' => false, 'verified' => false, 'errors' => [['code' => 'google_read_failed', 'message' => 'Google was unavailable.']]]));
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('unknown', $state['status']);
        $this->assertFalse($state['ready']);
        $this->assertSame('current-copy', $state['ad_strength']['last_known']['unresolved'][0]['copy_fingerprint']);
        $this->assertSame([], $state['pending']);
        $this->assertSame('google_read_failed', $state['issues'][0]['code']);
        Notification::assertSentToTimes($admin, CriticalAgentAlert::class, 1);
    }

    public function test_successful_google_strength_evaluation_clears_pending_without_a_failure_notification(): void
    {
        [$campaign, , $strategy] = $this->workspace();
        $this->adminRecipient();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->exactly(2))->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->exactly(2))->method('checkAdStrength')->willReturnOnConsecutiveCalls($this->waitingStrength(), $this->strength());
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertSame('ready', $state['status']);
        $this->assertTrue($state['ready']);
        $this->assertSame([], $state['pending']);
        $this->assertSame([], $state['issues']);
        Notification::assertNothingSent();
    }

    public function test_pausing_preserves_unresolved_strength_evidence_without_repairing_or_claiming_readiness(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace();
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
        $goals->expects($this->exactly(2))->method('inspect')->willReturn($this->goals());
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength(['verified' => false, 'unresolved' => [['ad_resource' => 'customers/1234567890/adGroupAds/1~2', 'reason' => 'rating_pending']]]));
        $job = new CheckGoogleCampaignReadiness($campaign->id);
        $job->handle($strength, $verifier);
        $firstCheckedAt = $this->snapshot($strategy)['checked_at'];
        $campaign->update(['status' => 'paused']);
        $this->travel(1)->hours();
        $job->handle($strength, $verifier);
        $this->travel(1)->hours();
        $job->handle($strength, $verifier);
        $state = $this->snapshot($strategy);
        $this->assertFalse($state['ready']);
        $this->assertSame('needs_review', $state['status']);
        $this->assertSame('campaign_not_active', $state['skip_reason']);
        $this->assertSame('ad_strength_rating_pending', $state['issues'][0]['code']);
        $this->assertSame('customers/1234567890/adGroupAds/1~2', $state['ad_strength']['last_known']['unresolved'][0]['ad_resource']);
        $this->assertSame($firstCheckedAt, $state['ad_strength']['last_known_checked_at']);
        $this->assertArrayNotHasKey('last_known', $state['ad_strength']['last_known'], 'Repeated skips must not grow nested snapshots.');
        $this->assertSame(1, AgentActivity::where('campaign_id', $campaign->id)->where('action', 'google_readiness_alerted')->count());
    }

    public function test_read_only_goal_needs_review_is_not_overridden_by_skipped_strength(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace(['status' => 'paused']);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('inspect')->willReturn($this->goals(['status' => 'needs_review', 'ready' => false]));
        $strength->expects($this->never())->method('checkAdStrength');
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $this->assertSame('needs_review', $this->snapshot($strategy)['status']);
        $this->assertFalse($this->snapshot($strategy)['ready']);
    }

    public function test_dispatcher_records_empty_scans_and_health_registry_checks_its_hourly_cadence(): void
    {
        (new DispatchGoogleCampaignReadinessChecks)->handle();
        Queue::assertNotPushed(CheckGoogleCampaignReadiness::class);
        $run = AgentRun::where('job', 'DispatchGoogleCampaignReadinessChecks')->sole();
        $this->assertSame(AgentRun::STATUS_NO_OP, $run->status);
        $this->assertSame(0, $run->actions_taken);
        $this->assertSame(3, \App\Jobs\MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS['DispatchGoogleCampaignReadinessChecks']);
    }

    public function test_dispatcher_reports_a_failed_item_and_continues_queueing_other_campaigns(): void
    {
        [$first] = $this->workspace();
        [$second] = $this->workspace();
        $job = new class($first->id) extends DispatchGoogleCampaignReadinessChecks
        {
            public function __construct(private int $failCampaignId) {}

            protected function dispatchCampaign(int $campaignId): void
            {
                if ($campaignId === $this->failCampaignId) {
                    throw new \RuntimeException('queue admission failed');
                }
                parent::dispatchCampaign($campaignId);
            }
        };
        $this->expectReportedError('queue admission failed');
        $job->handle();
        Queue::assertPushed(CheckGoogleCampaignReadiness::class, 1);
        Queue::assertPushed(CheckGoogleCampaignReadiness::class, fn ($queued) => $queued->campaignId === $second->id);
        $run = AgentRun::latest('id')->firstOrFail();
        $this->assertSame(AgentRun::STATUS_PARTIAL, $run->status);
        $this->assertSame(1, $run->errors);
        $this->assertSame(1, $run->actions_taken);
    }

    public function test_explicit_non_search_types_skip_rsa_strength_but_require_verified_conversion_goals(): void
    {
        foreach (['display', 'performance_max', 'video', 'demand_gen', 'shopping', 'local_services', 'app'] as $type) {
            [$campaign, $customer, $strategy] = $this->workspace([], [], ['campaign_type' => $type]);
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->exactly(2))->method('reconcile')->willReturnOnConsecutiveCalls($this->goals(), $this->goals(['status' => 'needs_review', 'ready' => false]));
            $strength->expects($this->never())->method('checkAdStrength');
            $job = new CheckGoogleCampaignReadiness($campaign->id);
            $job->handle($strength, $verifier);
            $state = $this->snapshot($strategy);
            $this->assertSame('not_applicable', $state['ad_strength']['status'], $type);
            $this->assertFalse($state['ad_strength']['verified'], 'Skipping RSA checks must not claim verified RSA strength.');
            $this->assertTrue($state['ready'], $type);
            $job->handle($strength, $verifier);
            $this->assertFalse($this->snapshot($strategy)['ready'], $type);
            $this->assertSame('needs_review', $this->snapshot($strategy)['status'], $type);
        }
    }

    public function test_missing_or_unknown_campaign_types_do_not_hide_missing_rsa_issues(): void
    {
        foreach ([null, 'unknown'] as $type) {
            [$campaign, $customer, $stored] = $this->workspace();
            // Current Postgres constraints prevent unknown types. A legacy or
            // partially hydrated strategy still must not bypass RSA diagnosis.
            $strategy = new class extends Strategy
            {
                public function refresh()
                {
                    return $this;
                }
            };
            $strategy->setRawAttributes($stored->getAttributes(), true);
            $strategy->campaign_type = $type;
            $strategy->setRelation('campaign', $campaign);
            [$goals, $strength, $verifier] = $this->services();
            $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
            $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength(['verified' => false, 'unresolved' => [['reason' => 'no_enabled_rsa']]]));
            $check = new \ReflectionMethod(CheckGoogleCampaignReadiness::class, 'checkStrategy');
            $state = $check->invoke(new CheckGoogleCampaignReadiness($campaign->id), $campaign, $strategy, '61', $strength, $verifier);
            $this->assertFalse($state['ready']);
            $this->assertSame('needs_review', $state['status']);
            $this->assertSame('ad_strength_no_enabled_rsa', $state['issues'][0]['code']);
        }
    }

    public function test_executed_search_baseline_overrides_the_legacy_display_default_for_rsa_checks(): void
    {
        [$campaign, $customer, $strategy] = $this->workspace([], [], ['campaign_type' => 'display', 'execution_result' => ['metadata' => ['google_search_baseline' => ['version' => 1, 'keywords' => [['text' => 'service']], 'ads' => [['resource_name' => 'customers/1234567890/adGroupAds/1~2']]]]]]);
        [$goals, $strength, $verifier] = $this->services();
        $goals->expects($this->once())->method('reconcile')->willReturn($this->goals());
        $strength->expects($this->once())->method('checkAdStrength')->willReturn($this->strength());
        (new CheckGoogleCampaignReadiness($campaign->id))->handle($strength, $verifier);
        $this->assertTrue($this->snapshot($strategy)['ad_strength']['verified']);
        $this->assertTrue($this->snapshot($strategy)['ready']);
    }
}
