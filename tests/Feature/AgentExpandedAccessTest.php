<?php

namespace Tests\Feature;

use App\Jobs\RunAgentFollowUp;
use App\Jobs\RunAgentWork;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Marketing\InvestigationGoals;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AgentExpandedAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGINAL_TEAM = [
        'seo_auditor', 'tag_manager', 'conversion_manager', 'reporting_analyst',
        'paid_media_manager', 'competitor_analyst', 'ad_creative_producer',
    ];

    private const CLARITY = 'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=3';

    private const DASHBOARD = [
        ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '125', 'Url' => 'https://hidden-page.example/private']]],
        ['metricName' => 'DeadClickCount', 'information' => [['subTotal' => '27', 'sessionsWithMetricPercentage' => 12]]],
    ];

    private const ACCESS = ['consent' => true, 'tool_token' => 'hidden-token'];

    private Customer $business;

    private function workspace(array $roles): void
    {
        $this->withoutVite();
        config([
            'agent_work.enabled' => true,
            'services.google.credentials_path' => null,
            'services.openrouter.api_key' => null,
            'services.xai.api_key' => null,
        ]);
        Mail::fake();
        $owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($owner->email, $roles);
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
    }

    private function clarity(): array
    {
        $response = $this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('hidden-');

        return collect($response->viewData('page')['props']['tools'])->sole('key', 'clarity');
    }

    private function share(string $tool, array $input): void
    {
        if (empty($input['insights'])) {
            $input['recipientIds'] = app(AgentTools::class)->recipientIds($this->business, $tool);
        }
        $this->post(route('agents.tools.share', [$this->business, $tool]), $input + ['consent' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
    }

    private function runAndRead(AgentHire $hire): array
    {
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, $hire->role.' '.json_encode($item->failure));
        $reader = app(AgentReader::class);
        $latest = $reader->report($hire);
        $this->assertSame($item->uuid, $latest['work']['work_uuid']);
        $this->assertSame($latest, $reader->report($hire, $item->uuid));
        $this->assertStringNotContainsString('hidden-', json_encode($latest, JSON_THROW_ON_ERROR));

        return $latest['report'];
    }

    private function setupAllSeven(): void
    {
        $this->workspace(self::ORIGINAL_TEAM);
        Http::fake([
            self::CLARITY => Http::response(self::DASHBOARD),
            'https://1.1.1.1/shop' => Http::response('<html><head><title>Cycles</title></head><body><h1>Repairs</h1></body></html>'),
            'https://8.8.8.8/shop' => Http::response('<html><body><h1>Mobile bicycle repairs</h1></body></html>'),
        ]);
        $this->share('competitor', ['competitor_url' => 'https://8.8.8.8/shop']);
        $this->share('brief', ['brief' => "Bicycle servicing\nFor Sydney commuters. Includes brake and gear checks. Request a quote."]);
        $this->share('budget', ['daily_budget' => '100']);
        $day = now('Australia/Sydney')->subDay()->toDateString();
        $this->share('performance', ['performance_csv' => "date,spend,clicks,conversions\n{$day},75.20,25,2"]);

        $hires = app(Connections::class)->hires($this->business);
        $this->assertCount(7, $hires);
        $tool = $this->clarity();
        $this->assertFalse($tool['insights']);
        $this->assertSame(['Conversion Manager'], $tool['agents']);
        $this->assertCount(6, $tool['insightAgents']);
        $this->assertSame($hires->keys()->all(), $tool['insightIds']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $tool['insightIds']]);
        $this->assertTrue($this->clarity()['insights']);
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', 'clarity')->sole();
        $this->assertSame($hires->pluck('id')->all(), $grant->hire_ids);
        $this->assertArrayNotHasKey('insightIds', $grant->credentials);
    }

    public function test_owner_can_delegate_twelve_recommendations_across_all_seven_agents_in_one_approval(): void
    {
        $this->setupAllSeven();
        $this->share('events', ['events_csv' => "source,reference\nprovider,hidden-1\nprovider,hidden-2\nwebsite,hidden-2\nwebsite,hidden-2\nwebsite,hidden-3"]);
        config(['passport.private_key' => 'unused', 'passport.public_key' => 'unused',
            'browsershot.renderer_url' => 'https://renderer.test', 'browsershot.renderer_token' => 'hidden-token']);
        Http::fake(['https://renderer.test/render' => Http::response(['result' => '<h1>Local service</h1><p>Book today.</p>'])]);
        $owner = auth()->user();
        $hires = app(Connections::class)->hires($this->business);
        $token = $this->postJson(route('agents.connections.tokens.store', $this->business), [
            'name' => 'Test', 'days' => 7, 'agents' => $hires->keys()->all(), 'can_investigate' => true,
        ])->assertCreated()->json('token');
        $queue = Queue::fake();
        $call = function ($name, $arguments) use ($token) {
            auth()->forgetGuards();

            return $this->postJson('/mcp', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => compact('name', 'arguments'),
            ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertDontSee('hidden-')
                ->assertJsonPath('result.isError', false)->json('result.structuredContent');
        };
        $start = $call('ask_marketing_manager', ['question' => 'Review performance across all seven agents. What should we prioritise to improve conversions?']);
        $work = app(AgentWork::class);
        $traffic = ['GA4 sessions' => '52', 'GA4 key events' => '0'];
        $ads = ['Google Ads activity' => 'No recorded activity', 'Microsoft Advertising activity' => 'No recorded activity'];
        foreach ($hires as $hire) {
            $item = $hire->workItems()->where('status', 'queued')->sole();
            $claimed = $work->claim($this->business->id, $hire->id, $item->id);
            $metrics = match ($hire->role) {
                'seo_auditor' => ['Search impressions' => '35', 'Search clicks' => '0'],
                'tag_manager' => ['Tag IDs' => '0'],
                'conversion_manager' => $traffic + ['Missing website event' => '1', 'Website only' => '1', 'Duplicate rows' => '1'],
                'reporting_analyst' => $traffic + $ads,
                'paid_media_manager' => $ads,
                'competitor_analyst' => ['Changed signals' => '1'],
                'ad_creative_producer' => ['Headlines' => '2', 'Descriptions' => '1'],
                default => $this->fail('Unexpected role '.$hire->role),
            };
            $findings = $hire->role === 'ad_creative_producer' ? [
                ['title' => 'Headline 1', 'detail' => 'Bicycle servicing', 'severity' => 'info'],
                ['title' => 'Headline 2', 'detail' => 'Request a quote', 'severity' => 'info'],
                ['title' => 'Description 1', 'detail' => 'Book a repair.', 'severity' => 'info'],
            ] : [];
            $this->assertTrue($work->complete($claimed, fn () => ['title' => 'Check', 'summary' => 'Test data',
                'metrics' => array_map(fn ($label, $value) => compact('label', 'value'), array_keys($metrics), $metrics),
                'findings' => $findings,
            ]));
        }
        $get = 'get_marketing_investigation';
        $args = ['investigation_uuid' => $start['investigation_uuid']];
        $answer = $call($get, $args);
        $url = $answer['owner_review_url'];
        $review = $this->actingAs($owner)->get($url)->assertOk()->viewData('page')['props']['brief'];
        $selected = collect($review['priorities'])->pluck('follow_up.selection')->filter()->values()->all();
        $this->assertCount(12, $selected);
        $this->post($url, ['selections' => $selected])->assertSessionHasNoErrors()->assertRedirect($url);
        Queue::assertPushed(RunAgentFollowUp::class, 12);
        auth()->forgetGuards();
        foreach ($queue->pushed(RunAgentFollowUp::class) as $job) {
            app()->call([$job, 'handle']);
        }
        $latest = $call($get, $args);
        $this->assertSame($answer['tasks'], $latest['tasks']);
        $this->assertArrayNotHasKey('next_call', $latest);
        $this->assertCount(12, $latest['recommendations']);
        $this->assertCount(7, array_unique(array_column($latest['recommendations'], 'role')));
        foreach ($latest['recommendations'] as $row) {
            $this->assertSame('approved', $row['status']);
            $this->assertContains($row['follow_up']['status'], ['completed', 'needs_input']);
            $this->assertNotEmpty($row['follow_up']['result']['summary']);
            $this->assertNotEmpty($row['follow_up']['result']['next_step']);
        }
        $receipts = AgentFollowUp::forCustomer($this->business)->get()->keyBy('step');
        $this->assertStringContainsString('Screened 2 headlines', $receipts['review_draft']->result['summary']);
        $this->assertSame('completed', $receipts['test_headlines']->status);
        $this->assertSame('completed', $receipts['duplicate_rows']->status);
        $this->assertSame('needs_input', $receipts['check_installation']->status);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
        $this->assertDatabaseMissing('agent_work_items', ['customer_id' => $this->business->id, 'action' => 'publish_tag']);
    }

    public function test_mcp_question_dispatches_all_seven_workers_and_returns_their_recommendations_and_evidence(): void
    {
        $this->setupAllSeven();
        config(['passport.private_key' => 'unused', 'passport.public_key' => 'unused']);
        $hires = app(Connections::class)->hires($this->business);
        $owner = auth()->user();
        $token = $this->postJson(route('agents.connections.tokens.store', $this->business), [
            'name' => 'Ask Marketing', 'days' => 7, 'agents' => $hires->keys()->all(), 'can_investigate' => true,
        ])->assertCreated()->json('token');
        // Complete onboarding checks so this investigation must actually dispatch new jobs.
        foreach ($hires as $hire) {
            $this->runAndRead($hire);
        }
        $this->travel(6)->minutes();
        Queue::fake();
        auth()->forgetGuards();
        $call = fn ($name, $arguments) => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => compact('name', 'arguments'),
        ], ['Authorization' => 'Bearer '.$token])->assertOk()->assertDontSee('hidden-')
            ->assertDontSee('private objective')->assertJsonPath('result.isError', false)->json('result.structuredContent');

        $question = 'What are our marketing priorities? My private objective is more requests.';
        $start = $call('ask_marketing_manager', ['question' => $question]);
        $this->assertSame('overview', $start['goal']);
        $this->assertSame('running', $start['status']);
        $this->assertCount(7, $start['tasks']);
        $this->assertSame([false], array_unique(array_column($start['tasks'], 'reused')));
        $this->assertSame([], $start['recommendations']);
        Queue::assertPushed(RunAgentWork::class, 7);
        $reports = [];
        foreach ($hires as $hire) {
            $reports[$hire->role] = $this->runAndRead($hire);
        }
        $answer = $call($start['next_call']['name'], $start['next_call']['arguments']);
        $this->assertSame('completed', $answer['status']);
        $this->assertSame($start['investigation_uuid'], $answer['investigation_uuid']);
        $this->assertArrayNotHasKey('next_call', $answer);
        $this->assertNotEmpty($answer['findings']);
        $this->assertCount(7, $answer['tasks']);
        $this->assertNotEmpty($answer['recommendations']);
        // An unchanged competitor page may have no outstanding action. Never invent one.
        foreach ($reports as $role => $report) {
            $expected = collect($report['next_steps'] ?? [])->whereIn('status', ['proposed', 'approved', 'implemented']);
            $actual = collect($answer['recommendations'])->where('role', $role);
            $this->assertEqualsCanonicalizing($expected->pluck('title')->all(), $actual->pluck('title')->all(), $role);
        }
        foreach ($answer['tasks'] as $task) {
            $this->assertSame($reports[$task['role']]['metrics'], $task['metrics']);
            $report = $call('get_report', ['agent_uuid' => $task['agent_uuid'], 'work_uuid' => $task['work_uuid']]);
            $this->assertSame($task['metrics'], $report['report']['metrics']);
        }
        foreach ([
            'Where are users dropping out of the funnel?' => 'conversion',
            'Which channels are bringing leads?' => 'acquisition',
            'Why are competitors outranking us?' => 'visibility',
            'Which ad copy should we test?' => 'creative',
        ] as $prompt => $goal) {
            $reply = $call('ask_marketing_manager', ['question' => $prompt]);
            $this->assertSame($goal, $reply['goal']);
            $this->assertSame(array_values(array_intersect(InvestigationGoals::roles($goal), self::ORIGINAL_TEAM)), array_column($reply['tasks'], 'role'));
            $this->assertSame('completed', $reply['status']);
            $this->assertNotEmpty($reply['recommendations']);
            $this->assertSame([true], array_unique(array_column($reply['tasks'], 'reused')));
        }
        Queue::assertPushed(RunAgentWork::class, 7);
        $manager = $this->actingAs($owner)->get(route('agents.workspace', $this->business))->assertOk()->viewData('page')['props']['manager'];
        $overview = collect($manager['investigations'])->sole('goal', 'overview');
        $this->assertTrue($overview['via_mcp']);
        $this->assertSame($question, $overview['objective']);
        $this->assertFalse($overview['share_with_ai']);
        $this->assertSame($answer['summary'], $overview['summary']);
        $this->assertDatabaseMissing('agent_work_items', ['customer_id' => $this->business->id, 'action' => 'publish_tag']);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
    }

    public function test_manager_delegates_all_seven_and_compares_the_same_reports_the_owner_reviews(): void
    {
        $this->setupAllSeven();
        $url = route('agents.workspace', $this->business);
        $manager = fn () => $this->get($url)->assertOk()->assertDontSee('hidden-')->viewData('page')['props']['manager'];
        $overview = collect($manager()['goals'])->sole('key', 'overview');
        $this->assertCount(7, $overview['team']);
        $start = fn () => $this->post(route('agents.investigations.store', $this->business), [
            'goal' => 'overview', 'team' => $overview['team'], 'request_id' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertRedirect($url);

        Queue::fake();
        $start();
        $first = $manager()['investigations'][0];
        $this->assertSame('running', $first['status']);
        $this->assertSame([true], array_unique(array_column($first['tasks'], 'reused')));
        Queue::assertNothingPushed();
        $hires = app(Connections::class)->hires($this->business);
        foreach ($hires as $hire) {
            $this->runAndRead($hire);
        }
        $current = $manager();
        $this->assertNotEmpty($current['suggestion']['goal']);
        $brief = $current['investigations'][0];
        $this->assertSame('completed', $brief['status'], json_encode($brief['tasks']));
        $this->assertCount(7, array_unique(array_column($brief['priorities'], 'role')));
        $this->assertStringContainsString('7 of 7', $brief['summary']);
        $this->assertNotEmpty($brief['findings']);
        $this->assertFalse($brief['share_with_ai']);
        foreach ($brief['tasks'] as $task) {
            $this->assertSame(app(AgentReader::class)->report($hires[$task['agent_uuid']])['work']['work_uuid'], $task['work_uuid']);
        }

        $this->travel(6)->minutes();
        $start();
        Queue::assertPushed(RunAgentWork::class, 7);
        $this->assertSame([false], array_unique(array_column($manager()['investigations'][0]['tasks'], 'reused')));
        foreach ($hires as $hire) {
            $this->runAndRead($hire);
        }
        [$new, $old] = $manager()['investigations'];
        $this->assertSame('completed', $new['status']);
        $this->assertSame('unavailable', $old['status']);
        $this->assertEmpty($old['priorities']);
        $this->assertDatabaseMissing('agent_work_items', ['customer_id' => $this->business->id, 'action' => 'publish_tag']);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
    }

    public function test_one_explicit_grant_supplies_clarity_evidence_to_all_seven_workers_and_their_mcp_reports(): void
    {
        $this->setupAllSeven();
        $steps = [];
        foreach (app(Connections::class)->hires($this->business) as $hire) {
            $this->assertSame('active', $hire->status, $hire->role);
            $report = $this->runAndRead($hire);
            $metrics = array_column($report['metrics'], 'value', 'label');
            $this->assertSame('125', $metrics['Clarity sessions (72h)'] ?? null, $hire->role);
            $this->assertSame('27', $metrics['Clarity dead clicks (72h)'] ?? null, $hire->role);
            $this->assertStringContainsString('click heatmap', implode(' ', array_column($report['findings'], 'recommendation')), $hire->role);
            $this->assertNotEmpty($report['next_steps'] ?? [], $hire->role);
            $steps[$hire->role] = $report['next_steps'];
        }

        $this->assertWorkspacePlansMatchMcp($steps);
        // The validation export supplies the same approved totals to every worker.
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === self::CLARITY));
        $this->assertDatabaseMissing('agent_work_items', ['customer_id' => $this->business->id, 'action' => 'publish_tag']);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
    }

    private function assertWorkspacePlansMatchMcp(array $steps): void
    {
        $props = $this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('hidden-')->viewData('page')['props'];
        $this->assertTrue($props['canApprove']);
        $this->assertCount(7, $props['hires']);
        $public = array_flip(['title', 'action', 'priority', 'confidence', 'effort', 'impact', 'evidence', 'observations',
            'status', 'last_seen', 'due_at', 'metric', 'current', 'focused', 'manual']);
        foreach ($props['hires'] as $hire) {
            $role = $hire['role'];
            $plan = $hire['plan'];
            $this->assertFalse($plan['stale'], $role);
            $this->assertSame($hire['items'][0]['uuid'], $plan['work_uuid'], $role);
            $this->assertContains(match ($role) {
                'seo_auditor' => 'search_snippet', 'tag_manager' => 'check_installation',
                'conversion_manager' => 'clarity_dead_clicks', 'reporting_analyst' => 'refresh_ad_period',
                'paid_media_manager' => 'refresh_spend', 'competitor_analyst' => 'competitor_baseline',
                'ad_creative_producer' => 'review_draft',
                default => $this->fail("Unexpected agent {$role}"),
            }, array_column($plan['actions'], 'key'), $role);

            // The owner sees review controls. MCP receives only the ordered, public observations.
            $this->assertCount(count($plan['actions']), $steps[$role], $role);
            foreach ($plan['actions'] as $index => $action) {
                $this->assertSame('proposed', $action['status'], $role);
                $this->assertContains($action['effort'], ['low', 'medium', 'high'], $role);
                $this->assertSame(['approve', 'dismiss', 'focus'], $action['decisions'], $role);
                $expected = array_filter(array_intersect_key($action, $public), fn ($value) => $value !== null);
                $this->assertEquals($expected, $steps[$role][$index], $role);
            }
        }
    }

    public function test_expanded_scope_requires_the_exact_list_and_owner_consent_before_validating_a_token(): void
    {
        $this->workspace(['conversion_manager', 'reporting_analyst']);
        Http::fake([self::CLARITY => Http::response(self::DASHBOARD)]);
        $url = route('agents.tools.share', [$this->business, 'clarity']);
        $ids = $this->clarity()['insightIds'];
        $input = self::ACCESS + ['insights' => true, 'insightIds' => $ids];
        foreach ([
            [['consent' => false], 'consent'],
            [['insightIds' => []], 'insightIds'],
            [['insightIds' => [$ids[0]]], 'insights'],
            [['insightIds' => [$ids[0], $ids[0]]], 'insightIds.0'],
            [['insights' => false], 'insightIds'],
            [['write' => true], 'write'],
            [['funnel' => 'lead'], 'funnel'],
        ] as [$change, $error]) {
            $this->post($url, $change + $input)->assertSessionHasErrors($error)->assertSessionMissing('_old_input.tool_token');
        }
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, $input)->assertNotFound();
        $this->assertDatabaseMissing('agent_tool_grants', ['customer_id' => $this->business->id]);
        Http::assertNothingSent();
    }

    public function test_new_hires_are_excluded_until_reapproved_and_a_downgrade_cancels_old_work(): void
    {
        $this->workspace(['reporting_analyst']);
        Http::fake([self::CLARITY => Http::response(self::DASHBOARD)]);
        $url = route('agents.tools.share', [$this->business, 'clarity']);
        $this->post($url, self::ACCESS)->assertNotFound();
        $initial = self::ACCESS + ['insights' => true, 'insightIds' => $this->clarity()['insightIds']];
        $this->share('clarity', $initial);
        $analyst = $this->business->agentHires()->sole();
        $original = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame([$analyst->id], $original->hire_ids);
        $conversion = new AgentHire;
        $conversion->forceFill(['role' => 'conversion_manager', 'operator_managed' => true, 'settings' => [],
            'timezone' => $this->business->timezone, 'recurrence' => 'manual']);
        $this->business->agentHires()->save($conversion);
        $this->assertArrayNotHasKey('clarity', app(AgentTools::class)->forHire($conversion, $this->business));
        $this->post($url, $initial)->assertSessionHasErrors('insights');
        $this->assertTrue($original->is(AgentToolGrant::forCustomer($this->business)->sole()));
        Http::assertSentCount(1);

        $review = $this->clarity();
        $this->assertFalse($review['current']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $review['insightIds']]);
        $this->assertSame([$analyst->id, $conversion->id], AgentToolGrant::forCustomer($this->business)->sole()->hire_ids);
        $pending = $analyst->workItems()->where('status', 'queued')->sole();
        $this->share('clarity', self::ACCESS);
        $this->assertFalse($this->clarity()['insights']);
        $this->assertSame([$conversion->id], AgentToolGrant::forCustomer($this->business)->sole()->hire_ids);
        $this->assertSame('pending', $analyst->refresh()->status);
        $this->assertSame('cancelled', $pending->refresh()->status);
        (new RunAgentWork($this->business->id, $analyst->id, $pending->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        Http::assertSentCount(3);
        $report = $this->runAndRead($conversion->refresh());
        $this->assertSame([['label' => 'Clarity sessions (72h)', 'value' => '125']], $report['metrics']);
        $this->assertStringNotContainsString('click heatmap', json_encode($report, JSON_THROW_ON_ERROR));
        Http::assertSentCount(3);
    }

    public function test_mcp_shows_only_dated_history_when_the_export_is_limited_and_refresh_recovers(): void
    {
        $this->workspace(['conversion_manager']);
        Http::fake([
            self::CLARITY => Http::sequence()->push(self::DASHBOARD)->push('hidden-response', 429)->push(self::DASHBOARD),
            'https://api.hubapi.com/crm/v3/objects/deals/search' => Http::response(['total' => 9]),
        ]);
        $this->share('hubspot', ['tool_token' => 'hidden-hubspot']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $this->clarity()['insightIds']]);
        $hire = $this->business->agentHires()->sole();
        $this->travel(7)->hours();
        $report = $this->runAndRead($hire);
        $this->assertSame([['label' => 'HubSpot won deals', 'value' => '9']], $report['metrics']);
        $detail = collect($report['findings'])->sole('title', 'Import deferred · Microsoft Clarity export limit')['detail'];
        $this->assertStringContainsString('125 sessions', $detail);
        $this->assertStringContainsString('historical', $detail);
        $this->assertStringNotContainsString('dead clicks', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('Clarity retry time', $report['next_steps'][0]['action']);
        $this->assertSame('deferred', $this->clarity()['health']['state']);
        $this->assertFalse($hire->workItems()->where('status', 'completed')->sole()->input_coverage['clarity']['complete']);

        $this->travel(7)->hours();
        $this->post(route('agents.tools.refresh', [$this->business, 'clarity']))->assertSessionHasNoErrors();
        $recovered = $this->runAndRead($hire);
        $this->assertSame('ready', $this->clarity()['health']['state']);
        $this->assertSame('125', array_column($recovered['metrics'], 'value', 'label')['Clarity sessions (72h)']);
        $this->assertNotContains('Restore missing evidence', array_column($recovered['next_steps'], 'title'));
    }

    public function test_a_failed_expanded_source_keeps_other_evidence_and_mcp_redacts_the_provider_failure(): void
    {
        $this->workspace(['reporting_analyst']);
        Http::fake([
            self::CLARITY => Http::sequence()->push(self::DASHBOARD)->push('hidden-response', 429),
            'https://api.hubapi.com/crm/v3/objects/deals/search' => Http::response(['total' => 9]),
        ]);
        $this->share('hubspot', ['tool_token' => 'hidden-hubspot']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $this->clarity()['insightIds']]);
        $this->travel(25)->hours(); // No usable fallback remains from validation.
        $hire = $this->business->agentHires()->sole();
        $report = $this->runAndRead($hire);
        $this->assertSame([['label' => 'HubSpot won deals', 'value' => '9']], $report['metrics']);
        $this->assertContains('Import deferred · Microsoft Clarity export limit', array_column($report['findings'], 'title'));
        $this->assertStringNotContainsString('hidden-response', json_encode($report, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Clarity project', json_encode($report, JSON_THROW_ON_ERROR));
        $this->delete(route('agents.tools.disconnect', [$this->business, 'clarity']))->assertRedirect();
        $this->assertArrayNotHasKey('clarity', app(AgentTools::class)->forHire($hire, $this->business));
        $this->assertSame($report['metrics'], $this->runAndRead($hire->refresh())['metrics']);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->url() === self::CLARITY));
    }
}
