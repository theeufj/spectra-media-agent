<?php

namespace Tests\Feature;

use App\Jobs\CheckPlanBudget;
use App\Jobs\ExecuteMarketingAction;
use App\Jobs\RunMarketingPlan;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\ExecutionChannel;
use App\Services\AgentWork\Execution\GoogleCampaign;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\Execution\PlanBudgetGuard;
use App\Services\AgentWork\Marketing\MarketingPlans;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class PlanBudgetGuardTest extends TestCase
{
    use DatabaseTransactions;

    private const TARGET = ['customer_id' => '1234567890', 'campaign_id' => '97531', 'currency' => 'AUD'];

    private Customer $business;

    private User $owner;

    private string $url;

    private array $input;

    private int $micros = 50000001;

    private int $reads = 0;

    private int $writes = 0;

    private bool $paused = false;

    private ?\Closure $onRead = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'googleads.mcc_customer_id' => '9999999999']);
        Mail::fake();
        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['paid_media_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh()->forceFill([
            'currency_code' => 'AUD', 'google_ads_customer_id' => '123-456-7890', 'google_ads_manager_customer_id' => '999-999-9999',
            'google_ads_link_status' => 'active', 'google_ads_customer_is_manager' => false,
        ])->save();
        app(AgentTools::class)->grant($this->owner, $this->business, 'google_ads', '1234567890', 'Studio', []);
        $this->url = route('agents.marketing-plan.show', $this->business);
        self::assertNull(app(PlanBudgetGuard::class)->option($this->business));
        app(Destinations::class)->bind($this->business, 'google_ads', self::TARGET);
        $props = $this->props();
        self::assertSame('97531', $props['budgetTarget']['campaign']);
        $this->input = ['revision' => 0, 'objective' => 'Address high costs', 'goal' => 'overview', 'period' => 'monthly',
            'weekday' => 1, 'hour' => 9, 'team' => collect($props['agents'])->where('available')->pluck('ref')->all(),
            'budget_target' => $props['budgetTarget']['ref'], 'pause_above' => '50.00'];
        Queue::fake();

        $depth = DB::transactionLevel();
        $adapter = $this->createMock(ExecutionChannel::class);
        $adapter->method('prepare')->willReturnCallback(function ($business, $binding, $input) use ($depth) {
            self::assertSame($depth, DB::transactionLevel());
            self::assertSame($this->business->id, $business->id);
            self::assertSame(self::TARGET, $binding);
            self::assertSame(['status' => 'PAUSED'], $input);
            $this->reads++;
            if ($this->onRead) {
                ($this->onRead)();
            }
            if ($this->paused) {
                throw new ExecutionBlocked('Already paused.', GoogleCampaign::ALREADY_PAUSED);
            }

            return ['preview' => ['Name' => 'Campaign'], 'payload' => ['input' => $input, 'snapshot' => [
                'status' => 'ENABLED', 'micros' => $this->micros, 'currency' => 'AUD', 'campaign' => '97531', 'account' => '1234567890',
            ]]];
        });
        $adapter->method('execute')->willReturnCallback(function ($business, $binding, $payload, $beforeWrite) use ($depth) {
            self::assertSame($depth, DB::transactionLevel());
            self::assertSame($this->business->id, $business->id);
            self::assertSame(self::TARGET, $binding);
            self::assertSame(['status' => 'PAUSED'], $payload['input']);
            $beforeWrite();
            $this->writes++;

            return ['reference' => 'campaign', 'summary' => 'Paused'];
        });
        $this->app->instance(GoogleCampaign::class, $adapter);
    }

    private function props(): array
    {
        return $this->get($this->url)->assertOk()->viewData('page')['props'];
    }

    private function schedule(): CheckPlanBudget
    {
        $this->post($this->url, $this->input)->assertSessionHasNoErrors();
        $this->post($this->url.'/activate', ['revision' => 1])->assertSessionHasErrors('approve_pause');
        $this->post($this->url.'/activate', ['revision' => 1, 'approve_pause' => true])->assertSessionHasNoErrors();
        $plan = MarketingPlan::forCustomer($this->business)->sole();
        $this->travelTo($plan->next_at);
        $queue = Queue::fake();
        $tick = new RunMarketingPlan($this->business->id, $plan->id, $plan->revision);
        $tick->handle(app(MarketingPlans::class));
        $tick->handle(app(MarketingPlans::class));
        Queue::assertPushed(CheckPlanBudget::class, 1);

        return $queue->pushed(CheckPlanBudget::class)->sole();
    }

    private function queuePause(): MarketingExecution
    {
        $check = $this->schedule();
        $check->handle(app(PlanBudgetGuard::class));
        $check->handle(app(PlanBudgetGuard::class));
        self::assertSame(1, $this->reads);
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        self::assertSame('queued', $this->props()['plan']['runs'][0]['budget_result']);
        $action = MarketingExecution::forCustomer($this->business)->sole();
        self::assertSame($check->investigationId, $action->budget_investigation_id);
        self::assertSame($this->owner->id, $action->requested_by);

        return $action;
    }

    private function execute(MarketingExecution $action): void
    {
        (new ExecuteMarketingAction($this->business->id, $action->id))->handle(app(MarketingActions::class));
    }

    public function test_only_explicit_permission_for_the_current_bound_target_can_be_activated(): void
    {
        foreach (['0', '0.00', '2e3', '-1', '500.001'] as $bad) {
            $this->post($this->url, ['pause_above' => $bad] + $this->input)->assertSessionHasErrors('pause_above');
        }
        $this->post($this->url, ['budget_target' => str_repeat('0', 64)] + $this->input)->assertSessionHasErrors('budget_target');
        $this->post($this->url, $this->input)->assertSessionHasNoErrors();
        app(Destinations::class)->bind($this->business, 'google_ads', self::TARGET);
        $this->post($this->url.'/activate', ['revision' => 1, 'approve_pause' => true])->assertSessionHasErrors('team');
        Queue::assertNotPushed(CheckPlanBudget::class);
        self::assertSame(0, $this->reads);
    }

    public function test_planning_budget_and_reporting_access_alone_never_grant_a_live_pause(): void
    {
        $input = $this->input;
        unset($input['budget_target'], $input['pause_above']);
        $this->post($this->url, $input + ['budget' => '10'])->assertSessionHasNoErrors();
        $this->post($this->url.'/activate', ['revision' => 1])->assertSessionHasNoErrors();
        $plan = MarketingPlan::forCustomer($this->business)->sole();
        $this->travelTo($plan->next_at);
        (new RunMarketingPlan($this->business->id, $plan->id, $plan->revision))->handle(app(MarketingPlans::class));
        $run = $plan->runs()->sole();
        Queue::assertNotPushed(CheckPlanBudget::class);
        (new CheckPlanBudget($this->business->id, $run->id))->handle(app(PlanBudgetGuard::class));
        self::assertNull($run->refresh()->budget_result);
        self::assertSame(0, $this->reads);
    }

    public function test_an_unresolved_manual_action_blocks_a_standing_pause(): void
    {
        $check = $this->schedule();
        $action = app(MarketingActions::class)->prepare($this->owner, $this->business, 'google_ads', ['status' => 'PAUSED'], null);
        $action->update(['status' => 'unconfirmed']);
        $check->handle(app(PlanBudgetGuard::class));
        self::assertSame('blocked', $this->props()['plan']['runs'][0]['budget_result']);
        self::assertSame('unconfirmed', $action->refresh()->status);
        self::assertSame(1, MarketingExecution::forCustomer($this->business)->count());
        Queue::assertNotPushed(ExecuteMarketingAction::class);
    }

    public function test_one_micro_above_the_limit_queues_one_pause_and_only_one_write(): void
    {
        $action = $this->queuePause();
        $this->execute($action);
        $this->execute($action);
        self::assertSame(1, $this->writes);
        self::assertSame('succeeded', $this->props()['plan']['runs'][0]['budget_result']);
        self::assertNull($action->refresh()->payload);
    }

    #[TestWith([50000000, false, 'within_limit'])]
    #[TestWith([49999999, false, 'within_limit'])]
    #[TestWith([51000000, true, 'already_paused'])]
    public function test_no_write_at_or_below_limit_or_already_paused(int $micros, bool $paused, string $result): void
    {
        $this->paused = $paused;
        $this->micros = $micros;
        $check = $this->schedule();
        $check->handle(app(PlanBudgetGuard::class));
        self::assertSame($result, $this->props()['plan']['runs'][0]['budget_result']);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        self::assertSame(0, MarketingExecution::forCustomer($this->business)->count());
    }

    public function test_rebinding_while_reading_never_targets_a_different_campaign(): void
    {
        $this->onRead = fn () => app(Destinations::class)->bind($this->business, 'google_ads', ['campaign_id' => '1234'] + self::TARGET);
        $this->schedule()->handle(app(PlanBudgetGuard::class));
        self::assertSame('blocked', AgentInvestigation::forCustomer($this->business)->sole()->budget_result);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
    }

    public function test_late_or_cross_business_check_cannot_contact_the_provider(): void
    {
        $check = $this->schedule();
        $guard = app(PlanBudgetGuard::class);
        (new CheckPlanBudget(Customer::factory()->create()->id, $check->investigationId))->handle($guard);
        self::assertSame('checking', AgentInvestigation::forCustomer($this->business)->sole()->budget_result);
        $this->travel(16)->minutes();
        $check->handle($guard);
        self::assertSame(0, $this->reads);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
    }

    public function test_pausing_the_plan_cancels_a_queued_pause_and_prevents_replay(): void
    {
        $action = $this->queuePause();
        $this->post($this->url.'/pause', ['revision' => 2])->assertSessionHasNoErrors();
        self::assertSame('cancelled', $action->refresh()->status);
        self::assertNull($action->payload);
        $this->execute($action);
        self::assertSame(0, $this->writes);
    }

    public function test_plan_revocation_at_the_last_pre_write_check_is_effective(): void
    {
        $action = $this->queuePause();
        $action->update(['status' => 'running']);
        $guard = app(MarketingActions::class);
        $guard->beforeWrite($action);
        $this->post($this->url.'/pause', ['revision' => 2])->assertSessionHasNoErrors();
        $this->expectException(ExecutionBlocked::class);
        $guard->beforeWrite($action);
    }

    #[TestWith(['permission'])]
    #[TestWith(['campaign'])]
    #[TestWith(['enable'])]
    #[TestWith(['owner'])]
    #[TestWith(['currency'])]
    public function test_worker_revalidates_scope_payload_and_owner(string $change): void
    {
        $action = $this->queuePause();
        $payload = $action->payload;
        match ($change) {
            'permission' => $this->business->agentHires()->sole()->rules()->update(['mode' => 'approval']),
            'campaign' => $action->update(['payload' => ['snapshot' => ['campaign' => '22'] + $payload['snapshot']] + $payload]),
            'enable' => $action->update(['payload' => ['input' => ['status' => 'ENABLED']] + $payload]),
            'owner' => $this->owner->forceFill(['banned_at' => now()])->save(),
            'currency' => $this->business->forceFill(['currency_code' => 'USD'])->save(),
            default => self::fail('Unknown change to the approved pause.'),
        };
        $this->execute($action);
        self::assertSame('blocked', $action->refresh()->status);
        self::assertSame(0, $this->writes);
    }

    public function test_manual_enable_also_honours_the_exact_campaign_and_plan_ceiling(): void
    {
        $this->schedule();
        $plan = MarketingPlan::forCustomer($this->business)->sole();
        $guard = app(PlanBudgetGuard::class);
        $state = ['account' => '1234567890', 'campaign' => '97531', 'currency' => 'AUD', 'micros' => 50000000];
        $guard->checkEnable($this->business, $plan, ['snapshot' => $state]);
        foreach ([['account' => '1111111111'], ['campaign' => '97532'], ['currency' => 'USD'], ['micros' => 50000001]] as $change) {
            $this->assertThrows(fn () => $guard->checkEnable($this->business, $plan, ['snapshot' => $change + $state]), ExecutionBlocked::class);
        }
    }

    public function test_active_pause_rule_rejects_the_proposed_budget_even_if_the_previous_budget_was_safe(): void
    {
        $this->schedule();
        $bound = \App\Models\MarketingDestination::forCustomer($this->business)->where('channel', 'google_ads')->sole();
        $hire = app(Destinations::class)->hire($this->business, $bound);
        self::assertNotNull($hire);
        $record = fn ($micros, $input) => app(\App\Services\AgentWork\Execution\ApprovedChanges::class)->record(
            $this->business, $this->owner, $bound, $hire, ['preview' => ['Name' => 'Campaign'], 'payload' => [
                'input' => $input, 'snapshot' => ['account' => '1234567890', 'campaign' => '97531', 'currency' => 'AUD', 'micros' => $micros],
            ]]);
        $this->assertThrows(fn () => $record(40000000, ['status' => 'BUDGET', 'daily_budget' => '50.01', 'max_daily_budget' => '100']), ExecutionBlocked::class);
        $this->assertThrows(fn () => $record(50000001, ['status' => 'BID', 'bid' => '1.50', 'max_daily_budget' => '100']), ExecutionBlocked::class);
        self::assertFalse(MarketingExecution::forCustomer($this->business)->exists());
        $action = $record(55000000, ['status' => 'BUDGET', 'daily_budget' => '50.00', 'max_daily_budget' => '100']);
        self::assertSame('review', $action->status);
        self::assertSame(0, $this->writes);
    }
}
