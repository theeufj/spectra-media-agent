<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Jobs\RunAgentFollowUp;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionChannel;
use App\Services\AgentWork\Execution\WordPressPage;
use App\Services\AgentWork\Marketing\MarketingManager;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MarketingPlanApprovalsTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private User $owner;

    private MarketingPlan $plan;

    private AgentHire $hire;

    private AgentInvestigation $run;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'passport.private_key' => null, 'passport.public_key' => null]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->hire = $this->business->refresh()->agentHires()->sole();
        $team = [$this->hire->uuid.':'.$this->hire->scope_version];
        $this->plan = MarketingPlan::create([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id,
            'status' => 'active', 'revision' => 1, 'team' => $team, 'timezone' => 'Australia/Sydney',
            'settings' => ['objective' => 'Increase bookings', 'period' => 'monthly', 'goal' => 'overview',
                'weekday' => 1, 'hour' => 9, 'promotions' => [], 'channels' => [],
                'budget_cents' => null, 'margin_bps' => null, 'currency' => $this->business->billingCurrency(),
                'modes' => ['seo_auditor' => 'automatic']],
        ]);
        $manager = app(MarketingManager::class);
        $this->run = $manager->schedule($this->owner, $this->business, $this->plan, [
            'goal' => 'overview', 'focus' => 'Check visibility', 'date' => now()->toDateString(),
        ], $manager->roster($this->business, collect([$this->hire])));
        $work = app(AgentWork::class);
        $item = $this->hire->workItems()->sole();
        $claim = $work->claim($this->business->id, $this->hire->id, $item->id);
        $this->assertTrue($work->complete($claim, fn () => [
            'title' => 'SEO check', 'summary' => 'SEO review', 'metrics' => [],
            'findings' => [['title' => 'Search description', 'severity' => 'warning']],
        ]));
        $this->url = route('agents.follow-ups.show', [$this->business, $this->run]);
        Queue::fake();
    }

    private function selection(): array
    {
        $props = $this->get($this->url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')->viewData('page')['props'];
        $this->assertNull($props['client']);
        $this->assertSame(route('agents.marketing-plan.show', $this->business), $props['workspaceUrl']);
        $this->assertSame('completed', $props['brief']['status']);
        $this->assertSame(['seo_auditor'], array_column($props['brief']['tasks'], 'role'));
        $this->assertSame($this->url, $props['brief']['owner_review_url']);
        $this->assertSame('awaiting_approval', $props['brief']['priorities'][0]['follow_up']['status']);
        Queue::assertNotPushed(RunAgentFollowUp::class);

        return ['selections' => [$props['brief']['priorities'][0]['follow_up']['selection']]];
    }

    public function test_plan_review_requires_the_original_owner_and_active_version_even_with_a_valid_selection(): void
    {
        $input = $this->selection();
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->get($this->url)->assertNotFound();
        $this->post($this->url, $input)->assertNotFound();
        $this->actingAs($this->owner);
        $this->plan->update(['status' => 'paused']);
        $this->get($this->url)->assertNotFound();
        $this->post($this->url, $input)->assertNotFound();
        $this->plan->update(['status' => 'active', 'revision' => 2]);
        $this->post($this->url, $input)->assertNotFound();
        $this->assertDatabaseCount('agent_follow_ups', 0);
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_a_recent_decline_reaches_the_review_queue_and_changes_the_next_check(): void
    {
        $item = $this->hire->workItems()->sole();
        $event = $item->events()->where('event', 'plan_created')->sole();
        $snapshot = $event->evidence;
        $snapshot['actions'][0] = [
            'status' => 'implemented', 'metric' => 'Search clicks', 'baseline' => '21', 'current' => '0', 'outcome' => 'worsened',
        ] + $snapshot['actions'][0];
        $event->update(['evidence' => $snapshot]);
        $url = route('agents.marketing-plan.show', $this->business);
        $plan = $this->get($url)->assertOk()->viewData('page')['props']['plan'];
        $this->assertSame('Search clicks', $plan['queue'][0]['metric']);
        $this->assertSame('0', $plan['queue'][0]['current']);
        $this->assertSame('21', $plan['queue'][0]['baseline']);
        $this->assertStringContainsString('Recheck a declining result', $plan['calendar'][0]['focus']);
        $this->travel(9)->days();
        $later = $this->get($url)->assertOk()->viewData('page')['props']['plan'];
        $this->assertStringNotContainsString('Recheck a declining result', $later['calendar'][0]['focus']);
    }

    public function test_missing_imports_and_outdated_checks_never_count_as_usable_reports(): void
    {
        $url = route('agents.marketing-plan.show', $this->business);
        $item = $this->hire->workItems()->sole();
        $item->events()->where('event', 'completed')->sole()->update([
            'evidence' => ['findings' => [['title' => 'Could not read Search Console']]],
        ]);
        $plan = $this->get($url)->assertOk()->viewData('page')['props']['plan'];
        $this->assertSame(0, $plan['summary']['completed']);
        $this->assertSame(1, $plan['summary']['attention']);
        $this->assertSame(1, $plan['runs'][0]['incomplete']);
        $this->assertSame(0, $plan['runs'][0]['completed']);
        $this->assertSame([], $plan['queue']);
        $this->travel(8)->days();
        $history = $this->get($url)->assertOk()->viewData('page')['props']['plan']['runs'];
        $this->assertSame('archived', $history[0]['status']);
        $this->assertSame(1, $history[0]['outdated']);
    }

    public function test_pending_review_cannot_outlive_changed_permissions_even_with_the_same_scope_version(): void
    {
        $input = $this->selection();
        $this->hire->rules()->update(['mode' => 'approval']);
        $this->get($this->url)->assertNotFound();
        $this->post($this->url, $input)->assertNotFound();
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_no_portal_or_mcp_authority_is_inferred_from_plan_access(): void
    {
        config(['passport.private_key' => 'unused', 'passport.public_key' => 'unused']);
        $manager = app(MarketingManager::class);
        $connections = app(Connections::class);
        $grant = $connections->issueToken($this->owner, $this->business, [$this->hire->uuid], 'Test', 1, true)['connection'];
        $this->assertNull($manager->answer($grant, $this->run->uuid));
        $this->assertNull($manager->shared($this->business, $connections->hires($this->business, $grant)));
        $portal = $manager->start($this->owner, $this->business, ['goal' => 'overview', 'team' => $this->plan->team]);
        $url = route('agents.follow-ups.show', [$this->business, $portal]);
        $this->get($url)->assertNotFound();
        $this->post($url, $this->selection())->assertNotFound();
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_agent_access_change_cancels_queued_work_without_contacting_a_provider(): void
    {
        $this->post($this->url, $this->selection())->assertSessionHasNoErrors();
        $this->hire->increment('scope_version');
        $task = AgentFollowUp::sole();
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('cancelled', $task->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_pause_during_a_follow_up_discards_the_result(): void
    {
        $this->post($this->url, $this->selection())->assertSessionHasNoErrors();
        Http::fake(function () {
            $this->plan->update(['status' => 'paused']);

            return Http::response('<h1>Do not save this draft</h1>');
        });
        $task = AgentFollowUp::sole();
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        Http::assertSentCount(1);
        $this->assertSame('cancelled', $task->refresh()->status);
        $this->assertNull($task->result);
    }

    public function test_selected_work_runs_once_and_a_separate_live_approval_is_blocked_if_the_plan_changes(): void
    {
        $input = $this->selection();
        $this->post($this->url, $input)->assertSessionHasNoErrors()->assertRedirect($this->url);
        $this->post($this->url, $input)->assertSessionHasNoErrors();
        Queue::assertPushed(RunAgentFollowUp::class, 1);
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Book repairs</h1><p>Choose a time.</p>')]);
        $task = AgentFollowUp::sole();
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('completed', $task->refresh()->status);
        $this->assertDatabaseCount('marketing_executions', 0);

        app(Destinations::class)->bind($this->business, 'wordpress', [
            'page_id' => 42, 'host' => '1.1.1.1', 'username' => 'ops', 'application_password' => 'test-secret',
        ]);
        $driver = new class implements ExecutionChannel
        {
            public function prepare(Customer $business, array $binding, array $input): array
            {
                return ['preview' => ['Title' => $input['title']], 'payload' => $input];
            }

            public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
            {
                throw new \LogicException('No write should occur.');
            }
        };
        app()->bind(WordPressPage::class, fn () => $driver);
        $row = $this->get($this->url)->assertOk()->viewData('page')['props']['brief']['priorities'][0];
        $this->assertSame('completed', $row['follow_up']['status']);
        $this->assertTrue($this->get($row['action_url'])->assertOk()->viewData('page')['props']['context']['from_plan']);
        $this->post(route('agents.execution.preview', $this->business), [
            'channel' => 'wordpress', 'task' => $task->uuid, 'input' => ['title' => 'Book repairs'],
        ])->assertSessionHasNoErrors();
        $action = MarketingExecution::sole();
        $this->assertSame('review', $action->status);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->post(route('agents.execution.decide', [$this->business, $action]), [
            'decision' => 'approve', 'confirm' => true,
        ])->assertSessionHasNoErrors();
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        $this->plan->increment('revision');
        app()->call([new ExecuteMarketingAction($this->business->id, $action->id), 'handle']);
        $this->assertSame('blocked', $action->refresh()->status);
    }
}
