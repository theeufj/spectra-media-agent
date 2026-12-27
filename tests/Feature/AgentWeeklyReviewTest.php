<?php

namespace Tests\Feature;

use App\Models\AgentWeeklyReview;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\WorkspaceInvitations;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentWeeklyReviewTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private User $owner;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'auth.admin_require_2fa' => false]);
        Mail::fake();
        $this->travelTo(CarbonImmutable::parse('2027-02-01 00:15', 'Australia/Sydney')->utc());
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->business->forceFill(['website' => 'https://example.org', 'timezone' => 'Australia/Sydney'])->save();
        $this->actingAs($this->owner);
        $this->url = route('agents.weekly-review.show', $this->business);
    }

    private function report(string $week, string $status = 'completed', bool $missing = false): AgentWorkItem
    {
        $item = $this->business->agentHires()->sole()->workItems()->create([
            'customer_id' => $this->business->id, 'trigger' => 'scheduled', 'request_key' => (string) Str::uuid(),
            'action' => 'audit', 'target' => 'https://example.org', 'scope_version' => 1,
            'status' => $status, 'deadline_at' => now(),
        ]);
        $item->forceFill(['finished_at' => CarbonImmutable::parse($week, 'Australia/Sydney')->utc()])->save();
        if ($status === 'completed') {
            $item->record('completed', null, ['title' => 'SEO audit', 'summary' => 'private-analysis', 'findings' => $missing ? [['title' => 'Could not read GA4']] : []]);
        }

        return $item;
    }

    private function values(string $week = '2027-01-25'): array
    {
        return ['week' => $week, 'timezone' => 'Australia/Sydney', 'revision' => 0, 'reports' => 1, 'issues' => 0, 'staff' => 0, 'baseline' => 2400, 'delivery' => 300, 'review' => 60,
            'upkeep' => 60, 'rework' => 60, 'setup' => 120, 'due' => 5, 'accepted' => 5, 'quality' => true, 'safe' => true];
    }

    /** @phpstan-impure Each request reads the current database and local clock. */
    private function props(string $date = '2027-01-25'): array
    {
        return $this->get($this->url.'?week='.$date)->assertOk()->assertDontSee('private-analysis')->viewData('page')['props'];
    }

    public function test_four_closed_weeks_use_total_minutes_and_do_not_round_a_miss_into_a_pass(): void
    {
        foreach (['2027-01-04', '2027-01-11', '2027-01-18', '2027-01-25'] as $day) {
            $this->report($day);
            $this->post($this->url, $this->values($day))->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame(['weeks' => 4, 'result' => ['baseline' => 9600, 'human' => 1920, 'saved' => 7680, 'percent' => 80, 'met' => true]], $this->props()['pilot']);
        $this->assertTrue($this->get($this->url)->assertOk()->viewData('page')['props']['pilot']['result']['met']);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->assertTrue($this->actingAs($admin)->get(route('admin.agents.weekly-review', $this->business))
            ->assertOk()->viewData('page')['props']['pilot']['result']['met']);
        $this->actingAs($this->owner);
        $this->post($this->url, ['revision' => 1, 'delivery' => 301] + $this->values())->assertSessionHasNoErrors();
        $this->assertFalse($this->props()['pilot']['result']['met']);
        $this->assertSame(79, $this->props()['pilot']['result']['percent']);
        $this->assertSame(5, AgentWeeklyReview::forCustomer($this->business)->count());
        $this->assertNull($this->props('2027-02-01')['pilot']['result']);
    }

    public function test_operators_are_counted_once_by_local_log_week_and_a_changed_record_needs_review(): void
    {
        $item = $this->report('2027-01-25 00:01');
        $this->report('2027-01-24 23:59');
        $this->report('2027-01-25', 'failed');
        $this->report('2027-01-25', 'completed', true);
        $this->report('2027-01-25', 'partial');
        $withIssues = ['issues' => 3] + $this->values();
        $this->assertSame(3, $this->props()['agents'][0]['issues']);
        $this->post($this->url, $withIssues)->assertSessionHasNoErrors();
        $this->postJson($this->url, $withIssues)->assertJsonValidationErrors('week');
        $this->travelTo(CarbonImmutable::parse('2027-01-31 23:59', 'Australia/Sydney')->utc());
        $item->record('staff_time', null, [], 12);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 00:15', 'Australia/Sydney')->utc());
        $item->record('staff_time', null, [], 19);
        $changed = $this->props()['weeks'][3];
        $this->assertSame('Activity changed · review again', $changed['reason']);
        $this->assertNull($changed['score']);
        $this->postJson($this->url, ['revision' => 1] + $withIssues)->assertJsonValidationErrors('week');
        $this->post($this->url, ['revision' => 1, 'staff' => 12] + $withIssues)->assertSessionHasNoErrors();
        $this->assertSame(492, $this->props()['weeks'][3]['score']['human']);
        $this->assertSame(19, $this->props('2027-02-01')['weeks'][3]['staff']);
    }

    public function test_failed_quality_missing_work_and_critical_incidents_withhold_results(): void
    {
        $this->post($this->url, ['reports' => 0] + $this->values())->assertSessionHasNoErrors();
        $this->assertSame('No usable reports', $this->props()['weeks'][3]['reason']);
        $this->report('2027-01-25');
        foreach ([['accepted' => 4], ['quality' => false], ['safe' => false]] as $i => $edit) {
            $this->post($this->url, ['revision' => $i + 1] + $edit + $this->values())->assertSessionHasNoErrors();
            $this->assertNull($this->props()['weeks'][3]['score']);
        }
        $this->postJson($this->url, ['accepted' => 6, 'baseline' => 0] + $this->values())->assertJsonValidationErrors(['accepted', 'baseline']);
        $this->get($this->url.'?week=2027-02-08')->assertNotFound();
        $this->get($this->url.'?week=2027-01-26')->assertNotFound();
        $this->get($this->url.'?week=2027-02-31')->assertNotFound();
    }

    public function test_a_review_made_before_the_local_week_ends_requires_confirmation_after_it_closes(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-31 23:59', 'Australia/Sydney')->utc());
        $this->report('2027-01-25');
        $this->post($this->url, $this->values())->assertSessionHasNoErrors();
        $this->assertSame('Week in progress', $this->props()['weeks'][3]['reason']);
        $this->travel(1)->minute();
        $this->assertSame('Week ended · confirm review', $this->props()['weeks'][3]['reason']);
        $this->post($this->url, ['revision' => 1] + $this->values())->assertSessionHasNoErrors();
        $this->assertTrue($this->props()['weeks'][3]['comparable']);
    }

    public function test_only_owner_can_record_and_operator_view_exposes_no_private_report(): void
    {
        $this->report('2027-01-25');
        $this->post($this->url, $this->values())->assertSessionHasNoErrors();
        $member = User::factory()->create();
        $this->actingAs($member)->get($this->url)->assertNotFound();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->get($this->url)->assertNotFound();
        $this->post($this->url, $this->values())->assertNotFound();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($admin)->get(route('admin.agents.weekly-review', $this->business).'?week=2027-01-25')
            ->assertOk()->assertDontSee('private-analysis')->assertSee('SEO Auditor');
        $this->post($this->url, $this->values())->assertNotFound();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => $admin->id])->post($this->url, $this->values())->assertForbidden();
        $this->assertSame(1, AgentWeeklyReview::forCustomer($this->business)->count());
    }
}
