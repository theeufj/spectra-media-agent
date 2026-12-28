<?php

namespace Tests\Feature;

use App\Jobs\RunAgentFollowUp;
use App\Jobs\RunAgentWork;
use App\Jobs\RunMarketingPlan;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentFollowUp;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Marketing\MarketingPlans;
use App\Services\AgentWork\Marketing\PlanCalendar;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\WorkspaceInvitations;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MarketingPlanTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGINAL_TEAM = [
        'seo_auditor', 'tag_manager', 'conversion_manager', 'reporting_analyst',
        'paid_media_manager', 'competitor_analyst', 'ad_creative_producer',
    ];

    private Customer $business;

    private User $owner;

    private string $url;

    private array $refs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-03 12:00', 'Australia/Sydney')->utc());
        config(['agent_work.enabled' => true, 'services.google.credentials_path' => null, 'services.openrouter.api_key' => null, 'services.xai.api_key' => null]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, self::ORIGINAL_TEAM);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh();
        $this->url = route('agents.marketing-plan.show', $this->business);
        $this->refs = collect($this->props()['agents'])->where('available', true)->pluck('ref', 'role')->all();
        Queue::fake();
    }

    private function props(): array
    {
        return $this->get($this->url)->assertOk()->viewData('page')['props'];
    }

    private function input(): array
    {
        return ['revision' => 0, 'objective' => 'More qualified repair bookings', 'goal' => 'overview', 'period' => 'monthly',
            'offer' => 'Mobile repairs', 'budget' => '3000.01', 'margin_percent' => '40', 'weekday' => 1, 'hour' => 9,
            'team' => array_values($this->refs), 'promotions' => [['date' => '2027-01-12', 'title' => 'Summer service week']]];
    }

    private function activate(array $changes = []): MarketingPlan
    {
        $this->post($this->url, $changes + $this->input())->assertSessionHasNoErrors()->assertRedirect($this->url);
        $this->post($this->url.'/activate', ['revision' => 1])->assertSessionHasNoErrors()->assertRedirect($this->url);

        return MarketingPlan::forCustomer($this->business)->sole();
    }

    private function tick(MarketingPlan $plan): void
    {
        (new RunMarketingPlan($plan->customer_id, $plan->id, $plan->revision))->handle(app(MarketingPlans::class));
    }

    private function share(string $tool, array $input): void
    {
        $this->post(route('agents.tools.share', [$this->business, $tool]), $input + [
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, $tool), 'consent' => true,
        ])->assertSessionHasNoErrors();
    }

    public function test_full_week_runs_all_seven_jobs_then_offers_private_content_and_prioritised_follow_ups_once(): void
    {
        Http::fake([
            'https://1.1.1.1/shop' => Http::response('<html><head><title>Bicycle service</title></head><body><h1>Repairs</h1></body></html>'),
            'https://8.8.8.8/shop' => Http::response('<html><body><h1>Mobile bicycle servicing</h1></body></html>'),
        ]);
        $this->share('competitor', ['competitor_url' => 'https://8.8.8.8/shop']);
        $this->share('events', ['events_csv' => "source,reference\nprovider,anonymous1\nwebsite,anonymous2"]);
        $this->share('budget', ['daily_budget' => '100']);
        $this->share('performance', ['performance_csv' => "date,spend,clicks,conversions\n2027-01-02,75.20,25,2"]);
        $this->share('brief', ['brief' => 'Bicycle repairs']);
        $team = collect($this->props()['agents'])->where('available', true)->pluck('ref')->all();
        $this->assertCount(7, $team);
        // Finish onboarding work before a new weekly investigation.
        $work = app(AgentWork::class);
        $finish = function () use ($work) {
            foreach (AgentWorkItem::forCustomer($this->business)->where('status', 'queued')->get() as $item) {
                (new RunAgentWork($this->business->id, $item->agent_hire_id, $item->id))->handle($work, app(AgentCatalogue::class));
                $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));
            }
        };
        $finish();
        Queue::fake();
        $plan = $this->activate(['period' => 'quarterly', 'team' => $team, 'channels' => ['facebook', 'instagram', 'google_business_profile']]);
        $view = $this->props()['plan'];
        $this->assertGreaterThanOrEqual(12, count($view['calendar']));
        $this->assertSame('creative', $view['calendar'][1]['goal']);
        $this->assertStringContainsString('Summer service week', $view['calendar'][1]['focus']);
        $this->tick($plan);
        $this->assertSame(0, $plan->runs()->count());
        $this->travelTo($plan->next_at);
        (new DispatchAgentWork)->handle($work, app(AgentCatalogue::class));
        Queue::assertPushed(RunMarketingPlan::class, 1);
        $this->tick($plan);
        $this->tick($plan);
        $run = $plan->runs()->sole();
        $this->assertSame('2027-01-04', $run->planned_for);
        $this->assertFalse($run->share_with_ai);
        $this->assertCount(7, array_unique(array_filter(array_column($run->delegations, 'work_uuid'))));
        Queue::assertPushed(RunAgentWork::class, 7);
        $this->assertSame('running', $this->props()['plan']['runs'][0]['status']);
        $this->assertSame(0, ContentPost::count());
        $finish();
        Queue::fake();
        RunMarketingPlan::dispatchDue();
        Queue::assertPushed(RunMarketingPlan::class, 1);
        $this->tick($plan);
        $this->tick($plan);
        $this->assertSame(3, ContentPost::forCustomer($this->business)->whereNull('publish_at')->count());
        $this->assertSame(0, MarketingExecution::count());
        $result = $this->props()['plan'];
        $this->assertSame(7, $result['runs'][0]['completed']);
        $this->assertSame(1, $result['summary']['completed']);
        $this->assertGreaterThan(0, $result['summary']['awaiting']);
        $this->assertContains('drafted', $result['runs'][0]['content_results']);
        $this->get($result['runs'][0]['review_url'])->assertOk();
        $workspace = $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page')['props'];
        $this->assertSame($result['runs'][0]['review_url'], $workspace['manager']['investigations'][0]['owner_review_url']);
        // All seven jobs finished, but the one-day export cannot support a weekly decision.
        $this->assertSame('repair', $workspace['manager']['investigations'][0]['weekly']['kind']);
        $this->assertSame('2027-01-10T22:00:00Z', $result['next_at']);
        $this->assertFalse($result['can_run']);
        Queue::fake();
        RunMarketingPlan::dispatchDue();
        Queue::assertNothingPushed();
    }

    private function permission(string $role, string $key): string
    {
        $agent = collect($this->props()['agents'])->firstWhere('role', $role);

        return collect($agent['actions'])->firstWhere('key', $key)['id'];
    }

    private function automate(array $ids, int $limit = 5, array $settings = [], ?array $team = null): MarketingPlan
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $this->post($this->url, ['team' => $team ?? array_values($this->refs),
            'automation' => ['actions' => $ids, 'max_follow_ups' => $limit] + $settings] + $this->input())->assertSessionHasNoErrors();
        $this->post($this->url.'/activate', ['revision' => 1])->assertSessionHasErrors('approve_automatic');
        $this->post($this->url.'/activate', ['revision' => 1, 'approve_automatic' => true])->assertSessionHasNoErrors();
        $plan = MarketingPlan::forCustomer($this->business)->sole();
        $this->travelTo($plan->next_at);
        Queue::fake();
        $this->tick($plan);
        $this->assertSame('waiting', $plan->runs()->sole()->automation_status);

        return $plan;
    }

    private function completeReport(string $role, array $metrics = [], array $warnings = [], array $copy = []): AgentWorkItem
    {
        $hire = $this->business->agentHires()->where('role', $role)->sole();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $work = app(AgentWork::class);
        $attempt = $work->claim($this->business->id, $hire->id, $item->id);
        $this->assertTrue($work->complete($attempt, fn () => [
            'title' => 'Weekly check', 'summary' => 'Test period',
            'metrics' => collect($metrics)->map(fn ($value, $label) => compact('label', 'value'))->values()->all(),
            'findings' => [
                ...array_map(fn ($title) => ['title' => $title, 'severity' => 'warning'], $warnings),
                ...collect($copy)->map(fn ($detail, $title) => compact('title', 'detail') + ['severity' => 'info'])->values()->all(),
            ],
        ]));

        return $item->refresh();
    }

    public function test_standing_orders_execute_seven_specialists_once_without_approving_implementation_or_writes(): void
    {
        $this->share('competitor', ['competitor_url' => 'https://8.8.8.8/shop']);
        $this->share('events', ['events_csv' => "source,reference\nprovider,anonymous1\nwebsite,anonymous2"]);
        $this->share('budget', ['daily_budget' => '100']);
        $this->share('performance', ['performance_csv' => "date,spend,clicks,conversions\n2027-01-02,0.00,0,0"]);
        $this->share('brief', ['brief' => 'Mobile bicycle repairs']);
        $agents = collect($this->props()['agents']);
        $this->assertCount(7, $agents->filter(fn ($agent) => $agent['actions']));
        $plan = $this->automate($agents->pluck('actions')->flatten(1)->pluck('id')->all(), 20, [], $agents->pluck('ref')->all());
        $this->completeReport('tag_manager', ['Tag IDs' => '0']);
        $this->completeReport('conversion_manager', ['Missing website event' => '1', 'Website only' => '1']);
        $this->completeReport('reporting_analyst', ['Google Ads activity' => 'No recorded activity']);
        $this->completeReport('paid_media_manager', ['Spend' => '0.00']);
        $this->completeReport('competitor_analyst', ['Changed signals' => '1']);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->tick($plan);
        Queue::assertNotPushed(RunAgentFollowUp::class);
        $this->completeReport('ad_creative_producer', ['Headlines' => '2', 'Descriptions' => '1'], [], [
            'Headline 1' => 'Mobile bicycle repairs', 'Headline 2' => 'Book bicycle repairs', 'Description 1' => 'Choose a time.',
        ]);
        RunMarketingPlan::dispatchDue();
        Queue::assertPushed(RunMarketingPlan::class, 1);
        $this->tick($plan);
        $this->tick($plan);
        $run = $plan->runs()->sole();
        $this->assertSame('processed', $run->automation_status);
        $this->assertSame(9, $run->automation_results['assigned']);
        Queue::assertPushed(RunAgentFollowUp::class, 9);
        $tasks = AgentFollowUp::forCustomer($this->business)->where('automatic', true)->get();
        $this->assertCount(7, $tasks->pluck('agent_work_item_id')->unique());
        config(['browsershot.renderer_url' => 'https://renderer.test', 'browsershot.renderer_token' => 'private']);
        Http::fake([
            'https://1.1.1.1/shop' => Http::response('<h1>Mobile bicycle repairs</h1><p>Choose a time.</p>'),
            'https://8.8.8.8/shop' => Http::response('<h1>Rival</h1>'),
            'https://renderer.test/render' => Http::response(['result' => '<body><h1>Mobile bicycle repairs</h1></body>']),
        ]);
        $this->app['auth']->forgetGuards();
        foreach ($tasks as $task) {
            $job = new RunAgentFollowUp($this->business->id, $task->id);
            app()->call([$job, 'handle']);
            app()->call([$job, 'handle']);
            $this->assertContains($task->refresh()->status, ['completed', 'needs_input'], $task->step);
            $this->assertNotEmpty($task->result['summary']);
            $item = AgentWorkItem::findOrFail($task->agent_work_item_id);
            $this->assertSame(1, $item->events()->where('event', 'follow_up_running')->where('evidence->step', $task->step)->count());
            $this->assertSame(1, ActionPlans::snapshot($item)['revision']);
        }
        $this->actingAs($this->owner);
        $view = $this->props()['plan'];
        $this->assertSame(9, $view['runs'][0]['automation']['assigned']);
        $this->assertCount(9, array_filter($view['queue'], fn ($row) => $row['automatic']));
        $this->assertSame(0, $view['summary']['awaiting']);
        $this->assertSame(0, ContentPost::count());
        $this->assertSame(0, MarketingExecution::count());
        Queue::fake();
        RunMarketingPlan::dispatchDue();
        Queue::assertNothingPushed();
    }

    public function test_two_weeks_delegate_once_per_new_observation_and_reject_a_racing_manual_approval(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], team: [$this->refs['seo_auditor']]);
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Mobile bicycle repairs</h1><p>Choose a time.</p>')]);
        for ($week = 1; $week <= 2; $week++) {
            if ($week === 2) {
                $this->travelTo($plan->refresh()->next_at);
                $this->tick($plan);
            }
            $item = $this->completeReport('seo_auditor', [], ['Search description']);
            $url = $this->props()['plan']['runs'][0]['review_url'];
            $steps = $this->get($url)->assertOk()->viewData('page')['props']['brief']['priorities'];
            $selection = collect($steps)->firstWhere('role', 'seo_auditor')['follow_up']['selection'];
            $this->app['auth']->forgetGuards();
            $this->tick($plan);
            $this->tick($plan);
            $task = AgentFollowUp::where('agent_work_item_id', $item->id)->sole();
            $this->assertTrue($task->automatic);
            $this->actingAs($this->owner)->post($url, ['selections' => [$selection]])->assertSessionHasErrors('selections');
            app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
            $this->assertSame('completed', $task->refresh()->status);
            $this->assertSame(0, $item->events()->where('event', 'plan_reviewed')->count());
        }
        Queue::assertPushed(RunAgentFollowUp::class, 2);
        $this->assertSame(2, $plan->runs()->where('automation_status', 'processed')->count());
    }

    public function test_missing_imports_never_trigger_a_check_even_with_an_eligible_recommendation(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], team: [$this->refs['seo_auditor']]);
        $this->completeReport('seo_auditor', [], ['Search description', 'Could not read Search Console']);
        $this->tick($plan);
        $this->assertSame(1, $this->props()['plan']['runs'][0]['incomplete']);
        $this->assertSame(0, $plan->runs()->sole()->automation_results['assigned']);
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_expired_investigations_do_not_delegate_after_scheduler_downtime(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], team: [$this->refs['seo_auditor']]);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->travel(1)->day();
        $this->tick($plan);
        $this->assertSame('expired', $plan->runs()->sole()->automation_status);
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_a_revoked_permission_stops_queued_work_before_the_next_scheduled_check(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], team: [$this->refs['seo_auditor']]);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->tick($plan);
        $task = AgentFollowUp::sole();
        $this->business->agentHires()->where('role', 'seo_auditor')->sole()->rules()->update(['mode' => 'approval']);
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('cancelled', $task->refresh()->status);
        $this->assertNull($task->result);
        Http::assertNothingSent();
        $this->tick($plan);
        $this->assertSame('blocked', $plan->refresh()->status);
    }

    public function test_owner_can_limit_the_priority_batch_then_choose_the_rest_manually(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet'), $this->permission('tag_manager', 'check_installation')], 1, ['blocked_terms' => ['express']]);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->completeReport('tag_manager', ['Tag IDs' => '0']);
        $this->tick($plan);
        $task = AgentFollowUp::sole();
        $this->assertSame('check_installation', $task->step);
        $this->assertTrue($task->automatic);
        $props = $this->props()['plan'];
        $this->assertSame(1, $props['summary']['awaiting']);
        $queued = collect($props['queue'])->firstWhere('status', 'awaiting_approval');
        $this->assertStringContainsString('limit', $queued['reason']);
        $review = $props['runs'][0]['review_url'];
        $steps = $this->get($review)->viewData('page')['props']['brief']['priorities'];
        $manual = collect($steps)->firstWhere('role', 'seo_auditor')['follow_up'];
        $this->post($review, ['selections' => [$manual['selection']]])->assertSessionHasNoErrors();
        $this->tick($plan);
        Queue::assertPushed(RunAgentFollowUp::class, 2);
        $manualTask = AgentFollowUp::where('automatic', false)->sole();
        $this->assertSame('search_snippet', $manualTask->step);
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Express bicycle repairs</h1><p>Choose a time.</p>')]);
        app()->call([new RunAgentFollowUp($this->business->id, $manualTask->id), 'handle']);
        $this->assertSame('needs_input', $manualTask->refresh()->status);
        $this->assertStringContainsString('brand', $manualTask->result['summary']);
        $this->assertStringNotContainsString('Express bicycle', json_encode($manualTask->result));
    }

    public function test_ineligible_or_unselected_tasks_and_conflicting_brand_rules_fail_closed(): void
    {
        $id = $this->permission('seo_auditor', 'search_snippet');
        $this->post($this->url, ['automation' => ['actions' => [$id]], 'team' => [$this->refs['tag_manager']]] + $this->input())
            ->assertSessionHasErrors('automation');
        foreach ([
            ['actions' => [str_repeat('0', 64)]], ['actions' => [$id], 'publish' => true],
            ['actions' => [$id], 'max_follow_ups' => 0], ['actions' => [$id], 'max_follow_ups' => 21],
            ['blocked_terms' => ['FREE'], 'required_terms' => ['free trial']],
        ] as $settings) {
            $this->post($this->url, ['automation' => $settings] + $this->input())->assertSessionHasErrors();
        }
        $this->business->agentHires()->where('role', 'seo_auditor')->sole()->rules()->update(['mode' => 'approval']);
        $this->post($this->url, ['automation' => ['actions' => [$id]]] + $this->input())->assertSessionHasErrors('automation');
        $this->assertSame(0, MarketingPlan::count());
    }

    public function test_job_rechecks_the_exact_standing_permission_and_withholds_blocked_copy(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], 1, ['blocked_terms' => ['express']], [$this->refs['seo_auditor']]);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->tick($plan);
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Express bicycle repairs</h1><p>Choose a time.</p>')]);
        $task = AgentFollowUp::sole();
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('needs_input', $task->refresh()->status);
        $this->assertSame(1, $this->props()['plan']['summary']['attention']);
        $this->assertStringContainsString('brand', $task->result['summary']);
        $this->assertStringNotContainsString('Express bicycle', json_encode($task->result));
    }

    public function test_pausing_revokes_queued_authority_and_resuming_requires_confirmation(): void
    {
        $plan = $this->automate([$this->permission('seo_auditor', 'search_snippet')], team: [$this->refs['seo_auditor']]);
        $this->completeReport('seo_auditor', [], ['Search description']);
        $this->tick($plan);
        $task = AgentFollowUp::sole();
        $this->post($this->url.'/pause', ['revision' => 2])->assertSessionHasNoErrors();
        $this->post($this->url.'/activate', ['revision' => 3])->assertSessionHasErrors('approve_automatic');
        $this->post($this->url.'/activate', ['revision' => 3, 'approve_automatic' => true])->assertSessionHasNoErrors();
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('cancelled', $task->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_draft_is_inert_encrypted_and_requires_review_of_exact_team_and_revision(): void
    {
        $initial = $this->props();
        $this->assertNull($initial['plan']);
        $this->post($this->url, $this->input())->assertSessionHasNoErrors();
        $draft = $this->props()['plan'];
        $this->assertSame('draft', $draft['status']);
        $this->assertNull($draft['next_at']);
        $this->assertSame('3000.01', $draft['settings']['budget']);
        $this->assertSame('40.00', $draft['settings']['margin_percent']);
        $this->assertStringContainsString('7500.03', $draft['insights'][0]);
        $this->assertStringNotContainsString('Mobile repairs', DB::table('marketing_plans')->value('settings'));
        $this->post($this->url.'/activate', ['revision' => 0])->assertSessionHasErrors('revision');
        $this->business->agentHires()->where('role', 'tag_manager')->increment('scope_version');
        $this->post($this->url.'/activate', ['revision' => 1])->assertSessionHasErrors('team');
        $this->assertSame(0, AgentInvestigation::count());
        Queue::assertNothingPushed();
    }

    public function test_private_early_run_is_idempotent_and_does_not_remove_or_expand_ai_sharing(): void
    {
        $this->post(route('agents.investigations.store', $this->business), [
            'request_id' => (string) \Illuminate\Support\Str::uuid(), 'goal' => 'overview', 'team' => array_values($this->refs), 'share_with_ai' => true,
        ])->assertSessionHasNoErrors();
        $original = AgentInvestigation::sole();
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $input = ['revision' => $plan->revision, 'next_at' => $plan->next_at->toIso8601ZuluString()];
        $this->post($this->url.'/run', $input)->assertSessionHasNoErrors();
        $this->post($this->url.'/run', $input)->assertSessionHasErrors('next_at');
        $this->assertTrue($original->refresh()->share_with_ai);
        $run = $plan->runs()->sole();
        $this->assertFalse($run->share_with_ai);
        $this->assertSame('excluded', $run->delegations['tag_manager']['status']);
        $this->assertTrue($run->delegations['seo_auditor']['reused']);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $this->assertSame(1, $plan->runs()->count());
        $this->post($this->url.'/pause', ['revision' => 2])->assertSessionHasNoErrors();
        $this->assertSame('paused', $plan->refresh()->status);
        $this->assertNull($plan->next_at);
        $this->assertSame('queued', AgentWorkItem::where('uuid', $run->delegations['seo_auditor']['work_uuid'])->sole()->status);
        $this->post($this->url.'/activate', ['revision' => 3])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-11', $plan->refresh()->next_at->setTimezone($plan->timezone)->toDateString());
    }

    public function test_pause_cancels_only_plan_work_and_edit_requires_reactivation(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $plan = $this->activate();
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $this->assertSame(2, AgentWorkItem::where('status', 'queued')->count());
        $this->post($this->url, ['revision' => 2, 'objective' => 'New priorities'] + $this->input())->assertSessionHasNoErrors();
        $this->assertSame('draft', $plan->fresh()->status);
        $this->assertSame(0, AgentWorkItem::where('status', 'queued')->count());
        $this->travel(10)->days();
        $this->tick($plan);
        $this->assertSame(1, $plan->runs()->count());
    }

    public function test_restricted_permissions_remain_pending_and_changed_access_stops_recurring_work(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $hire->rules()->update(['mode' => 'approval']);
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $this->assertSame('awaiting_approval', $this->props()['plan']['queue'][0]['status']);
        $hire->increment('scope_version');
        $this->travel(7)->days();
        $this->tick($plan);
        $this->assertSame('blocked', $plan->refresh()->status);
        $this->assertNull($plan->next_at);
        Queue::assertNotPushed(RunAgentWork::class);
    }

    public function test_rejects_malformed_settings_and_cross_business_access_and_stops_if_owner_loses_access(): void
    {
        $this->post($this->url, ['margin_percent' => '101', 'hour' => 24, 'budget' => '1.001', 'promotions' => [['title' => '', 'date' => '2027-02-30']]] + $this->input())
            ->assertSessionHasErrors(['hour', 'budget', 'margin_percent', 'promotions.0.title', 'promotions.0.date']);
        $this->post($this->url, ['channels' => ['facebook']] + $this->input())->assertSessionHasErrors('channels');
        $this->post($this->url, ['team' => ['another business']] + $this->input())->assertSessionHasErrors('team');
        $plan = $this->activate();
        $this->actingAs(User::factory()->create())->get($this->url)->assertNotFound();
        $this->post($this->url.'/pause', ['revision' => 2])->assertNotFound();
        $this->business->users()->detach($this->owner);
        $this->app['auth']->forgetGuards();
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $this->assertSame('blocked', $plan->refresh()->status);
        $this->assertSame(0, $plan->runs()->count());
    }

    public function test_dst_and_downtime_do_not_move_the_local_weekday_or_replay_missed_weeks(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-03-25 13:00', 'Australia/Sydney')->utc());
        $plan = $this->activate();
        $this->assertSame('2027-03-28T22:00:00Z', $plan->next_at->toIso8601ZuluString());
        $calendar = app(PlanCalendar::class);
        $this->assertSame('2027-04-04T23:00:00Z', $calendar->next($plan, $plan->next_at)->toIso8601ZuluString());
        $this->travel(25)->days();
        $this->tick($plan);
        $this->tick($plan);
        $this->assertSame('2027-04-19', $plan->runs()->sole()->planned_for);
        $this->assertTrue($plan->refresh()->next_at->isFuture());
    }

    public function test_owner_replacement_requires_a_new_plan_and_never_exposes_the_old_brief_or_authority(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $hire->rules()->update(['mode' => 'approval']);
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $request = $hire->workItems()->where('status', 'awaiting_approval')->sole();
        $next = User::factory()->create();
        $this->business->users()->attach($next, ['role' => 'owner']);
        $this->actingAs($next);
        $props = $this->props();
        $this->assertTrue($props['otherOwner']);
        $this->assertNull($props['plan']);
        $this->assertNull($props['replacementRevision']);
        $this->post(route('agents.decide', [$this->business, $request]), ['decision' => 'approve', 'approve' => true])->assertNotFound();
        $this->post($this->url, ['revision' => 2] + $this->input())->assertNotFound();
        $this->business->users()->detach($this->owner);
        $props = $this->props();
        $this->assertSame(2, $props['replacementRevision']);
        $this->assertNull($props['plan']);
        $this->post($this->url, ['revision' => 2, 'objective' => 'New owner'] + $this->input())->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $request->refresh()->status);
        $this->assertSame('draft', $plan->refresh()->status);
        $this->assertSame($next->id, $plan->user_id);
        $this->assertSame([], $this->props()['plan']['runs']);
    }

    public function test_plan_detects_a_changed_approval_mode_before_activation_and_at_worker_start(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $hire->rules()->update(['mode' => 'approval']);
        $this->assertTrue($this->props()['plan']['access_changed']);
        $this->assertNull(app(AgentWork::class)->claim($this->business->id, $hire->id, $item->id));
        $this->assertSame('cancelled', $item->refresh()->status);
    }

    public function test_a_plan_after_the_agents_weekly_check_reuses_that_days_report(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $this->travelTo($plan->next_at->subMinutes(30));
        $hire->next_run_at = now()->toImmutable();
        $hire->save();
        $work = app(AgentWork::class);
        $item = $work->due($hire);
        $this->assertNotNull($item);
        $claim = $work->claim($this->business->id, $hire->id, $item->id);
        $this->assertTrue($work->complete($claim, fn () => [
            'title' => 'SEO check', 'summary' => 'SEO review', 'metrics' => [], 'findings' => [],
        ]));
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $ref = $plan->runs()->sole()->delegations['seo_auditor'];
        $this->assertTrue($ref['reused']);
        $this->assertSame($item->uuid, $ref['work_uuid']);
        Queue::assertNotPushed(RunAgentWork::class);
    }

    public function test_a_weekly_check_after_the_plan_reuses_complete_work_for_that_day_only(): void
    {
        AgentWorkItem::forCustomer($this->business)->update(['status' => 'cancelled']);
        $hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']]]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $this->assertStringStartsWith('plan:', $item->request_key);
        $work = app(AgentWork::class);
        $claim = $work->claim($this->business->id, $hire->id, $item->id);
        $this->assertTrue($work->complete($claim, fn () => [
            'title' => 'SEO check', 'summary' => 'SEO review', 'metrics' => [], 'findings' => [],
        ]));
        $this->travel(30)->minutes();
        $hire->next_run_at = now()->toImmutable();
        $hire->save();
        $this->assertNull($work->due($hire));
        $this->assertTrue($hire->refresh()->next_run_at->isFuture());
        $this->travelTo($hire->next_run_at);
        $this->assertNotNull($work->due($hire));
    }

    public function test_recurring_decision_follows_the_plan_across_rotating_goals_and_never_treats_acceptance_as_a_result(): void
    {
        $plan = $this->activate(['team' => [$this->refs['seo_auditor']], 'promotions' => []]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $this->completeReport('seo_auditor', ['Critical findings' => '2']);
        $latest = fn () => $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page')['props']['manager']['investigations'][0];
        $first = $latest();
        $this->assertSame('overview', $first['goal']);
        $this->post(route('agents.investigations.decide', [$this->business, $first['uuid']]), [
            'selection' => $first['weekly']['selection'], 'choice' => 'accept', 'assignee' => 'Alex', 'due' => '2027-01-09',
        ])->assertSessionHasNoErrors();
        $this->travelTo($plan->refresh()->next_at);
        $this->tick($plan);
        $this->completeReport('seo_auditor', ['Critical findings' => '1', 'Images missing alt' => '3']);
        $second = $latest();
        $this->assertSame('visibility', $second['goal']);
        $this->assertSame('Accepted. Completion has not been recorded.', $second['weekly']['previous']['reason']);
        $this->assertNull($second['weekly']['previous']['outcome']);
        $this->assertSame('image_descriptions', $second['weekly']['key']);
        $this->post(route('agents.investigations.decide', [$this->business, $second['uuid']]), [
            'selection' => $second['weekly']['selection'], 'choice' => 'decline',
        ])->assertSessionHasNoErrors();
        $this->assertSame('dismissed', $latest()['weekly']['status']);
        Queue::assertNotPushed(RunAgentFollowUp::class);
    }

    public function test_one_specialist_rotates_only_through_work_they_can_do(): void
    {
        $this->activate(['team' => [$this->refs['seo_auditor']], 'promotions' => []]);
        $calendar = $this->props()['plan']['calendar'];
        $this->assertSame('overview', $calendar[0]['goal']);
        $this->assertSame('2027-02-01', $calendar[4]['date']);
        $this->assertSame('overview', $calendar[4]['goal']);
        foreach (array_slice($calendar, 1, 3) as $round) {
            $this->assertSame('visibility', $round['goal']);
            $this->assertSame(['seo_auditor'], $round['roles']);
            $this->assertStringContainsString('search visibility', $round['focus']);
        }
    }

    public function test_a_worsening_measurement_reprioritises_a_week_without_adding_a_role(): void
    {
        $plan = $this->activate(['goal' => 'visibility', 'promotions' => []]);
        $this->travelTo($plan->next_at);
        $this->tick($plan);
        $plan->refresh();
        $calendar = app(PlanCalendar::class);
        $roles = array_keys($this->refs);
        $this->assertSame('visibility', $calendar->calendar($plan, $roles, null)[0]['goal']);
        $changed = $calendar->calendar($plan, $roles, ['goal' => 'conversion', 'reason' => 'Tag check worsened']);
        $this->assertSame('conversion', $changed[0]['goal']);
        $this->assertSame(['tag_manager'], $changed[0]['roles']);
        $this->assertSame('visibility', $changed[1]['goal']);
        $this->assertStringContainsString('Tag check worsened', $changed[0]['focus']);
    }
}
