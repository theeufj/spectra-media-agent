<?php

namespace Tests\Feature\Analytics;

use App\Jobs\MonitorAccountReadiness;
use App\Models\AgentRun;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\Analytics\AccountReadiness;
use App\Services\Analytics\StrategyFailureReview;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AccountReadinessTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Customer::unsetEventDispatcher();

        // The report is platform-wide, so anything left behind would be counted.
        DB::table('strategies')->delete();
        DB::table('campaigns')->delete();
        DB::table('ad_spend_credits')->delete();
        DB::table('customer_user')->delete();
        DB::table('customers')->delete();
        DB::table('agent_runs')->delete();
    }

    /** A customer with the prerequisites satisfied, so tests isolate one blocker at a time. */
    private function readyish(array $attributes = []): Customer
    {
        // google_ads_customer_id is unique, so it cannot be a fixed literal in
        // a helper called many times per test.
        static $seq = 0;
        $seq++;

        $customer = Customer::factory()->create([
            'google_ads_customer_id' => sprintf('100-000-%04d', $seq),
            'google_ads_link_status' => 'active',
            'conversion_tracking_verified_at' => now(),
            'gtm_installed' => true,
            ...$attributes,
        ]);

        DB::table('ad_spend_credits')->insert([
            'customer_id' => $customer->id,
            'initial_credit_amount' => 500, 'current_balance' => 500,
            'currency' => 'USD', 'status' => 'active', 'payment_status' => 'current',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $customer;
    }

    private function blockerKeys(int $customerId): array
    {
        $report = (new AccountReadiness)->report();
        $account = collect($report['accounts'])->firstWhere('id', $customerId);

        return array_column($account['blockers'], 'key');
    }

    // ── Blocked: cannot advertise at all ─────────────────────────────────────

    public function test_an_account_with_no_ad_spend_credit_is_blocked(): void
    {
        $customer = Customer::factory()->create([
            'google_ads_customer_id' => '123', 'google_ads_link_status' => 'active',
            'conversion_tracking_verified_at' => now(), 'gtm_installed' => true,
        ]);
        Campaign::factory()->create(['customer_id' => $customer->id, 'primary_status' => 'ELIGIBLE']);

        // The audit found 14 of 15 real accounts in exactly this state: linked,
        // provisioned, and unable to be billed for a single click.
        $this->assertContains('no_ad_spend_credit', $this->blockerKeys($customer->id));
        $this->assertSame(
            AccountReadiness::SEVERITY_BLOCKED,
            collect((new AccountReadiness)->report()['accounts'])->firstWhere('id', $customer->id)['severity'],
        );
    }

    public function test_a_pending_google_link_reports_how_long_it_has_waited(): void
    {
        $customer = $this->readyish([
            'google_ads_link_status' => 'pending',
            'google_ads_link_requested_at' => now()->subDays(12),
        ]);

        $account = collect((new AccountReadiness)->report()['accounts'])->firstWhere('id', $customer->id);
        $blocker = collect($account['blockers'])->firstWhere('key', 'google_link_pending');

        // The customer accepts the invitation in their own Google account, so
        // age is the whole story: a day is normal, twelve means it was missed.
        $this->assertNotNull($blocker);
        $this->assertStringContainsString('12d', $blocker['detail']);
    }

    public function test_an_account_with_no_platform_at_all_is_blocked(): void
    {
        $customer = Customer::factory()->create(['google_ads_customer_id' => null]);

        $this->assertContains('no_platform_account', $this->blockerKeys($customer->id));
    }

    public function test_a_depleted_credit_account_is_blocked(): void
    {
        $customer = $this->readyish();
        DB::table('ad_spend_credits')->where('customer_id', $customer->id)
            ->update(['status' => 'depleted', 'payment_status' => 'failed']);

        $this->assertContains('credit_unhealthy', $this->blockerKeys($customer->id));
    }

    // ── Stalled: work started, never finished ────────────────────────────────

    public function test_an_account_that_never_created_a_campaign_is_stalled(): void
    {
        $customer = $this->readyish();

        $this->assertContains('no_campaigns', $this->blockerKeys($customer->id));
    }

    public function test_a_strategy_that_started_and_never_finished_is_reported(): void
    {
        $customer = $this->readyish();
        Campaign::factory()->create([
            'customer_id' => $customer->id,
            'strategy_generation_started_at' => now()->subDay(),
            'strategy_generation_completed_at' => null,
            'strategy_generation_error' => null,
        ]);

        // No completion and no error: nothing retries it and nothing reports
        // it, so it is invisible without this check. Production had two.
        $this->assertContains('strategy_stuck', $this->blockerKeys($customer->id));
    }

    public function test_a_strategy_still_running_within_the_grace_window_is_not_flagged(): void
    {
        $customer = $this->readyish();
        Campaign::factory()->create([
            'customer_id' => $customer->id,
            'strategy_generation_started_at' => now()->subMinutes(5),
            'strategy_generation_completed_at' => null,
        ]);

        $this->assertNotContains('strategy_stuck', $this->blockerKeys($customer->id));
    }

    public function test_a_failed_deployment_is_reported(): void
    {
        $customer = $this->readyish();
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);
        Strategy::factory()->create([
            'campaign_id' => $campaign->id,
            'deployment_error' => 'Deployment did not complete',
        ]);

        $this->assertContains('deploy_failed', $this->blockerKeys($customer->id));
    }

    public function test_campaigns_created_but_never_deployed_are_reported(): void
    {
        $customer = $this->readyish();
        Campaign::factory()->count(3)->create(['customer_id' => $customer->id]);

        $this->assertContains('never_deployed', $this->blockerKeys($customer->id));
    }

    public function test_an_active_campaign_never_checked_against_the_platform_is_reported(): void
    {
        $customer = $this->readyish();
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'active',
            'primary_status' => null,
        ]);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'deployment_status' => 'deployed']);

        // Billing on a status nothing has verified — the BILL-8 shape.
        $this->assertContains('never_reconciled', $this->blockerKeys($customer->id));
    }

    // ── Ready ────────────────────────────────────────────────────────────────

    public function test_a_fully_working_account_has_nothing_outstanding(): void
    {
        $customer = $this->readyish();
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'active',
            'primary_status' => 'ELIGIBLE',
        ]);
        Strategy::factory()->create(['campaign_id' => $campaign->id, 'deployment_status' => 'deployed']);

        $report = (new AccountReadiness)->report();
        $account = collect($report['accounts'])->firstWhere('id', $customer->id);

        $this->assertSame([], $account['blockers']);
        $this->assertSame('ready', $account['severity']);
        $this->assertSame(1, $report['summary']['serving']);
    }

    public function test_sandbox_and_deleted_accounts_are_excluded(): void
    {
        Customer::factory()->create(['is_sandbox' => true]);
        Customer::factory()->create()->delete();

        $this->assertSame(0, (new AccountReadiness)->report()['summary']['total']);
    }

    // ── Shape and cost ───────────────────────────────────────────────────────

    public function test_blockers_are_counted_across_accounts(): void
    {
        foreach (range(1, 3) as $ignored) {
            Customer::factory()->create([
                'google_ads_customer_id' => '200-000-'.$ignored,
                'google_ads_link_status' => 'active',
                'conversion_tracking_verified_at' => now(), 'gtm_installed' => true,
            ]);
        }

        $counts = collect((new AccountReadiness)->report()['blocker_counts']);

        // The "fix this once, unblock three accounts" view.
        $this->assertSame(3, $counts->firstWhere('key', 'no_ad_spend_credit')['accounts']);
        $this->assertSame(AccountReadiness::SEVERITY_BLOCKED, $counts->first()['severity']);
    }

    public function test_the_report_does_not_query_per_account(): void
    {
        foreach (range(1, 20) as $ignored) {
            $c = $this->readyish();
            Campaign::factory()->create(['customer_id' => $c->id]);
        }

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        (new AccountReadiness)->report();

        // A fixed number of queries regardless of account count. Fifteen accounts
        // would forgive an N+1; the point of measuring adoption is that the
        // number grows.
        $this->assertLessThanOrEqual(6, $queries, "the report scales per account ({$queries} queries for 20)");
    }

    public function test_the_nightly_job_records_a_run_trace(): void
    {
        Customer::factory()->create(['google_ads_customer_id' => null]);

        (new MonitorAccountReadiness)->handle(new AccountReadiness);

        $run = AgentRun::where('job', 'MonitorAccountReadiness')->latest('id')->firstOrFail();

        // Blocked counts as an error, not a warning: the customer is paying and
        // structurally cannot advertise.
        $this->assertSame(1, $run->errors);
        $this->assertSame(1, $run->details['summary']['blocked']);
        $this->assertNotEmpty($run->details['blocked_accounts']);
    }

    public function test_an_unresolved_draft_only_marks_the_affected_campaign(): void
    {
        $account = $this->readyish();
        $draft = Campaign::factory()->create(['customer_id' => $account->id, 'status' => 'draft', 'strategy_generation_error' => 'private error']);
        $active = Campaign::factory()->create(['customer_id' => $account->id, 'status' => 'active', 'strategy_generation_error' => null]);
        (new MonitorAccountReadiness)->handle(new AccountReadiness);
        $this->assertDatabaseMissing('agent_steps', ['event' => 'strategy_generation', 'campaign_id' => $active->id]);
        $facts = DB::table('agent_steps')->where('campaign_id', $draft->id)->where('event', 'strategy_generation')->sole();
        $this->assertSame('draft', json_decode($facts->evidence, true)['status']);
        $this->assertStringNotContainsString('private error', $facts->evidence);
    }

    private function expiredDraft(Customer $customer, array $overrides = []): Campaign
    {
        return Campaign::factory()->create([
            'customer_id' => $customer->id,
            'status' => 'draft',
            'created_at' => now()->subDays(40),
            'updated_at' => now()->subDays(30),
            'start_date' => now()->subDays(40),
            'end_date' => now()->subDays(4),
            'strategy_generation_error' => 'private provider error',
            ...$overrides,
        ]);
    }

    private function servingCampaign(Customer $customer): Campaign
    {
        $live = Campaign::factory()->create([
            'customer_id' => $customer->id,
            'created_at' => now()->subDays(20),
            'status' => 'active',
            'platform_status' => 'ENABLED',
            'primary_status' => 'ELIGIBLE',
            'last_checked_at' => now(),
            'placement_statuses' => ['checked_at' => now()->subHour()->toIso8601String()],
        ]);
        Strategy::factory()->create(['campaign_id' => $live->id, 'deployment_status' => 'active']);

        return $live;
    }

    public function test_an_expired_untouched_failed_draft_is_retained_and_traced_without_stalling_a_newer_serving_account(): void
    {
        $customer = $this->readyish();
        $draft = $this->expiredDraft($customer);
        $live = $this->servingCampaign($customer);
        $original = $draft->fresh()->getRawOriginal();

        $report = (new AccountReadiness)->report();
        $this->assertSame(1, $report['summary']['ready']);
        $this->assertSame($customer->uuid, $report['accounts'][0]['uuid']);
        $this->assertSame([], $report['blocker_counts']);
        $this->assertStringNotContainsString('private provider error', json_encode($report));

        (new MonitorAccountReadiness)->handle(new AccountReadiness);
        $run = AgentRun::where('job', 'MonitorAccountReadiness')->sole();
        $this->assertSame(0, $run->warnings);
        $this->assertSame(1, $run->details['strategy_failures']['historical']);
        $this->assertSame(0, $run->details['strategy_failures']['outstanding']);
        $step = DB::table('agent_steps')->where('campaign_id', $draft->id)->where('event', 'strategy_generation')->sole();
        $evidence = json_decode($step->evidence, true);
        $this->assertSame('historical', $step->status);
        $this->assertSame('expired_draft_newer_campaign_serving', $evidence['reason']);
        $this->assertSame('exclude_from_account_blockers', $evidence['action']);
        $this->assertSame($live->id, $evidence['observed']['campaign_id']);
        $this->assertSame('ELIGIBLE', $evidence['observed']['status']);
        $this->assertSame($live->placement_statuses['checked_at'], $evidence['observed']['checked_at']);
        $this->assertStringNotContainsString('private provider error', $step->evidence);
        $this->assertDatabaseMissing('agent_steps', ['event' => 'strategy_generation', 'campaign_id' => $live->id]);
        $this->assertSame($original, $draft->fresh()->getRawOriginal());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_joint_review_keeps_actionable_failures_and_only_traces_the_requested_customer(): void
    {
        // The 18th has ended in UTC but remains the local day in Los Angeles.
        $this->travelTo('2026-12-19 01:30:00 UTC');
        $customer = $this->readyish(['timezone' => 'America/Los_Angeles']);
        $other = $this->expiredDraft($this->readyish());
        $historical = $this->expiredDraft($customer);
        $live = $this->servingCampaign($customer);
        $failures = [];
        foreach ([
            ['updated_at' => now()->subDay()],
            ['status' => 'active'],
            ['pending_admin_deployment_at' => now()->subMonth()],
            ['google_ads_campaign_id' => '12345'],
            ['end_date' => '2026-12-18'],
            ['updated_at' => $live->created_at],
        ] as $attributes) {
            $failures[] = $this->expiredDraft($customer, $attributes);
        }
        $partial = $this->expiredDraft($customer);
        Strategy::factory()->create(['campaign_id' => $partial->id]);
        $failures[] = $partial;

        $report = (new AccountReadiness)->report();
        $account = collect($report['accounts'])->firstWhere('id', $customer->id);
        $this->assertSame('stalled', $account['severity']);
        $this->assertSame('7 campaign(s)', collect($account['blockers'])->firstWhere('key', 'strategy_failed')['detail']);
        $this->assertSame(['historical' => 1, 'outstanding' => 7], app(StrategyFailureReview::class)->reviewCustomer($customer->id));
        $this->assertDatabaseHas('agent_steps', ['campaign_id' => $historical->id, 'status' => 'historical']);
        foreach ($failures as $campaign) {
            $this->assertDatabaseHas('agent_steps', ['campaign_id' => $campaign->id, 'status' => 'attention']);
        }
        $this->assertDatabaseMissing('agent_steps', ['campaign_id' => $other->id, 'event' => 'strategy_generation']);
        $this->assertContains('strategy_failed', $this->blockerKeys($other->customer_id));
    }

    public function test_automatic_recheck_requires_current_delivery_evidence_and_reopens_if_it_lapses(): void
    {
        $customer = $this->readyish();
        $this->expiredDraft($customer);
        $live = $this->servingCampaign($customer);
        $review = app(StrategyFailureReview::class);
        $this->assertSame(1, $review->reviewCustomer($customer->id)['historical']);

        $live->forceFill(['placement_statuses' => ['checked_at' => 'now']])->save();
        $this->assertContains('strategy_failed', $this->blockerKeys($customer->id));
        $live->forceFill(['placement_statuses' => ['checked_at' => now()->subHours(4)->toIso8601String()]])->save();
        $this->assertContains('strategy_failed', $this->blockerKeys($customer->id));
        $live->forceFill(['placement_statuses' => ['checked_at' => now()->toIso8601String()], 'primary_status' => 'PENDING'])->save();
        $this->assertSame(1, $review->reviewCustomer($customer->id)['outstanding']);
        $live->update(['primary_status' => 'ELIGIBLE', 'spend_safety_hold' => ['reason' => 'uncertain_budget']]);
        $this->assertSame(1, $review->reviewCustomer($customer->id)['outstanding']);
        $live->update(['spend_safety_hold' => null]);
        $live->strategies()->update(['deployment_error' => 'deployment problem']);
        $this->assertContains('strategy_failed', $this->blockerKeys($customer->id));
        $this->assertContains('deploy_failed', $this->blockerKeys($customer->id));
    }
}
