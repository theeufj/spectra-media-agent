<?php

namespace Tests\Feature;

use App\Http\Controllers\AgentActivityController;
use App\Jobs\MonitorAgentHealth;
use App\Models\AgentRun;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Notifications\CriticalAgentAlert;
use App\Services\Health\AutomationHealth;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\LegacyTestCase;

class AgentHealthMonitorTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const DELIVERY = 'CheckGoogleSearchDelivery';

    private const SAFETY = 'CheckGoogleCampaignSpendSafety';

    private const READINESS = 'CheckGoogleCampaignReadiness';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        Notification::fake();
        $role = Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin']));
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach($role);
        foreach (array_diff(array_keys(MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS), AutomationHealth::CAMPAIGN_JOBS) as $job) {
            $this->record($job);
        }
    }

    private function record(string $job, string $status = 'completed', ?Campaign $campaign = null, array $details = []): AgentRun
    {
        return AgentRun::create([
            'job' => $job, 'status' => $status, 'scope' => $campaign ? 'Campaign '.$campaign->id : 'Batch',
            'details' => $details, 'warnings' => (int) ($status === 'attention'), 'note' => 'sensitive provider exception',
        ]);
    }

    private function campaign(): Campaign
    {
        $customer = Customer::factory()->create(['is_sandbox' => false]);

        return Campaign::factory()->create(['customer_id' => $customer->id, 'status' => 'active', 'google_ads_campaign_id' => '123']);
    }

    private function summary(): array
    {
        return app(AgentActivityController::class)->health()->getData(true);
    }

    public function test_summary_uses_exclusive_categories_and_no_raw_provider_notes(): void
    {
        $this->record('RunSelfHealingChecks', 'attention');
        $this->record('MonitorAccountReadiness', 'partial');
        $this->record('HourlyBudgetOptimization', 'failed');
        for ($i = 0; $i < 3; $i++) {
            $this->record('OptimizeCampaigns', 'no_op');
        }
        $response = $this->summary();
        $jobs = collect($response['data'])->keyBy('job');
        $this->assertSame('attention', $jobs['RunSelfHealingChecks']['health']);
        $this->assertSame(1, $jobs['RunSelfHealingChecks']['warnings']);
        $this->assertSame('attention', $jobs['MonitorAccountReadiness']['health']);
        $this->assertSame('failed', $jobs['HourlyBudgetOptimization']['health']);
        $this->assertSame('idle', $jobs['OptimizeCampaigns']['health']);
        $this->assertSame('standby', $jobs[self::DELIVERY]['health']);
        $this->assertSame('healthy', $jobs['MonitorCampaignStatus']['health']);
        $this->assertTrue($response['scan_late']);
        $this->assertStringNotContainsString('sensitive provider exception', json_encode($response));
        (new MonitorAgentHealth)->handle();
        $this->assertFalse($this->summary()['scan_late']);
        Notification::assertNothingSent();
    }

    public function test_dispatcher_silence_is_visible_even_with_no_campaigns_and_no_jobs_dispatched(): void
    {
        AgentRun::whereJob('DispatchGoogleSearchDeliveryChecks')->delete();
        $this->assertSame(3, MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS['DispatchGoogleSearchDeliveryChecks']);
        $watchdog = new MonitorAgentHealth;
        $watchdog->handle();
        $this->assertDatabaseHas('agent_health_incidents', ['job' => 'DispatchGoogleSearchDeliveryChecks',
            'reason' => 'check_overdue', 'campaign_id' => null, 'closed_at' => null]);
        $this->record('DispatchGoogleSearchDeliveryChecks', 'no_op');
        $watchdog->handle();
        $this->assertDatabaseCount('agent_health_incidents', 1);
        $this->assertSame(0, DB::table('agent_health_incidents')->whereNull('closed_at')->count());
    }

    public function test_a_different_campaign_cannot_mask_repeated_issues_and_recurrence_escalates_after_recovery(): void
    {
        $campaign = $this->campaign();
        $other = $this->campaign();
        $watchdog = new MonitorAgentHealth;
        $recordFailures = function () use ($campaign, $other) {
            for ($n = 0; $n < 3; $n++) {
                $this->record(self::DELIVERY, 'attention', $campaign, ['delivery_status' => 'needs_review', 'blocked_reason' => 'repair_reach_unverified']);
                $this->record(self::DELIVERY, 'completed', $other);
            }
        };
        $recordFailures();
        $watchdog->handle();
        $watchdog->handle();
        $this->assertDatabaseCount('agent_health_incidents', 1);
        $this->assertDatabaseHas('agent_health_incidents', ['job' => self::DELIVERY, 'campaign_id' => $campaign->id, 'closed_at' => null]);
        $this->assertNotNull($this->summary()['issues'][0]['escalated_at']);
        Notification::assertSentToTimes($this->admin, CriticalAgentAlert::class, 1);
        $this->record(self::DELIVERY, 'no_op', $campaign, ['delivery_status' => 'delivering']);
        $watchdog->handle();
        $this->assertCount(1, $this->summary()['closed']);
        $recordFailures();
        $watchdog->handle();
        Notification::assertSentToTimes($this->admin, CriticalAgentAlert::class, 2);
        $sent = Notification::sent($this->admin, CriticalAgentAlert::class);
        $this->assertNotSame($sent[0]->details['dedupe_key'], $sent[1]->details['dedupe_key']);
        $this->assertStringNotContainsString('sensitive provider', $sent[0]->message);
    }

    public function test_collecting_reporting_hours_and_verified_safety_holds_do_not_trigger_an_incident(): void
    {
        $campaign = $this->campaign();
        for ($n = 0; $n < 4; $n++) {
            $this->record(self::DELIVERY, 'attention', $campaign, ['delivery_status' => 'low_reach', 'blocked_reason' => 'collecting_complete_hours']);
            $this->record(self::SAFETY, 'no_op', $campaign, ['action' => 'held']);
        }
        (new MonitorAgentHealth)->handle();
        Notification::assertNothingSent();
        $jobs = collect($this->summary()['data'])->keyBy('job');
        $this->assertSame('waiting', $jobs[self::DELIVERY]['health']);
        $this->assertSame('waiting', $jobs[self::SAFETY]['health']);
        $this->assertSame('Waiting for complete reporting hours', $jobs[self::DELIVERY]['note']);
    }

    public function test_absent_worker_escalates_when_another_campaign_is_still_running_and_closes_on_pause(): void
    {
        $campaign = $this->campaign();
        $other = $this->campaign();
        (new MonitorAgentHealth)->handle();
        Notification::assertNothingSent();
        $this->travel(181)->minutes();
        $this->record(self::DELIVERY, 'no_op', $other);
        foreach ([$campaign, $other] as $c) {
            $this->record(self::READINESS, 'no_op', null, ['campaign_id' => $c->id]);
            $this->record(self::SAFETY, 'no_op', $c, ['action' => 'observed']);
        }
        foreach (MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS as $job => $gap) {
            if ($gap <= 3 && ! in_array($job, AutomationHealth::CAMPAIGN_JOBS, true)) {
                $this->record($job);
            }
        }
        (new MonitorAgentHealth)->handle();
        $this->assertDatabaseCount('agent_health_incidents', 1);
        $this->assertDatabaseHas('agent_health_incidents', ['job' => self::DELIVERY, 'campaign_id' => $campaign->id, 'reason' => 'check_overdue']);
        $campaign->update(['status' => 'paused']);
        (new MonitorAgentHealth)->handle();
        $this->assertSame(0, DB::table('agent_health_incidents')->whereNull('closed_at')->count());
    }

    private function attempt(string $status, int $customerId, int $age): void
    {
        DB::table('agent_executions')->insert([
            'job' => 'RunCompetitorIntelligence', 'customer_id' => $customerId,
            'queue_id' => (string) Str::uuid(), 'run_id' => (string) Str::uuid(), 'trace_id' => (string) Str::uuid(),
            'origin' => 'schedule', 'status' => $status, 'started_at' => now()->subMinutes($age),
            'finished_at' => $status === 'running' ? null : now()->subMinutes($age)->addSecond(),
        ]);
    }

    public function test_attempts_with_no_summary_are_grouped_by_customer_and_missing_terminal_events_are_escalated(): void
    {
        $watchdog = new MonitorAgentHealth;
        $this->attempt('failed', 1, 12);
        $this->attempt('attention', 1, 10);
        $this->attempt('failed', 1, 5);
        $this->attempt('running', 2, 61);
        $this->attempt('running', 3, 25);
        $this->attempt('completed', 4, 1);
        $watchdog->handle();
        $this->assertDatabaseCount('agent_health_incidents', 2);
        $issues = collect($this->summary()['issues'])->keyBy('scope');
        $this->assertSame('missing_outcome', $issues['Customer 2']['incident']);
        $this->assertSame(3, $issues['Customer 1']['unresolved_streak']);
        $this->assertSame('failed', $issues['Customer 1']['health']);
        $this->attempt('completed', 2, 1);
        $watchdog->handle();
        $this->assertSame(1, DB::table('agent_health_incidents')->whereNull('closed_at')->count());
        Notification::assertSentToTimes($this->admin, CriticalAgentAlert::class, 1);
    }

    public function test_a_linked_trace_with_an_intentional_wait_is_never_counted_as_unresolved(): void
    {
        $campaign = $this->campaign();
        for ($n = 3; $n > 0; $n--) {
            $receipt = $this->record(self::DELIVERY, 'attention', $campaign, ['delivery_status' => 'low_reach', 'blocked_reason' => 'collecting_complete_hours']);
            $id = (string) Str::uuid();
            DB::table('agent_runs')->where('id', $receipt->id)->update(['run_id' => $id, 'campaign_id' => $campaign->id]);
            DB::table('agent_executions')->insert([
                'job' => self::DELIVERY, 'campaign_id' => $campaign->id, 'run_id' => $id, 'trace_id' => (string) Str::uuid(),
                'origin' => 'schedule', 'status' => 'attention', 'started_at' => now()->subMinutes($n), 'finished_at' => now()->subMinutes($n)->addSecond(),
            ]);
        }
        (new MonitorAgentHealth)->handle();
        $this->assertSame([], $this->summary()['issues']);
        Notification::assertNothingSent();
    }

    public function test_overdue_spend_check_escalates_even_if_campaign_already_has_a_pause(): void
    {
        $campaign = $this->campaign();
        $campaign->update(['status' => 'paused', 'spend_safety_hold' => ['reason' => 'budget_limit']]);
        $this->record(self::SAFETY, 'no_op', $campaign, ['action' => 'held']);
        $this->travel(61)->minutes();
        $this->record('DispatchCampaignSpendSafetyChecks');
        (new MonitorAgentHealth)->handle();
        $this->assertDatabaseCount('agent_health_incidents', 1);
        $this->assertDatabaseHas('agent_health_incidents', ['job' => self::SAFETY, 'campaign_id' => $campaign->id, 'reason' => 'check_overdue']);
    }

    public function test_every_scheduled_queue_job_has_a_deadline_or_the_watchdogs_own_heartbeat(): void
    {
        preg_match_all('/Schedule::job\(new ([^)]+)\)/', file_get_contents(base_path('routes/console.php')).file_get_contents(base_path('routes/legacy/console.php')), $matches);
        $scheduled = array_map('class_basename', $matches[1]);
        $registered = array_keys(MonitorAgentHealth::EXPECTED_MAX_GAP_HOURS + MonitorAgentHealth::TRACE_MAX_GAP_HOURS);
        $this->assertSame([], array_values(array_diff($scheduled, $registered, ['MonitorAgentHealth'])));
    }

    public function test_trace_only_jobs_get_a_rollout_grace_period_and_a_manual_replay_cannot_cover_a_missed_schedule(): void
    {
        $job = 'FetchPlatformPerformanceData';
        $trace = function (string $origin) use ($job) {
            DB::table('agent_executions')->insert([
                'job' => $job, 'queue_id' => (string) Str::uuid(), 'run_id' => (string) Str::uuid(),
                'trace_id' => (string) Str::uuid(), 'origin' => $origin, 'status' => 'finished',
                'started_at' => now(), 'finished_at' => now(),
            ]);
        };
        $trace('schedule');
        $jobs = collect($this->summary()['data'])->keyBy('job');
        $this->assertSame('healthy', $jobs[$job]['health']);
        $this->assertSame('waiting', $jobs['DispatchCompetitorIntelligence']['health']);
        $this->travel(181)->minutes();
        $trace('user');
        $this->assertSame('stale', collect($this->summary()['data'])->keyBy('job')[$job]['health']);
        $trace('schedule');
        $this->assertSame('healthy', collect($this->summary()['data'])->keyBy('job')[$job]['health']);
    }
}
