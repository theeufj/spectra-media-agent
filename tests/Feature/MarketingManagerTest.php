<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Jobs\RunAgentFollowUp;
use App\Jobs\RunAgentWork;
use App\Models\AgentConnection;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionChannel;
use App\Services\AgentWork\Execution\WordPressPage;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class MarketingManagerTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private User $owner;

    private AgentHire $seo;

    private AgentHire $tags;

    private string $store;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'passport.private_key' => 'unused', 'passport.public_key' => 'unused']);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'tag_manager', 'conversion_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
        $this->seo = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        $this->tags = $this->business->agentHires()->where('role', 'tag_manager')->sole();
        $this->store = route('agents.investigations.store', $this->business);
        Queue::fake();
    }

    private function manager(): array
    {
        return $this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page')['props']['manager'];
    }

    private function input(string $goal = 'overview', bool $share = false): array
    {
        $preview = collect($this->manager()['goals'])->sole('key', $goal);

        return ['goal' => $goal, 'team' => $preview['team'], 'objective' => 'Restricted goal note',
            'request_id' => (string) Str::uuid(), 'share_with_ai' => $share];
    }

    private function finish(AgentHire $hire, array $findings = [], bool $failed = false, array $metrics = []): AgentWorkItem
    {
        $work = app(AgentWork::class);
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $claimed = $work->claim($this->business->id, $hire->id, $item->id);
        $this->assertNotNull($claimed);
        if ($failed) {
            $this->assertTrue($work->fail($claimed, new AgentIssue('run_failed', 'Private failure message')));
        } else {
            $this->assertTrue($work->complete($claimed, fn () => [
                'title' => 'Check', 'summary' => 'Private report summary', 'metrics' => $metrics, 'findings' => $findings,
            ]));
        }

        return $item->refresh();
    }

    private function issue(array $ids, bool $canInvestigate = false): string
    {
        return $this->actingAs($this->owner)->postJson(route('agents.connections.tokens.store', $this->business),
            ['name' => 'Marketing test', 'days' => 30, 'agents' => $ids, 'can_investigate' => $canInvestigate])->assertCreated()->json('token');
    }

    private function read(string $token): ?array
    {
        auth()->forgetGuards();
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'list_agents'],
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertJsonStructure(['result' => ['structuredContent' => ['agents']]])
            ->assertDontSee('Restricted goal')->assertDontSee('Private ')->assertDontSee('secret.example')->assertDontSee('GTM-ABC123');
        $this->actingAs($this->owner);

        return $response->json('result.structuredContent.marketing_manager');
    }

    private function mcp(string $token, string $name, array $arguments): TestResponse
    {
        auth()->forgetGuards();
        $response = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => compact('name', 'arguments'),
        ], ['Authorization' => 'Bearer '.$token])->assertDontSee('confidential')->assertDontSee('Private ')
            ->assertDontSee('secret.example')->assertDontSee('GTM-ABC123');
        $this->actingAs($this->owner);

        return $response;
    }

    public function test_weekly_decision_records_the_action_and_uses_only_a_later_comparable_result(): void
    {
        $this->post($this->store, $this->input('visibility', true))->assertSessionHasNoErrors();
        $item = $this->finish($this->seo, metrics: [['label' => 'Critical findings', 'value' => '2']]);
        $run = AgentInvestigation::forCustomer($this->business)->sole();
        $url = route('agents.investigations.decide', [$this->business, $run]);
        $weekly = $this->manager()['investigations'][0]['weekly'];
        $this->assertSame('critical_seo', $weekly['key']);
        $this->assertSame($item->uuid, $weekly['work_uuid']);
        $this->assertSame('2', $weekly['current']);
        $this->assertSame('No previous decision for this goal.', $weekly['previous']['reason']);
        $input = ['assignee' => 'Private assignee', 'due' => now()->addDays(3)->toDateString()];
        $this->post($url, ['selection' => $weekly['selection'], 'choice' => 'defer'] + $input)->assertSessionHasNoErrors();
        $this->assertSame(1, ActionPlans::snapshot($item)['revision']);
        $this->post($url, ['selection' => $weekly['selection'], 'choice' => 'decline'])->assertSessionHasErrors('selection');
        $weekly = $this->manager()['investigations'][0]['weekly'];
        $this->assertSame('defer', $weekly['record']['choice']);
        $this->post($url, ['selection' => $weekly['selection'], 'choice' => 'accept'] + $input)->assertSessionHasNoErrors();
        $this->assertSame('approved', ActionPlans::snapshot($item)['actions'][0]['status']);
        $this->assertCount(2, $run->refresh()->weekly_decisions);
        $this->assertStringNotContainsString('Private assignee', $run->getRawOriginal('weekly_decisions'));
        $this->assertArrayNotHasKey('weekly_decisions', $run->toArray());
        $this->assertNull($this->manager()['investigations'][0]['weekly']['selection']);
        $this->post($url, ['selection' => $weekly['selection'], 'choice' => 'decline'])->assertSessionHasErrors('selection');
        $shared = $this->read($this->issue([$this->seo->uuid]));
        $this->assertNotNull($shared);
        $this->assertStringNotContainsString('"weekly"', json_encode($shared));
        $this->assertStringNotContainsString('critical_seo', json_encode($shared));
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        Queue::assertNotPushed(RunAgentFollowUp::class);

        app(ActionPlans::class)->decide($this->owner, $this->business, $item, 2, 'critical_seo', 'implement');
        $this->assertSame('awaiting_data', $this->manager()['investigations'][0]['weekly']['outcome']);
        $this->travel(8)->days();
        $this->post($this->store, $this->input('visibility'))->assertSessionHasNoErrors();
        $this->finish($this->seo, metrics: [['label' => 'Critical findings', 'value' => '0']]);
        $previous = $this->manager()['investigations'][0]['weekly']['previous'];
        $this->assertSame('improved', $previous['outcome']);
        $this->assertSame('2', $previous['baseline']);
        $this->assertSame('0', $previous['current']);
        $this->assertSame('-2', $previous['change']);
        $this->assertSame($input['assignee'], $previous['assignee']);
        $this->assertSame($input['due'], $previous['due']);
    }

    public function test_missing_evidence_must_be_repaired_before_acting_on_a_partial_brief(): void
    {
        $this->post($this->store, $this->input('overview'))->assertSessionHasNoErrors();
        $item = $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $this->finish($this->tags, failed: true);
        $brief = $this->manager()['investigations'][0];
        $this->assertSame('repair', $brief['weekly']['kind']);
        $this->assertSame('Restore missing evidence', $brief['weekly']['title']);
        $url = route('agents.investigations.decide', [$this->business, $brief['uuid']]);
        $this->post($url, ['selection' => $brief['weekly']['selection'], 'choice' => 'decline'])->assertSessionHasNoErrors();
        $this->assertSame('decline', $this->manager()['investigations'][0]['weekly']['record']['choice']);
        $this->assertSame(1, ActionPlans::snapshot($item)['revision']);
    }

    public function test_revoking_the_requesting_connection_cancels_a_pending_weekly_decision(): void
    {
        $token = $this->issue([$this->seo->uuid], true);
        $this->mcp($token, 'ask_marketing_manager', ['question' => 'How can we improve SEO?'])
            ->assertJsonPath('result.isError', false);
        $item = $this->finish($this->seo, metrics: [['label' => 'Critical findings', 'value' => '2']]);
        $brief = $this->manager()['investigations'][0];
        $this->assertSame('plan', $brief['weekly']['kind']);
        AgentConnection::forCustomer($this->business)->sole()->forceFill(['revoked_at' => now()])->save();
        $this->post(route('agents.investigations.decide', [$this->business, $brief['uuid']]), [
            'selection' => $brief['weekly']['selection'], 'choice' => 'decline',
        ])->assertNotFound();
        $this->assertArrayNotHasKey('weekly', $this->manager()['investigations'][0]);
        $this->assertSame(1, ActionPlans::snapshot($item)['revision']);
    }

    public function test_weekly_decision_revalidates_the_owner_date_and_evidence(): void
    {
        $this->post($this->store, $this->input('visibility'))->assertSessionHasNoErrors();
        $item = $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $brief = $this->manager()['investigations'][0];
        $url = route('agents.investigations.decide', [$this->business, $brief['uuid']]);
        $input = ['selection' => $brief['weekly']['selection'], 'choice' => 'accept', 'due' => now()->subDays(3)->toDateString()];
        $this->post($url, $input)->assertSessionHasErrors(['assignee', 'due']);
        $coworker = User::factory()->create();
        $this->business->users()->attach($coworker, ['role' => 'owner']);
        $input = ['selection' => $brief['weekly']['selection'], 'choice' => 'decline'];
        $this->actingAs($coworker)->post($url, $input)->assertNotFound();
        $this->assertArrayNotHasKey('weekly', $this->manager()['investigations'][0]);
        $this->actingAs(User::factory()->create())->post($url, $input)->assertNotFound();
        $item->forceFill(['needs_refresh' => true])->save();
        $this->actingAs($this->owner)->post($url, $input)->assertSessionHasErrors('selection');
        $this->assertSame(1, ActionPlans::snapshot($item)['revision']);
    }

    public function test_mcp_has_no_route_to_run_unapproved_teams_or_arbitrary_actions(): void
    {
        $readOnly = $this->issue([$this->seo->uuid]);
        $token = $this->issue([$this->seo->uuid], true);
        $ask = 'ask_marketing_manager';
        $question = 'Why is organic traffic down?';
        $this->mcp($readOnly, $ask, compact('question'))->assertJsonPath('error.code', -32602);
        $this->mcp($readOnly, 'get_marketing_investigation', ['investigation_uuid' => (string) Str::uuid()])
            ->assertJsonPath('error.code', -32602);
        foreach ([
            ['question' => 'What is the weather?'], ['question' => 'Publish my ads'], ['question' => str_repeat('x', 501)],
            ['question' => 'Where are users leaving my funnel?'], // Tag Manager is not granted.
            ['question' => $question, 'action' => 'publish_tag'], ['question' => $question, 'goal' => 'overview'],
            ['question' => $question, 'customer_id' => $this->business->id], ['question' => $question, 'request_id' => 'invalid'],
        ] as $args) {
            $this->mcp($token, $ask, $args)->assertOk()->assertJsonPath('result.isError', true);
        }
        $this->assertDatabaseCount('agent_investigations', 0);
        $this->finish($this->tags);
        $this->finish($this->seo);
        $this->travel(6)->minutes();
        $brief = $this->mcp($token, $ask, ['question' => 'Review all seven agents'])->assertOk()
            ->assertDontSee('tag_manager')->assertDontSee($this->tags->uuid)->json('result.structuredContent');
        $this->assertSame([$this->seo->uuid], array_column($brief['tasks'], 'agent_uuid'));
        Queue::assertPushed(RunAgentWork::class, 1);
        Queue::assertPushed(RunAgentWork::class, fn ($job) => $job->hireId === $this->seo->id);
    }

    public function test_mcp_results_are_private_to_one_connection_and_retries_do_not_affect_the_shared_portal_brief(): void
    {
        $ids = [$this->seo->uuid, $this->tags->uuid];
        $token = $this->issue($ids, true);
        $other = $this->issue($ids, true);
        $read = $this->issue($ids);
        $this->post($this->store, $this->input(share: true))->assertSessionHasNoErrors();
        $portal = AgentInvestigation::sole();
        $this->finish($this->tags);
        $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $args = ['question' => 'How can we improve our SEO for a confidential product?', 'request_id' => (string) Str::uuid()];
        $ask = 'ask_marketing_manager';
        $get = 'get_marketing_investigation';
        $reply = $this->mcp($token, $ask, $args)->assertOk()->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.goal', 'visibility')->json('result.structuredContent');
        $id = $reply['investigation_uuid'];
        $this->assertNotEmpty($reply['recommendations']);
        $this->assertSame('partial', $reply['status']);
        $run = AgentInvestigation::where('uuid', $id)->sole();
        $this->assertStringNotContainsString('confidential', $run->getRawOriginal('objective'));
        $this->assertSame($args['question'], $run->objective);
        $this->assertSame($portal->uuid, $this->read($read)['uuid']);
        $this->assertSame($portal->uuid, $this->read($other)['uuid']);
        $this->mcp($token, $ask, ['question' => $args['question']])->assertJsonPath('result.structuredContent.investigation_uuid', $id);
        $this->mcp($other, $get, ['investigation_uuid' => $id])->assertJsonPath('result.isError', true);
        $this->mcp($token, $get, ['investigation_uuid' => $portal->uuid])->assertJsonPath('result.isError', true);
        $this->mcp($token, $get, ['investigation_uuid' => $id])->assertJsonPath('result.structuredContent', $reply);
        $this->travel(6)->minutes();
        $this->mcp($token, $ask, $args)->assertJsonPath('result.structuredContent.investigation_uuid', $id);
        $this->mcp($token, $ask, ['question' => 'Why is SEO traffic up?'] + $args)->assertJsonPath('result.isError', true);
        $this->mcp($other, $ask, $args)->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('agent_investigations', 2);
        Queue::assertNothingPushed();
        $this->seo->increment('scope_version');
        $this->mcp($token, $get, ['investigation_uuid' => $id])->assertJsonPath('result.structuredContent.status', 'unavailable')
            ->assertJsonPath('result.structuredContent.recommendations', [])->assertJsonMissingPath('result.structuredContent.tasks.0.metrics');
        $this->seo->forceFill(['status' => 'cancelled'])->save();
        $this->mcp($token, $get, ['investigation_uuid' => $id])->assertJsonPath('result.isError', true);
    }

    private function followUpReview(): array
    {
        $token = $this->issue([$this->seo->uuid, $this->tags->uuid], true);
        $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $this->finish($this->tags, [['title' => 'Tag script not found', 'severity' => 'warning']]);
        $result = $this->mcp($token, 'ask_marketing_manager', ['question' => 'Review performance across all seven agents.'])
            ->assertJsonPath('result.isError', false)
            ->assertJsonMissingPath('result.structuredContent.recommendations.0.follow_up.selection')
            ->json('result.structuredContent');
        $url = $result['owner_review_url'];
        $page = $this->get($url)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Cache-Control', 'no-store, private')->viewData('page');
        $this->assertSame('Agents/FollowUps', $page['component']);
        $choices = collect($page['props']['brief']['priorities'])->pluck('follow_up.selection', 'role')->all();
        $this->assertCount(2, $choices);
        Queue::assertNotPushed(RunAgentFollowUp::class);

        return [$token, $url, $choices, ['investigation_uuid' => $result['investigation_uuid']]];
    }

    public function test_owner_can_delegate_selected_mcp_follow_ups_and_read_the_actual_output_once(): void
    {
        [$token, $url, $choices, $args] = $this->followUpReview();
        $get = 'get_marketing_investigation';
        $this->mcp($token, $get, $args + ['approved' => true])->assertJsonPath('result.isError', true);
        $this->post($url, ['selections' => [$choices['seo_auditor'], str_repeat('a', 64)]])->assertSessionHasErrors('selections');
        $this->assertDatabaseCount('agent_follow_ups', 0);
        $selection = ['selections' => [$choices['seo_auditor']]];
        $this->post($url, $selection)->assertSessionHasNoErrors()->assertRedirect($url);
        $this->post($url, $selection)->assertSessionHasNoErrors();
        Queue::assertPushed(RunAgentFollowUp::class, 1);
        $task = AgentFollowUp::sole();
        $this->assertSame($this->owner->id, $task->approved_by);
        $this->assertSame('search_snippet', $task->step);
        Sleep::fake();
        $this->mcp($token, $get, $args)->assertJsonPath('result.structuredContent.next_call.name', $get)
            ->assertJsonPath('result.structuredContent.follow_up_counts.queued', 1);
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Book repairs</h1><p>Choose a service time.</p>')]);
        $job = new RunAgentFollowUp($this->business->id, $task->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        Http::assertSentCount(1);
        $this->assertSame('completed', $task->refresh()->status);
        $this->assertStringNotContainsString('Book repairs', $task->getRawOriginal('result'));
        $result = $this->mcp($token, $get, $args)->assertJsonMissingPath('result.structuredContent.next_call')
            ->json('result.structuredContent');
        $rows = collect($result['recommendations'])->keyBy('role');
        $this->assertSame('awaiting_approval', $rows['tag_manager']['follow_up']['status']);
        $this->assertSame('approved', $rows['seo_auditor']['status']);
        $this->assertSame('completed', $rows['seo_auditor']['follow_up']['status']);
        $this->assertContains('Draft title — Book repairs', $rows['seo_auditor']['follow_up']['result']['evidence']);
        $this->assertSame($task->uuid, $rows['seo_auditor']['follow_up']['task_uuid']);
        $this->assertSame(1, $this->seo->workItems()->count());
        $other = $this->issue([$this->seo->uuid], true);
        $this->mcp($other, $get, $args)->assertJsonPath('result.isError', true);
        $this->mcp($other, 'ask_marketing_manager', ['question' => 'Why is SEO traffic down?'])
            ->assertDontSee('Book repairs')->assertJsonMissingPath('result.structuredContent.owner_review_url');
    }

    public function test_owner_reviews_an_exact_change_separately_from_follow_up_and_mcp_only_receives_status(): void
    {
        [$token, $url, $choices, $args] = $this->followUpReview();
        $this->post($url, ['selections' => [$choices['seo_auditor']]])->assertSessionHasNoErrors();
        $task = AgentFollowUp::sole();
        Http::fake(['https://1.1.1.1/shop' => Http::response('<h1>Book repairs</h1><p>Choose a service time.</p>')]);
        app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
        $this->assertSame('completed', $task->refresh()->status);
        $this->get($url)->assertOk()->assertDontSee('action_url');
        $this->assertDatabaseCount('marketing_executions', 0);

        app(Destinations::class)->bind($this->business, 'wordpress', [
            'page_id' => 42, 'host' => '1.1.1.1', 'username' => 'ops', 'application_password' => 'test-secret',
        ]);
        $driver = new class implements ExecutionChannel
        {
            public int $calls = 0;

            public function prepare(Customer $business, array $binding, array $input): array
            {
                return ['preview' => ['Title' => $input['title']], 'payload' => $input];
            }

            public function execute(Customer $business, array $binding, array $payload, \Closure $beforeWrite): array
            {
                $beforeWrite();
                $this->calls++;

                return ['reference' => 'private-receipt', 'summary' => $payload['title']];
            }
        };
        app()->bind(WordPressPage::class, fn () => $driver);
        $brief = $this->get($url)->assertOk()->viewData('page')['props']['brief'];
        $link = collect($brief['priorities'])->firstWhere('role', 'seo_auditor')['action_url'];
        $props = $this->get($link)->assertOk()->viewData('page')['props'];
        $this->assertSame(['wordpress' => 'WordPress page'], $props['channels']);
        $this->assertContains('Draft title — Book repairs', $props['context']['result']['evidence']);
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'wordpress',
            'task' => $task->uuid, 'input' => ['title' => 'Confidential page title']])->assertSessionHasNoErrors()->assertRedirect();
        $action = MarketingExecution::sole();
        $this->assertSame('review', $action->status);
        $this->assertStringNotContainsString('Confidential', $action->getRawOriginal('preview'));
        $this->get(route('agents.execution.index', $this->business))->assertOk()->assertDontSee('test-secret')->assertSee('Confidential page title');
        $decide = route('agents.execution.decide', [$this->business, $action]);
        $this->post($decide, ['decision' => 'approve'])->assertSessionHasErrors('confirm');
        $this->mcp($token, 'get_marketing_investigation', $args + ['decision' => 'approve'])->assertJsonPath('result.isError', true);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->assertSame(0, $driver->calls);
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $this->post($decide, ['decision' => 'approve', 'confirm' => true])->assertSessionHasNoErrors();
        }
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        $job = new ExecuteMarketingAction($this->business->id, $action->id);
        app()->call([$job, 'handle']);
        app()->call([$job, 'handle']);
        $this->assertSame(1, $driver->calls);
        $this->assertSame('succeeded', $action->refresh()->status);
        $this->assertNull($action->payload);
        $this->assertSame('private-receipt', $action->receipt['reference']);
        $rows = $this->mcp($token, 'get_marketing_investigation', $args)
            ->assertDontSee('Confidential')->assertDontSee('private-receipt')->assertDontSee('test-secret')
            ->assertDontSee('action_url')->json('result.structuredContent.recommendations');
        $actions = collect($rows)->firstWhere('role', 'seo_auditor')['follow_up']['live_actions'];
        $this->assertSame('succeeded', $actions[0]['status']);
        $this->assertSame('wordpress', $actions[0]['channel']);
    }

    public function test_follow_up_requires_the_originating_owner_and_a_current_review_even_for_preapproved_steps(): void
    {
        [, $url, $choices] = $this->followUpReview();
        $input = ['selections' => array_values($choices)];
        $coworker = User::factory()->create();
        $this->business->users()->attach($coworker, ['role' => 'owner']);
        $this->actingAs($coworker)->get($url)->assertNotFound();
        $this->post($url, $input)->assertNotFound();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => $coworker->id])->post($url, $input)->assertForbidden();
        session()->forget('impersonate_user_id');
        $item = $this->seo->workItems()->sole();
        app(ActionPlans::class)->decide($this->owner, $this->business, $item, 1, 'search_snippet', 'approve');
        $this->post($url, $input)->assertSessionHasErrors('selections');
        $this->assertDatabaseCount('agent_follow_ups', 0);
        $new = $this->get($url)->viewData('page')['props']['brief']['priorities'];
        $this->post($url, ['selections' => collect($new)->pluck('follow_up.selection')->all()])->assertSessionHasNoErrors();
        Queue::assertPushed(RunAgentFollowUp::class, 2);
        $this->assertSame(2, ActionPlans::snapshot($item)['revision']);
        $this->tags->forceFill(['status' => 'paused'])->save();
        app(ActionPlans::class)->decide($this->owner, $this->business, $item, 2, 'search_snippet', 'dismiss');
        foreach (AgentFollowUp::all() as $task) {
            $job = new RunAgentFollowUp($this->business->id, $task->id);
            app()->call([$job, 'handle']);
        }
        $this->assertSame(2, AgentFollowUp::where('status', 'cancelled')->count());
        Http::assertNothingSent();
    }

    public function test_dispatcher_recovers_undelivered_approvals_but_never_restarts_running_or_expired_tasks(): void
    {
        [, $url, $choices] = $this->followUpReview();
        $this->post($url, ['selections' => array_values($choices)])->assertSessionHasNoErrors();
        $running = AgentFollowUp::where('step', 'search_snippet')->sole();
        $running->update(['status' => 'running']);
        $dispatch = new \App\Jobs\Scheduled\DispatchAgentWork;
        Queue::fake();
        $this->travel(6)->minutes();
        app()->call([$dispatch, 'handle']);
        Queue::assertPushed(RunAgentFollowUp::class, 1);
        Queue::assertNotPushed(RunAgentFollowUp::class, fn ($job) => $job->taskId === $running->id);
        $this->travel(10)->minutes();
        app()->call([$dispatch, 'handle']);
        Queue::assertPushed(RunAgentFollowUp::class, 1);
        $this->assertSame(2, AgentFollowUp::where('status', 'expired')->count());
    }

    public function test_revoking_the_connection_stops_follow_up_before_provider_access_or_result_storage(): void
    {
        [, $url, $choices] = $this->followUpReview();
        $this->post($url, ['selections' => array_values($choices)])->assertSessionHasNoErrors();
        Http::fake(function () {
            AgentConnection::sole()->forceFill(['revoked_at' => now()])->save();

            return Http::response('<h1>Discard this</h1><p>Never return the result.</p>');
        });
        foreach (['search_snippet', 'check_installation'] as $key) {
            $task = AgentFollowUp::where('step', $key)->sole();
            app()->call([new RunAgentFollowUp($this->business->id, $task->id), 'handle']);
            $this->assertSame('cancelled', $task->refresh()->status);
            $this->assertNull($task->result);
        }
        Http::assertSentCount(1);
        $this->get($url)->assertNotFound();
    }

    public function test_distinct_request_ids_can_reuse_checks_and_retries_do_not_consume_the_hourly_limit(): void
    {
        $token = $this->issue([$this->seo->uuid], true);
        $args = ['question' => 'Why is organic traffic down?'];
        $ask = 'ask_marketing_manager';
        $ids = [];
        for ($i = 0; $i < 12; $i++) {
            $args['request_id'] = (string) Str::uuid();
            $ids[] = $this->mcp($token, $ask, $args)->assertJsonPath('result.isError', false)
                ->json('result.structuredContent.investigation_uuid');
        }
        $this->assertCount(12, array_unique($ids));
        $this->travel(6)->minutes();
        $this->mcp($token, $ask, $args)->assertJsonPath('result.structuredContent.investigation_uuid', end($ids));
        $this->mcp($token, $ask, ['question' => 'What is wrong with SEO?'])->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('agent_investigations', 12);
        Queue::assertNothingPushed();
    }

    public function test_mcp_polling_stops_at_owner_approval_and_never_approves_a_request(): void
    {
        $token = $this->issue([$this->tags->uuid], true);
        $this->finish($this->tags);
        $this->travel(6)->minutes();
        $this->tags->rules()->where('action', 'inspect')->update(['mode' => 'approval']);
        $asked = $this->mcp($token, 'ask_marketing_manager', ['question' => 'Check my GTM tracking'])
            ->assertJsonPath('result.structuredContent.status', 'waiting')
            ->assertJsonMissingPath('result.structuredContent.next_call')->json('result.structuredContent');
        $args = ['investigation_uuid' => $asked['investigation_uuid']];
        $this->mcp($token, 'get_marketing_investigation', $args)
            ->assertJsonPath('result.structuredContent.tasks.0.status', 'awaiting_approval');
        $this->assertDatabaseHas('agent_work_items', ['uuid' => $asked['tasks'][0]['work_uuid'], 'action' => 'inspect', 'status' => 'awaiting_approval']);
        $this->assertDatabaseMissing('agent_work_items', ['action' => 'publish_tag']);
        Queue::assertNothingPushed();
    }

    public function test_mcp_revalidates_connection_during_an_in_flight_read(): void
    {
        $token = $this->issue([$this->tags->uuid], true);
        $start = $this->mcp($token, 'ask_marketing_manager', ['question' => 'Are my tags firing?'])
            ->assertJsonPath('result.structuredContent.status', 'running')->json('result.structuredContent');
        Sleep::fake();
        try {
            Sleep::whenFakingSleep(fn () => AgentConnection::query()->update(['revoked_at' => now()]));
            $this->mcp($token, 'get_marketing_investigation', $start['next_call']['arguments'])
                ->assertJsonPath('result.isError', true)->assertJsonMissingPath('result.structuredContent');
            $this->mcp($token, 'get_marketing_investigation', $start['next_call']['arguments'])->assertUnauthorized();
        } finally {
            Sleep::fake(false);
        }
        Queue::assertNothingPushed();
    }

    public function test_only_full_grants_see_explicitly_shared_brief_and_revocation_survives_retry(): void
    {
        $all = $this->issue([$this->seo->uuid, $this->tags->uuid]);
        $partial = $this->issue([$this->seo->uuid]);
        $input = $this->input(share: true);
        $this->post($this->store, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->read($all));
        $this->finish($this->tags);
        $item = $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $plan = ActionPlans::snapshot($item);
        $this->assertNotEmpty($plan['actions']);
        $plan['actions'][0]['title'] = 'Check https://secret.example/entry?key=1 GTM-ABC123';
        $item->record('plan_reviewed', $this->owner, $plan);
        $run = AgentInvestigation::sole();
        $this->assertSame($input['objective'], $run->objective);
        $this->assertStringNotContainsString($input['objective'], $run->getRawOriginal('objective'));
        $this->assertSame($run->objective, $this->manager()['investigations'][0]['objective']);
        $this->assertNull($this->read($partial));
        $brief = $this->read($all);
        $this->assertSame($run->uuid, $brief['uuid']);
        $this->assertSame('partial', $brief['status']);
        $this->assertStringContainsString('2 of 7', $brief['summary']);
        $this->assertCount(2, $brief['tasks']);
        $this->assertStringNotContainsString('conversion_manager', json_encode($brief));
        $this->assertStringContainsString('[URL]', json_encode($brief));
        $this->assertArrayNotHasKey('objective', $brief);
        $this->assertArrayNotHasKey('decisions', $brief['priorities'][0]);
        $this->delete(route('agents.investigations.sharing.destroy', [$this->business, $run]))->assertRedirect();
        $this->post($this->store, $input)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertFalse($run->refresh()->share_with_ai);
        $this->assertNull($this->read($all));
        $this->assertDatabaseCount('agent_investigations', 1);
        Queue::assertNothingPushed();
    }

    public function test_plan_review_is_live_and_a_new_private_investigation_replaces_sharing(): void
    {
        $token = $this->issue([$this->seo->uuid]);
        $this->post($this->store, $this->input('visibility', true))->assertSessionHasNoErrors();
        $item = $this->finish($this->seo, [['title' => 'Search description', 'severity' => 'warning']]);
        $this->assertFalse($this->read($token)['priorities'][0]['focused']);
        $this->post(route('agents.plan.decide', [$this->business, $item]), [
            'revision' => 1, 'decision' => 'focus', 'key' => 'search_snippet',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($this->manager()['investigations'][0]['priorities'][0]['focused']);
        $this->assertTrue($this->read($token)['priorities'][0]['focused']);
        $this->post($this->store, $this->input('visibility'))->assertSessionHasNoErrors();
        $this->assertNull($this->read($token));
        $this->assertSame(0, AgentInvestigation::where('share_with_ai', true)->count());
        Queue::assertNothingPushed();
    }

    public function test_changing_assignment_or_permissions_rejects_stale_teams_and_hides_old_evidence(): void
    {
        $token = $this->issue([$this->tags->uuid, $this->seo->uuid]);
        $before = $this->input();
        $this->post($this->store, $this->input(share: true))->assertSessionHasNoErrors();
        $this->finish($this->seo);
        $this->finish($this->tags);
        $this->assertNotNull($this->read($token));
        $this->tags->status = 'paused';
        $this->tags->save();
        $this->assertNull($this->read($token));
        $this->post($this->store, $before)->assertSessionHasErrors('team');
        $this->seo->increment('scope_version');
        $this->assertSame('unavailable', $this->manager()['investigations'][0]['status']);
        $this->seo->rules()->update(['mode' => 'blocked']);
        $input = $this->input();
        $this->assertSame([], $input['team']);
        $this->post($this->store, $input)->assertSessionHasErrors('investigation');
        $this->assertDatabaseCount('agent_investigations', 1);
        Queue::assertNothingPushed();
    }

    public function test_failed_follow_up_or_a_week_old_report_withdraws_the_brief_without_reading_older_work(): void
    {
        $token = $this->issue([$this->seo->uuid]);
        $this->post($this->store, $this->input('visibility', true))->assertSessionHasNoErrors();
        $this->finish($this->seo);
        $this->assertNotNull($this->read($token));
        $this->travel(8)->days();
        $this->assertNull($this->read($token));
        $this->assertSame('unavailable', $this->manager()['investigations'][0]['status']);
        $this->post($this->store, $this->input('visibility', true))->assertSessionHasNoErrors();
        $this->finish($this->seo);
        $this->assertNotNull($this->read($token));
        $this->assertTrue(app(AgentWork::class)->refreshInvitation($this->seo, $this->owner));
        $this->finish($this->seo, failed: true);
        $this->assertNull($this->read($token));
        $this->assertSame('unavailable', $this->manager()['investigations'][0]['status']);
    }

    public function test_a_preview_cannot_be_extended_to_include_different_roles_or_backdated_consent(): void
    {
        $input = $this->input('visibility');
        $this->post($this->store, ['team' => $this->input()['team']] + $input)->assertSessionHasErrors('team');
        $this->post($this->store, ['goal' => 'publish_tag'] + $input)->assertSessionHasErrors('goal');
        $this->post($this->store, ['objective' => str_repeat('X', 241)] + $input)->assertSessionHasErrors('objective');
        $this->post($this->store, $input)->assertSessionHasNoErrors();
        $this->post($this->store, ['share_with_ai' => true] + $input)->assertSessionHasNoErrors();
        $this->assertFalse(AgentInvestigation::sole()->share_with_ai);
        Queue::assertNothingPushed();
    }

    public function test_failed_or_partial_runs_do_not_count_as_evidence_or_block_a_retry(): void
    {
        $this->post($this->store, $this->input())->assertSessionHasNoErrors();
        $this->finish($this->seo, [['title' => 'Could not read Private account', 'severity' => 'warning']]);
        $this->finish($this->tags, failed: true);
        $brief = $this->manager()['investigations'][0];
        $this->assertSame('unavailable', $brief['status']);
        $this->assertEmpty($brief['priorities']);
        $this->assertStringNotContainsString('Private ', json_encode($brief));
        $statuses = array_column($brief['tasks'], 'status', 'role');
        $this->assertSame('failed', $statuses['tag_manager']);
        $this->assertSame('partial', $statuses['seo_auditor']);
        $retry = $this->input();
        $this->post($this->store, $retry)->assertSessionHasNoErrors();
        $this->post($this->store, $retry)->assertSessionHasNoErrors();
        $this->post($this->store, $this->input('conversion'))->assertSessionHasNoErrors();
        Queue::assertPushed(RunAgentWork::class, 2);
        $this->assertDatabaseCount('agent_investigations', 3);
        $this->assertDatabaseMissing('agent_work_items', ['action' => 'publish_tag']);
    }

    public function test_approval_and_expiry_apply_to_delegated_work_and_no_client_supplied_action_is_used(): void
    {
        $this->finish($this->tags);
        $this->travel(6)->minutes();
        $this->tags->rules()->where('action', 'inspect')->update(['mode' => 'approval']);
        $this->post($this->store, $this->input('conversion') + ['action' => 'publish_tag', 'target' => 'secret.example'])->assertSessionHasNoErrors();
        $brief = $this->manager()['investigations'][0];
        $this->assertSame('waiting', $brief['status']);
        $task = collect($brief['tasks'])->sole('role', 'tag_manager');
        $this->assertSame('awaiting_approval', $task['status']);
        $this->assertDatabaseHas('agent_work_items', ['uuid' => $task['work_uuid'], 'action' => 'inspect', 'target' => $this->business->website]);
        $this->assertDatabaseMissing('agent_work_items', ['action' => 'publish_tag']);
        $this->travel(8)->days();
        $this->assertSame('expired', collect($this->manager()['investigations'][0]['tasks'])->sole('role', 'tag_manager')['status']);
        Queue::assertNothingPushed();
    }

    public function test_only_the_real_owner_can_delegate_or_stop_sharing_in_their_own_business(): void
    {
        $input = $this->input(share: true);
        $this->post($this->store, $input)->assertSessionHasNoErrors();
        $run = AgentInvestigation::sole();
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        $this->delete(route('agents.investigations.sharing.destroy', [$other, $run]))->assertNotFound();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($this->store, $input)->assertNotFound();
        $this->assertNull($this->get(route('agents.workspace', $this->business))->assertOk()->viewData('page')['props']['manager']);
        $this->delete(route('agents.investigations.sharing.destroy', [$this->business, $run]))->assertNotFound();
        $this->actingAs(User::factory()->create())->post($this->store, $input)->assertNotFound();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => $this->owner->id])->post($this->store, $input)->assertForbidden();
        $this->assertTrue($run->refresh()->share_with_ai);
        Queue::assertNothingPushed();
    }
}
