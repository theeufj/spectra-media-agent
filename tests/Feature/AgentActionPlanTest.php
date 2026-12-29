<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentActionPlanTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/shop';

    private const EVENTS = ['url' => self::URL, 'events_csv' => "source,reference\nwebsite,A\nprovider,A"];

    private User $admin;

    private User $owner;

    private Customer $business;

    private AgentHire $hire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now('UTC')->setDate(2026, 2, 1)->setTime(1, 0));
        config(['agent_work.enabled' => true]);
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'website' => self::URL, 'timezone' => 'Australia/Sydney']);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->owner = User::factory()->create();
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->hire = app(AgentHires::class)->assign($this->admin, $this->business, 'conversion_manager', self::EVENTS,
            ['reconcile' => 'automatic'], false, null, null);
    }

    private function check(array $metrics, array $findings = [], bool $fail = false): AgentWorkItem
    {
        $work = app(AgentWork::class);
        $action = $this->hire->role === 'ad_creative_producer' ? 'draft' : 'reconcile';
        $item = $work->request($this->admin, $this->business, $this->hire, $action, (string) Str::uuid());
        $claimed = $work->claim($this->business->id, $this->hire->id, $item->id);
        $this->assertNotNull($claimed);
        if ($fail) {
            $work->fail($claimed, new AgentIssue('run_failed', 'Please retry.'));
        } else {
            $this->assertTrue($work->complete($claimed, fn () => [
                'title' => 'Check', 'summary' => 'Report',
                'metrics' => collect($metrics)->map(fn ($value, $label) => compact('label', 'value'))->values()->all(),
                'findings' => $findings, 'knowledge_warning' => 'owner-only',
            ]));
        }

        return $item->refresh();
    }

    private function step(string $key = 'verify_key_event'): array
    {
        $plan = app(ActionPlans::class)->current($this->hire);

        return collect($plan['actions'])->sole('key', $key);
    }

    private function decision(AgentWorkItem $item, int $revision, string $decision, string $key = 'verify_key_event'): void
    {
        $this->post(route('agents.plan.decide', [$this->business, $item]), compact('revision', 'decision', 'key'))
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
    }

    public function test_owner_priorities_decisions_and_measurement_follow_same_scope_on_subsequent_runs(): void
    {
        $metrics = ['GA4 sessions' => '52', 'GA4 key events' => '0', 'GTM tags' => '4', 'Duplicate rows' => '1'];
        $item = $this->check($metrics);
        $this->assertStringContainsString('4 tags', $this->step()['evidence']);
        $this->decision($item, 1, 'focus', 'duplicate_rows');
        $this->assertSame('duplicate_rows', app(ActionPlans::class)->current($this->hire)['actions'][0]['key']);
        $this->decision($item, 2, 'focus');
        $this->assertFalse($this->step('duplicate_rows')['focused']);
        $this->decision($item, 3, 'dismiss', 'duplicate_rows');
        $this->decision($item, 4, 'approve');
        $this->assertNull($item->refresh()->approved_at);
        $this->assertSame('approved', $this->step()['status']);
        $this->decision($item, 5, 'implement');
        $this->assertSame('0', $this->step()['baseline']);
        $this->travel(2)->days();
        $this->check(['GA4 key events' => '3'] + $metrics);
        $this->assertSame('awaiting_data', $this->step()['outcome']);
        $this->assertSame('dismissed', $this->step('duplicate_rows')['status']);
        $this->travel(6)->days();
        $latest = $this->check(['GA4 key events' => '5'] + $metrics);
        $step = $this->step();
        $this->assertTrue($step['focused']);
        $this->assertSame('5', $step['current']);
        $this->assertSame('improved', $step['outcome']);
        $this->assertSame('implemented', $step['status']);
        $reader = app(AgentReader::class);
        $result = $reader->report($this->hire);
        $this->assertSame($reader->report($this->hire, $latest->uuid), $result);
        $this->assertTrue($result['report']['next_steps_current']);
        $this->assertSame('improved', $result['report']['next_steps'][0]['outcome']);
        $this->assertStringNotContainsString('owner-only', json_encode($result));
        $this->assertStringNotContainsString('decisions', json_encode($result));
        $this->assertFalse($reader->report($this->hire, $item->uuid)['report']['next_steps_current']);
        $this->decision($latest, 1, 'confirm');
        $this->assertSame('confirmed', $this->step()['outcome']);
        $this->check(['GA4 key events' => '7'] + $metrics);
        $this->check($metrics);
        $this->assertSame('proposed', $this->step()['status']);
        $this->assertNull($this->step()['outcome']);
        $this->assertSame(5, $item->events()->where('event', 'plan_reviewed')->where('actor_user_id', $this->owner->id)->count());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_only_the_actual_owner_can_review_current_steps_and_an_old_post_cannot_approve_new_work(): void
    {
        $metrics = ['GA4 sessions' => 20, 'GA4 key events' => 0];
        $item = $this->check($metrics);
        $post = ['key' => 'verify_key_event', 'decision' => 'approve', 'revision' => 1];
        $url = route('agents.plan.decide', [$this->business, $item]);
        $other = Customer::factory()->create(['advertising_enabled' => false]);
        $this->post(route('agents.plan.decide', [$other, $item]), $post)->assertNotFound();
        $this->actingAs($this->admin)->post($url, $post)->assertForbidden();
        $member = User::factory()->create();
        $member->customers()->attach($this->business, ['role' => 'member']);
        $this->actingAs($member)->post($url, $post)->assertForbidden();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => $this->owner->id])->post($url, $post)->assertForbidden();
        $this->flushSession();
        $this->actingAs($this->owner)->postJson($url, ['decision' => 'implement'] + $post)->assertJsonValidationErrors('decision');
        $this->postJson($url, ['decision' => 'publish_tag'] + $post)->assertJsonValidationErrors('decision');
        $this->decision($item, 1, 'approve');
        $this->postJson($url, $post)->assertJsonValidationErrors('decision');
        $second = $this->check($metrics);
        $this->assertSame(2, $this->step()['observations']);
        $this->postJson($url, ['revision' => 2, 'decision' => 'implement'] + $post)->assertJsonValidationErrors('decision');
        $this->check([], fail: true);
        $this->assertSame([], $this->step()['decisions']);
        $this->postJson(route('agents.plan.decide', [$this->business, $second]), ['decision' => 'implement'] + $post)
            ->assertJsonValidationErrors('decision');
        $this->assertTrue(app(AgentReader::class)->report($this->hire)['work']['outdated']);
        $this->assertSame('approved', $this->step()['status']);
    }

    public function test_partial_reports_preserve_the_commitment_and_do_not_claim_a_result_or_copy_a_private_error(): void
    {
        $item = $this->check(['GA4 sessions' => 10, 'GA4 key events' => 0]);
        $this->decision($item, 1, 'approve');
        $this->decision($item, 2, 'implement');
        $this->travel(10)->days();
        $next = $this->check(['GA4 sessions' => 20, 'GA4 key events' => 10], [
            ['title' => 'Could not read confidential-name', 'detail' => 'sensitive message'],
        ]);
        $this->assertSame('awaiting_data', $this->step()['outcome']);
        $this->assertSame('implemented', $this->step()['status']);
        $this->assertNull($this->step()['current']);
        $this->assertSame(1, $this->step('check_access')['priority']);
        $snapshot = json_encode(ActionPlans::snapshot($next), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('confidential-name', $snapshot);
        $this->assertStringNotContainsString('sensitive message', $snapshot);
        $this->check(['GA4 sessions' => 10, 'GA4 key events' => 0]);
        $this->assertSame('unchanged', $this->step()['outcome']);
    }

    public function test_a_measured_onboarding_funnel_replaces_stale_advice_even_when_clarity_fails(): void
    {
        $this->check(['GA4 funnel' => 'onboarding', 'Clarity sessions (72h)' => 100, 'Clarity sessions with dead clicks (72h)' => '7%']);
        $missing = [['title' => 'Could not read Clarity', 'detail' => 'Unavailable']];
        $this->check([], $missing);
        $this->assertSame('proposed', $this->step('verify_onboarding')['status']);

        $metrics = [
            'GA4 funnel' => 'onboarding', 'GA4 funnel completion' => '100%',
            'GA4 active users at invitation_accepted' => 1, 'GA4 active users at business_setup_complete' => 1,
            'GA4 active users at source_connected' => 1, 'GA4 active users at report_viewed' => 1,
        ];
        $this->check($metrics, $missing);
        $steps = app(AgentReader::class)->report($this->hire)['report']['next_steps'];
        $this->assertContains('Check onboarding again with more journeys', array_column($steps, 'title'));
        $this->assertNotContains('Verify onboarding measurement', array_column($steps, 'title'));
        $this->assertSame(1, $this->step('check_access')['priority']);
        $this->assertSame('proposed', $this->step('clarity_dead_clicks')['status']);

        $this->check(['GA4 active users at invitation_accepted' => 2, 'GA4 funnel completion' => '50%'] + $metrics, $missing);
        $this->assertSame('proposed', $this->step('funnel_business_setup_complete')['status']);
        $this->assertNotContains('monitor_onboarding', array_column(app(ActionPlans::class)->current($this->hire)['actions'], 'key'));
    }

    public function test_measured_onboarding_preserves_owner_priorities_and_approvals_during_a_partial_import(): void
    {
        $item = $this->check(['GA4 funnel' => 'onboarding']);
        $this->decision($item, 1, 'focus', 'verify_onboarding');
        $metrics = [
            'GA4 funnel' => 'onboarding', 'GA4 funnel completion' => '75%',
            'GA4 active users at invitation_accepted' => 4, 'GA4 active users at business_setup_complete' => 3,
            'GA4 active users at source_connected' => 3, 'GA4 active users at report_viewed' => 3,
        ];
        $missing = [['title' => 'Could not read Clarity', 'detail' => 'Unavailable']];
        $next = $this->check($metrics, $missing);
        $this->assertTrue($this->step('verify_onboarding')['focused']);
        $this->decision($next, 1, 'unfocus', 'verify_onboarding');
        $this->decision($next, 2, 'approve', 'verify_onboarding');
        $this->check($metrics, $missing);
        $this->assertSame('approved', $this->step('verify_onboarding')['status']);
    }

    public function test_clarity_compares_only_fresh_windows_and_prioritises_worsening_friction(): void
    {
        $label = 'Clarity sessions with dead clicks (72h)';
        $key = 'clarity_dead_clicks';
        $item = $this->check(['Clarity sessions (72h)' => 100, $label => '7%']);
        $this->decision($item, 1, 'approve', $key);
        $this->decision($item, 2, 'implement', $key);
        $this->travel(72)->hours();
        $this->check(['Clarity sessions (72h)' => 100, $label => '9%']);
        $this->assertSame('awaiting_data', $this->step($key)['outcome']);
        $this->travel(31)->minutes();
        $this->check(['Clarity sessions (72h)' => 100, $label => '12%']);
        $this->assertSame('worsened', $this->step($key)['outcome']);
        $this->assertSame('7%', $this->step($key)['baseline']);
        $this->assertSame('12%', $this->step($key)['current']);
    }

    public function test_pausing_preserves_review_state_but_changing_scope_clears_it(): void
    {
        $metrics = ['GA4 sessions' => 20, 'GA4 key events' => 0];
        $item = $this->check($metrics);
        $this->decision($item, 1, 'approve');
        $hires = app(AgentHires::class);
        $this->hire = $hires->pause($this->admin, $this->business, $this->hire->id);
        $this->assertSame([], $this->step()['decisions']);
        $this->hire = $hires->resume($this->admin, $this->business, $this->hire->id);
        $this->check($metrics);
        $this->assertSame('approved', $this->step()['status']);
        $this->hire = $hires->assign($this->admin, $this->business, 'conversion_manager',
            ['url' => 'https://1.1.1.1/new'] + self::EVENTS, ['reconcile' => 'automatic'], false, $this->hire->uuid, $this->hire->scope_version);
        $this->assertNull(app(ActionPlans::class)->current($this->hire));
        $this->assertArrayNotHasKey('next_steps', app(AgentReader::class)->report($this->hire)['report']);
        $this->check($metrics);
        $this->assertSame('proposed', $this->step()['status']);
        $this->assertSame(1, $this->step()['observations']);
    }

    public function test_drafts_require_fresh_review_and_manual_outcomes_never_come_from_aggregate_counts(): void
    {
        $this->hire = app(AgentHires::class)->assign($this->admin, $this->business, 'ad_creative_producer',
            ['url' => self::URL, 'brief' => 'Review our website tracking.'], ['draft' => 'automatic'], false, null, null);
        $metrics = ['Headlines' => 5, 'Descriptions' => 3, 'Ad conversions' => 8];
        $item = $this->check($metrics);
        $this->decision($item, 1, 'approve', 'review_draft');
        $this->decision($item, 2, 'approve', 'test_headlines');
        $this->decision($item, 3, 'implement', 'test_headlines');
        $this->travel(9)->days();
        $latest = $this->check(['Ad conversions' => 30] + $metrics);
        $this->assertSame('proposed', $this->step('review_draft')['status']);
        $this->assertTrue($this->step('test_headlines')['manual']);
        $this->assertSame('awaiting_data', $this->step('test_headlines')['outcome']);
        $this->decision($latest, 1, 'no_improvement', 'test_headlines');
        $this->assertSame('no_improvement', $this->step('test_headlines')['outcome']);
        $followUp = $this->check($metrics);
        $this->assertStringContainsString('owner reported no improvement', $this->step('review_draft')['action']);
        $this->decision($followUp, 1, 'reopen', 'test_headlines');
        $this->assertSame('proposed', $this->step('test_headlines')['status']);
    }
}
