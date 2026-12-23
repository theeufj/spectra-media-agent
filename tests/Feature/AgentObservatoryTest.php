<?php

namespace Tests\Feature;

use App\Jobs\CheckGoogleSearchDelivery;
use App\Jobs\VerifyDeployment;
use App\Models\AgentActivity;
use App\Models\AgentRun;
use App\Models\AiCost;
use App\Models\Campaign;
use App\Models\Role;
use App\Models\User;
use App\Services\Observatory\AgentEffectiveness;
use App\Services\Observatory\AgentTrace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyTestCase;

class AgentObservatoryTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));

        return $admin;
    }

    private function realQueue(): \Illuminate\Contracts\Queue\Queue
    {
        $queue = new SyncQueue;
        $queue->setContainer($this->app);

        return $queue;
    }

    public function test_actual_queue_payload_links_scheduler_to_child_and_cleans_up_even_on_separate_attempt(): void
    {
        $trace = app(AgentTrace::class);
        $queue = $this->realQueue();
        $trace->scheduled = true;
        $trace->begin('DispatchGoogleSearchDeliveryChecks', $trace->envelope(new CheckGoogleSearchDelivery(999999991)), (string) Str::uuid());
        $parent = $trace->current();
        $trace->scheduled = false;
        // The campaign does not exist. Laravel still runs the queue lifecycle and records the no-op.
        $queue->push(new CheckGoogleSearchDelivery(999999991));
        $this->assertSame($parent, $trace->current());
        $trace->finish($parent['queue_id']);
        $run = AgentRun::where('campaign_id', 999999991)->firstOrFail();
        $this->assertDatabaseHas('agent_executions', ['run_id' => $run->run_id, 'origin' => 'schedule', 'parent_run_id' => $parent['run_id'],
            'trace_id' => $parent['trace_id'], 'campaign_id' => 999999991, 'status' => 'no_op']);
        $this->assertDatabaseHas('agent_steps', ['run_id' => $run->run_id, 'event' => 'decision']);
        $user = $this->admin();
        $this->actingAs($user);
        $queue->push(new CheckGoogleSearchDelivery(999999992));
        $this->assertDatabaseHas('agent_executions', ['campaign_id' => 999999992, 'origin' => 'user', 'actor_id' => $user->id, 'parent_run_id' => null]);
        $this->assertSame([], $trace->current());
    }

    public function test_admin_can_see_reason_and_readback_but_no_credentials_or_code_from_nested_payloads(): void
    {
        $campaign = Campaign::factory()->create();
        $trace = app(AgentTrace::class);
        $job = new VerifyDeployment($campaign);
        $trace->begin($job::class, $trace->envelope($job), (string) Str::uuid(), 2);
        $current = $trace->current();
        $cost = AiCost::create(['model' => config('ai.models.text') ?? 'fixture', 'cost' => '0.012345', 'service' => 'example', 'metadata' => ['prompt' => 'NEVER_PRIVATE']]);
        $activity = AgentActivity::record('search_delivery', 'keyword_themes_researched', 'NEVER_PRIVATE', $campaign->customer_id, $campaign->id, [
            'names' => ['local leads'], 'authorization' => 'NEVER_PRIVATE', 'terms' => ['john@example.com', 'https://example.com', 'Bearer NEVER_PRIVATE'],
            'errors' => [['message' => 'NEVER_PRIVATE', 'code' => 'quota_exhausted']],
        ]);
        $trace->step('platform_write', 'verified', ['platform' => 'google', 'expected' => ['cpc_ceiling_micros' => 4400000, 'token' => 'NEVER_PRIVATE']]);
        $trace->finish($current['queue_id']);
        $this->assertSame($current['run_id'], $activity->getAttribute('run_id'));
        $this->assertSame($current['trace_id'], $cost->getAttribute('trace_id'));
        $this->assertEquals($campaign->id, $cost->campaign_id);
        $this->assertEquals($campaign->customer_id, $cost->customer_id);
        $url = route('admin.agent-observatory', ['campaign_id' => $campaign->id, 'view' => 'writes']);
        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($this->admin())->get($url)->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Admin/AgentObservatory')
                ->where('focus.run_id', $current['run_id'])->where('focus.attempt', 2)->where('metrics.writes.verified', 1)
                ->where('metrics.ai.scoped', 1)->where('timeline.1.evidence.names.0', 'local leads')
                ->where('timeline.1.evidence.errors.0.code', 'quota_exhausted')
                ->missing('timeline.1.evidence.terms')->missing('timeline.1.evidence.authorization')
                ->missing('timeline.2.evidence.expected.token'))
            ->assertDontSee('NEVER_PRIVATE');
        $this->get(route('admin.agent-observatory', ['campaign_id' => 999999999]))->assertInertia(fn (Assert $page) => $page->has('runs', 0)->where('metrics.runs', 0));
    }

    public function test_event_day_does_not_double_count_repeated_trial_snapshots_or_equate_dispatch_with_change(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-03T14:02:00Z'));
        $trace = app(AgentTrace::class);
        $trace->begin('CheckGoogleSearchDelivery', ['origin' => 'schedule', 'campaign_id' => 671]);
        $trace->step('decision', 'completed', ['actions_taken' => 90]);
        $trace->step('platform_write', 'verified', ['action' => 'keyword_expansion']);
        $trace->step('platform_write', 'unverified', ['action' => 'pause']);
        $trace->step('platform_write', 'rejected', ['action' => 'budget']);
        foreach ([2, 3] as $n) {
            $trace->step('trial_outcome', 'measured', ['trial_id' => 'trial_1', 'performance' => ['clicks' => $n, 'impressions' => 100]]);
        }
        $trace->finish();
        $this->travelTo(CarbonImmutable::parse('2026-10-04T13:00:00Z'));
        $trace->step('platform_write', 'verified', ['action' => 'pause'], 671);
        $report = app(AgentEffectiveness::class)->forDate('2026-10-04', 671);
        $this->assertSame(3, $report['writes']->recorded);
        $this->assertSame(1, $report['writes']->verified);
        $this->assertSame(1, $report['writes']->scheduled_verified);
        $this->assertSame(1, $report['writes']->rejected);
        $this->assertSame(1, $report['writes']->unverified);
        $this->assertSame(1, $report['trials']->measured);
        $this->assertSame(3, (int) $report['trials']->clicks_to_date);
        $this->assertSame(100, (int) $report['trials']->impressions_to_date);
    }

    public function test_pre_trace_history_cannot_be_mistaken_for_verified_changes(): void
    {
        AgentRun::create(['job' => 'DispatchExample', 'status' => 'completed', 'scope' => 'Campaign 856', 'actions_taken' => 100,
            'details' => ['blocked_reason' => 'collecting_complete_hours', 'private' => 'NEVER_PRIVATE']]);
        $this->actingAs($this->admin())->get(route('admin.agent-observatory', ['view' => 'legacy', 'campaign_id' => 856]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->where('runs.0.reason', 'collecting_complete_hours')
            ->where('metrics.writes.recorded', 0)->where('focus', null))->assertDontSee('NEVER_PRIVATE');
    }

    public function test_batch_scope_and_later_trial_measurements_are_isolated_and_linked(): void
    {
        $trace = app(AgentTrace::class);
        $trace->begin('CheckBatch', ['origin' => 'schedule']);
        $attempt = $trace->current()['run_id'];
        $trace->step('platform_write', 'verified', ['trial_id' => 'fixture-1', 'action' => 'keyword_expansion'], 201);
        $trace->step('platform_write', 'verified', ['trial_id' => 'fixture-1', 'action' => 'another_campaign'], 202);
        $trace->finish();
        $trace->step('trial_outcome', 'measured', ['trial_id' => 'fixture-1', 'performance' => ['impressions' => 13, 'clicks' => 2]], 201);
        $trace->step('trial_outcome', 'measured', ['trial_id' => 'fixture-1', 'performance' => ['impressions' => 20, 'clicks' => 6]], 202);
        $this->actingAs($this->admin())->get(route('admin.agent-observatory', ['run' => $attempt, 'campaign_id' => 201]))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->has('timeline', 1)->has('followUps', 1)
            ->where('followUps.0.clicks', '2')->where('timeline.0.campaign_id', 201)->where('metrics.writes.recorded', 1));
    }

    public function test_observability_failure_never_aborts_an_existing_transaction_or_attaches_a_phantom_run(): void
    {
        $trace = app(AgentTrace::class);
        $customer = \App\Models\Customer::factory()->create();
        // Force a telemetry insert failure independently of the application tables.
        $trace->begin('UnavailableStorage', ['trace_id' => 'invalid-uuid']);
        $this->assertFalse($trace->current()['persisted']);
        $activity = AgentActivity::record('delivery', 'checked', 'Local test', $customer->id);
        $trace->finish();
        $this->assertNull($activity->getAttribute('run_id'));
        $this->assertDatabaseHas('agent_activities', ['id' => $activity->id, 'trace_id' => null]);
        $next = AgentActivity::record('delivery', 'keyword_themes_researched', 'Local test', $customer->id, details: ['status' => 'unavailable']);
        $this->assertDatabaseHas('agent_steps', ['event' => 'keyword_themes_researched', 'run_id' => $next->getAttribute('run_id'), 'status' => 'unavailable']);
        $this->assertSame([], $trace->current());
    }

    public function test_current_sydney_day_allows_in_flight_work_one_hour_to_finish(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-18T08:00:00Z'));
        $trace = app(AgentTrace::class);
        $report = app(AgentEffectiveness::class);
        $trace->begin('TestFlight', ['campaign_id' => 3210]);
        $this->assertSame(0, $report->forDate('2026-12-18', 3210)['coverage']['missing_finish']);
        $this->travel(61)->minutes();
        $this->assertSame(1, $report->forDate('2026-12-18', 3210)['coverage']['missing_finish']);
        $trace->finish();
        $this->assertSame(0, $report->forDate('2026-12-18', 3210)['coverage']['missing_finish']);
    }
}
