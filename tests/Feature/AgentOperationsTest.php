<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\ActivityLog;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentOperationsTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/services';

    private const PROFILE = ['name' => 'City Cycles', 'website' => self::URL, 'timezone' => 'Australia/Sydney'];

    private const SEO = ['role' => 'seo_auditor', 'actions' => ['audit' => 'automatic', 'recheck' => 'blocked'], 'url' => self::URL];

    private const EVENTS = [
        'role' => 'conversion_manager', 'actions' => ['reconcile' => 'approval'], 'url' => self::URL,
        'events_csv' => "source,reference\nprovider,PRIVATE-1234\nwebsite,PRIVATE-1234",
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        $this->withoutVite();
        Http::fake();
        Mail::fake();
        Queue::fake();
        $this->admin = $this->staff('admin');
        $this->actingAs($this->admin);
    }

    public function test_a_new_private_workspace_waits_for_the_owner_even_if_an_old_form_is_submitted(): void
    {
        $response = $this->post(route('admin.agents.store'), self::PROFILE + [
            'advertising_enabled' => true, 'google_ads_customer_id' => '1234567890', 'is_sandbox' => true,
        ])->assertSessionHasNoErrors();
        $business = Customer::where('name', self::PROFILE['name'])->where('website', self::URL)->sole();
        $response->assertRedirect(route('admin.agents.show', $business));
        $this->assertFalse($business->hasAdvertising());
        $this->assertFalse($business->is_sandbox);
        $this->assertNull($business->google_ads_customer_id);
        $this->assertFalse($business->users()->exists());
        $this->assertFalse(Invitation::where('customer_id', $business->id)->exists());
        $this->postJson(route('admin.agents.assign', $business), self::EVENTS)->assertJsonValidationErrors('hire');
        $this->assertFalse($business->agentHires()->exists());
        $hire = $this->assign($business, ['role' => 'conversion_manager']);
        $this->assertSame('pending', $hire->status);
        $this->assertFalse($hire->rules()->exists());
        $this->get(route('admin.agents.index'))->assertInertia(fn (Assert $page) => $page
            ->where('businesses', fn ($rows) => collect($rows)->contains(
                fn ($row) => $row['uuid'] === $business->uuid && $row['pending_count'] === 1 && $row['active_count'] === 0
            )));
        $this->assertFalse($business->campaigns()->exists());
        $this->assertFalse($business->adSpendCredit()->exists());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_legacy_manual_workspaces_still_support_all_seven_roles_without_payment_or_ad_setup(): void
    {
        $business = Customer::factory()->createQuietly(self::PROFILE + ['advertising_enabled' => false, 'agent_invite_only' => false]);

        foreach ([
            self::SEO,
            ['role' => 'tag_manager', 'actions' => ['inspect' => 'automatic'], 'container_id' => 'GTM-123'],
            self::EVENTS,
            ['role' => 'reporting_analyst', 'actions' => ['report' => 'automatic'], 'performance_csv' => "date,spend,clicks,conversions\n2026-10-10,73.35,90,4"],
            ['role' => 'paid_media_manager', 'actions' => ['review' => 'approval'], 'daily_budget' => '120.50'],
            ['role' => 'competitor_analyst', 'actions' => ['compare' => 'automatic'], 'competitor_url' => 'https://8.8.8.8/offer'],
            ['role' => 'ad_creative_producer', 'actions' => ['draft' => 'automatic'], 'brief' => "Bicycle servicing\nPrivate production notes"],
        ] as $settings) {
            $hire = $this->assign($business, $settings + [
                'url' => self::URL, 'billing_status' => 'paid', 'paid_through' => now()->addYear()->toIso8601String(),
                'payer_user_id' => $this->admin->id, 'billing_subscription_id' => 'untrusted',
            ]);
            $this->assertSame('active', $hire->status);
            $this->assertTrue($hire->operator_managed);
            $this->assertSame(self::PROFILE['timezone'], $hire->timezone);
            $this->assertSame('pending', $hire->billing_status);
            $this->assertNull($hire->paid_through);
            $this->assertNull($hire->payer_user_id);
            $this->assertNull($hire->billing_subscription_id);
            $this->assertFalse($hire->workItems()->exists());
        }

        $this->get(route('admin.agents.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Operations')->where('businesses', fn ($rows) => collect($rows)->contains(
                fn ($row) => $row['uuid'] === $business->uuid && $row['users_count'] === 0 && $row['active_count'] === 7
            )));
        $this->get(route('admin.agents.show', $business))->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Workspace')->where('operator', true)->where('canApprove', false)
            ->has('roles', 10)->has('hires', 7)->has('hires.0.settings.brief')->where('hires.0.modes.draft', 'automatic'));
        $logs = ActivityLog::where('user_id', $this->admin->id)->where('action', 'like', '%agents.assign')->get();
        $this->assertCount(7, $logs);
        foreach ($logs as $log) {
            $this->assertSame([], array_intersect(['events_csv', 'brief', 'performance_csv'], array_keys($log->properties['input'])));
        }
        $this->assertFalse($business->campaigns()->exists());
        $this->assertFalse($business->adSpendCredit()->exists());
        $this->assertFalse($this->admin->subscriptions()->exists());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_impersonation_never_confers_business_approval(): void
    {
        $customer = $this->business();
        $hire = $this->assign($customer, self::EVENTS);
        $owner = $this->member($customer, 'owner');
        $item = $this->requestWork($customer, $hire, 'reconcile');
        $this->withSession(['impersonate_user_id' => $owner->id])
            ->get(route('agents.workspace', $customer))
            ->assertNotFound();
        $this->post(route('agents.decide', [$customer, $item]), ['approve' => true])->assertForbidden();
        $this->assertSame('awaiting_approval', $item->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_only_the_owner_of_the_named_business_can_approve_and_the_client_receives_the_result_without_raw_inputs(): void
    {
        $customer = $this->business();
        $other = $this->business();
        $hire = $this->assign($customer, self::EVENTS);
        $owner = $this->member($customer, 'owner');
        $owner->customers()->attach($other, ['role' => 'owner']);
        $member = $this->member($customer, 'member');
        $outsider = $this->member($other, 'owner');
        $item = $this->requestWork($customer, $hire, 'reconcile');
        $decision = route('agents.decide', [$customer, $item]);
        $this->assertSame('awaiting_approval', $item->status);
        $this->post($decision, ['approve' => true])->assertForbidden();
        $this->actingAs($outsider)->get(route('agents.workspace', $customer))->assertNotFound();
        $this->post($decision, ['approve' => true])->assertNotFound();
        $this->actingAs($member)->get(route('agents.workspace', $customer))->assertInertia(fn (Assert $page) => $page
            ->where('operator', false)->where('canApprove', false)->missing('hires.0.settings'));
        $this->post($decision, ['approve' => true])->assertForbidden();
        $this->actingAs($owner)->post(route('agents.decide', [$other, $item]), ['approve' => true])->assertNotFound();
        Queue::assertNothingPushed();
        $queue = Queue::fake()->serializeAndRestore();
        $this->withSession(['active_customer_id' => $other->id])->post($decision, ['approve' => true])
            ->assertRedirect(route('agents.workspace', $customer));
        $this->postJson($decision, ['approve' => true])->assertJsonValidationErrors(['approval']);
        $this->assertSame($owner->id, $item->refresh()->approved_by);
        Queue::assertPushed(RunAgentWork::class, 1);
        $job = $queue->pushed(RunAgentWork::class)->sole();
        $this->assertSame([$customer->id, $hire->id, $item->id], [$job->customerId, $job->hireId, $job->itemId]);
        app()->call([$job, 'handle']);
        $this->assertSame('completed', $item->refresh()->status);
        $this->get(route('agents.workspace', [$customer, 'operator' => 1]))->assertDontSee('PRIVATE-1234')
            ->assertInertia(fn (Assert $page) => $page->component('Agents/Workspace')
                ->where('business.uuid', $customer->uuid)->where('canApprove', true)->where('operator', false)
                ->where('roles', [])->where('contacts', [])->where('invitations', [])
                ->missing('hires.0.settings')->missing('hires.0.modes')->missing('hires.0.requestKey')
                ->where('hires.0.items.0.report.title', 'Conversion reconciliation'));
        Http::assertNothingSent();
    }

    public function test_declining_a_request_keeps_the_job_off_the_queue(): void
    {
        $customer = $this->business();
        $item = $this->requestWork($customer, $this->assign($customer, self::EVENTS), 'reconcile');
        $this->actingAs($this->member($customer, 'owner'))->post(route('agents.decide', [$customer, $item]), ['approve' => false])
            ->assertRedirect(route('agents.workspace', $customer));
        $this->assertSame('cancelled', $item->refresh()->status);
        $this->assertSame('denied', $item->events()->latest('id')->first()->event);
        Queue::assertNothingPushed();
    }

    public function test_only_full_admins_can_create_assign_run_or_change_agents_even_for_a_business_the_caller_owns(): void
    {
        $customer = $this->business();
        $hire = $this->assign($customer, self::SEO);
        foreach ([$this->member($customer, 'member'), $this->member($customer, 'owner'), $this->staff('support')] as $user) {
            $this->actingAs($user)->get(route('admin.agents.show', $customer))->assertForbidden();
            $this->post(route('admin.agents.store'), self::PROFILE)->assertForbidden();
            $this->post(route('admin.agents.assign', $customer), self::EVENTS)->assertForbidden();
            $this->post(route('admin.agents.run', [$customer, $hire]), $this->requestData($hire))->assertForbidden();
            $this->post(route('admin.agents.transition', [$customer, $hire]), ['version' => 1, 'change' => 'cancel'])->assertForbidden();
        }
        $this->actingAs($this->admin);
        $this->assertSame('active', $hire->refresh()->status);
        $this->assertSame(1, $customer->agentHires()->count());
        config(['auth.admin_require_2fa' => true]);
        $this->post(route('admin.agents.run', [$customer, $hire]), $this->requestData($hire))
            ->assertRedirect()->assertSessionHas('requested_work');
        Queue::assertPushed(RunAgentWork::class, 1);
    }

    public function test_changes_reject_stale_versions_and_other_businesses_and_pause_revokes_queued_work(): void
    {
        $customer = $this->business();
        $other = $this->business();
        $hire = $this->assign($customer, self::SEO + ['weekly' => true]);
        $otherHire = $this->assign($other, self::SEO);
        $run = route('admin.agents.run', [$customer, $hire]);
        $transition = route('admin.agents.transition', [$customer, $hire]);
        $data = $this->requestData($hire);
        $pause = ['version' => $hire->scope_version, 'change' => 'pause'];
        $this->postJson(route('admin.agents.run', [$other, $hire]), $data)->assertNotFound();
        $this->postJson(route('admin.agents.transition', [$other, $hire]), $pause)->assertNotFound();
        $this->postJson(route('admin.agents.assign', $customer), self::SEO + ['hire' => $otherHire->uuid, 'version' => 1])
            ->assertJsonValidationErrors(['hire']);
        $this->postJson($run, ['action' => 'recheck'] + $data)->assertJsonValidationErrors(['action']);
        $this->postJson($run, ['version' => 99] + $data)->assertJsonValidationErrors(['hire']);
        Queue::assertNothingPushed();

        $item = $this->requestWork($customer, $hire);
        $this->assertSame('queued', $item->status);
        $this->assertSame(self::URL, $item->target);
        Queue::assertPushed(RunAgentWork::class, 1);
        $this->post($transition, $pause)->assertRedirect();
        $this->assertSame('paused', $hire->refresh()->status);
        $this->assertNull($hire->next_run_at);
        $this->assertSame('cancelled', $item->refresh()->status);
        $this->postJson($transition, ['change' => 'resume'] + $pause)->assertJsonValidationErrors(['hire']);
        $this->postJson(route('admin.agents.assign', $customer), self::SEO + ['hire' => $hire->uuid, 'version' => 1])
            ->assertJsonValidationErrors(['hire']);
        $this->post($transition, ['change' => 'resume', 'version' => $hire->scope_version])->assertRedirect();
        $this->assertSame('active', $hire->refresh()->status);
        $this->assertTrue($hire->next_run_at->isFuture());
        $this->post($transition, ['change' => 'cancel', 'version' => $hire->scope_version])->assertRedirect();
        $this->assertSame('cancelled', $hire->refresh()->status);
        $this->assertSame('active', $otherHire->refresh()->status);
        Http::assertNothingSent();
    }

    public function test_disabled_work_preserves_history_and_retired_advertising_and_sandbox_accounts_are_excluded(): void
    {
        $advertiser = Customer::factory()->createQuietly(['website' => null]);
        $sandbox = Customer::factory()->createQuietly(['website' => null, 'is_sandbox' => true]);
        $this->post(route('admin.agents.assign', $advertiser), self::SEO)->assertNotFound();
        config(['agent_work.customer_ids' => [$advertiser->id, $sandbox->id]]);
        $this->post(route('admin.agents.assign', $sandbox), self::SEO)->assertNotFound();
        $this->post(route('admin.agents.assign', $advertiser), self::SEO)->assertNotFound();
        $business = $this->business();
        $hire = $this->assign($business, self::SEO);
        config(['agent_work.enabled' => false]);
        $this->get(route('admin.agents.index'))->assertNotFound();
        $this->post(route('admin.agents.store'), self::PROFILE)->assertNotFound();
        $this->post(route('admin.agents.assign', $business), self::EVENTS)->assertNotFound();
        $this->post(route('admin.agents.run', [$business, $hire]), $this->requestData($hire))->assertNotFound();
        $this->get(route('admin.agents.show', $business))->assertInertia(fn (Assert $page) => $page
            ->where('enabled', false)->has('hires', 1));
        Queue::assertNothingPushed();
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => $role])));

        return $user;
    }

    private function member(Customer $business, string $role): User
    {
        $user = User::factory()->create();
        $user->customers()->attach($business, ['role' => $role]);

        return $user;
    }

    private function business(): Customer
    {
        return Customer::factory()->create(['advertising_enabled' => false, 'website' => self::URL]);
    }

    private function assign(Customer $business, array $settings): AgentHire
    {
        $this->post(route('admin.agents.assign', $business), $settings)
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.agents.show', $business));

        return $business->agentHires()->where('role', $settings['role'])->sole();
    }

    private function requestData(AgentHire $hire, string $action = 'audit'): array
    {
        return ['key' => (string) Str::uuid(), 'version' => $hire->scope_version, 'action' => $action];
    }

    private function requestWork(Customer $business, AgentHire $hire, string $action = 'audit'): AgentWorkItem
    {
        $this->post(route('admin.agents.run', [$business, $hire]), $this->requestData($hire, $action) + ['url' => 'https://8.8.8.8/'])
            ->assertSessionHasNoErrors()->assertRedirect();

        return $hire->workItems()->sole();
    }
}
