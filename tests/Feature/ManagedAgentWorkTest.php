<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ManagedAgentWorkTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/shop';

    private const EVENTS = ['url' => self::URL, 'events_csv' => "source,reference\nprovider,TEST-7\nwebsite,TEST-7"];

    private const CSV = "date,spend,clicks,conversions\n2026-09-26,65.50,15,2";

    private User $admin;

    private User $owner;

    private Customer $business;

    private AgentHires $hires;

    private AgentWork $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 9, 27)->setTime(1, 0));
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => []]);
        $this->business = Customer::factory()->create([
            'advertising_enabled' => false, 'website' => null, 'timezone' => 'Australia/Sydney',
        ]);
        $this->owner = User::factory()->create();
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->hires = app(AgentHires::class);
        $this->work = app(AgentWork::class);
        Http::fake();
        Queue::fake();
    }

    public function test_an_operator_can_assign_and_run_without_payment_or_advertising_and_duplicate_delivery_writes_one_report(): void
    {
        $hire = $this->conversion();
        $this->assertTrue($hire->operator_managed);
        $this->assertTrue($hire->hasWorkAccess());
        $this->assertFalse($hire->hasCurrentPayment());
        $this->assertNull($hire->paid_through);
        $this->assertNull($hire->billing_subscription_id);
        $this->assertNull($hire->next_run_at);

        $item = $this->request($hire);
        $this->assertTrue($this->request($hire)->is($item));
        $this->assertThrows(fn () => $this->request($hire, 'another'), ValidationException::class);
        $this->assertSame('queued', $item->status);
        $this->runItem($item);
        $this->runItem($item);
        $this->assertSame('completed', $item->refresh()->status);
        $this->assertSame(1, $item->attempts);
        $this->assertSame(['requested', 'started', 'completed'], $item->events()->orderBy('id')->pluck('event')->all());
        $this->assertSame('Conversion reconciliation', $item->events()->where('event', 'completed')->sole()->evidence['title']);
        $this->assertFalse($this->business->refresh()->hasAdvertising());
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->owner->subscriptions()->exists());
        $this->assertFalse($this->business->adSpendCredit()->exists());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_only_full_admins_assign_and_control_work_while_approvals_belong_to_business_owners(): void
    {
        $this->assertThrows(fn () => $this->hires->assign($this->owner, $this->business, 'conversion_manager', self::EVENTS,
            ['reconcile' => 'automatic'], false, null, null), HttpException::class);
        $hire = $this->conversion('approval');
        $this->assertThrows(fn () => $this->hires->pause($this->owner, $this->business, $hire->id), HttpException::class);
        $this->assertThrows(fn () => $this->work->request($this->owner, $this->business, $hire, 'reconcile', 'client'), HttpException::class);

        $waiting = $this->request($hire);
        $this->assertSame('awaiting_approval', $waiting->status);
        RunAgentWork::enqueue($waiting);
        Queue::assertNothingPushed();
        $this->runItem($waiting);
        $this->assertSame(0, $waiting->refresh()->attempts);
        $this->assertThrows(fn () => $this->work->decide($this->admin, $this->business, $waiting, true), HttpException::class);
        $denied = $this->work->decide($this->owner, $this->business, $waiting, false);
        $this->assertSame('cancelled', $denied->status);
        $this->assertThrows(fn () => $this->work->decide($this->owner, $this->business, $waiting, true), ValidationException::class);

        $next = $this->request($hire, 'next');
        $approved = $this->work->decide($this->owner, $this->business, $next, true);
        $this->assertSame($this->owner->id, $approved->approved_by);
        $this->runItem($approved);
        $this->assertSame('completed', $approved->refresh()->status);
    }

    public function test_promoting_a_pending_request_does_not_override_a_subscription_or_accept_a_late_payment(): void
    {
        $pending = $this->hires->open($this->owner, $this->business, 'conversion_manager', self::EVENTS);
        $managed = $this->conversion('automatic', $pending);
        $this->assertTrue($pending->is($managed));
        $late = $this->hires->recordPaidThrough($this->business->id, $managed->id, $this->owner->id,
            'sub_late', 'item_late', now()->addMonth());
        $this->assertFalse($late->hasCurrentPayment());
        $this->assertNull($late->billing_subscription_id);

        $this->hires->cancel($this->admin, $this->business, $managed->id);
        $new = $this->hires->open($this->owner, $this->business, 'conversion_manager', self::EVENTS);
        $paid = $this->hires->recordPaidThrough($this->business->id, $new->id, $this->owner->id,
            'sub_paid', 'item_paid', now()->addMonth());
        $this->assertThrows(fn () => $this->conversion('automatic', $paid), ValidationException::class);
        $this->assertFalse($paid->refresh()->operator_managed);
        $this->assertTrue($paid->hasCurrentPayment());
    }

    public function test_disabling_work_stops_queued_jobs_and_due_runs_without_mutating_access(): void
    {
        $weekly = $this->weekly();
        $this->travelTo($weekly->next_run_at);
        $queued = $this->request($this->conversion());
        config(['agent_work.enabled' => false]);
        $this->tick();
        $this->runItem($queued);
        $this->assertSame(0, $queued->refresh()->attempts);
        $this->assertFalse($weekly->workItems()->exists());
        $this->assertSame('active', $weekly->refresh()->status);
        Queue::assertNothingPushed();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_owner_revocation_blocks_the_approved_run_or_its_late_result(bool $claimed): void
    {
        $hire = $this->conversion('approval');
        $item = $this->work->decide($this->owner, $this->business, $this->request($hire), true);
        if ($claimed) {
            $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
            $this->assertNotNull($attempt);
        }
        $this->owner->customers()->detach($this->business);
        if ($claimed) {
            $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Former owner approved a result.')));
        } else {
            $this->runItem($item);
            $this->assertSame(0, $item->refresh()->attempts);
        }
        $this->assertSame('cancelled', $item->refresh()->status);
        $this->assertNotNull($item->finished_at);
        $this->assertSame('approval_revoked', $item->events()->where('event', 'cancelled')->sole()->evidence['reason']);
        $this->travel(6)->minutes();
        $this->tick();
        Queue::assertNothingPushed();

        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->runItem($item);
        $this->assertFalse($item->events()->where('event', 'completed')->exists());
        $this->assertSame('awaiting_approval', $this->request($hire, 'fresh')->status);
    }

    public function test_reassigning_invalidates_in_flight_work_old_editor_snapshots_and_blocked_permissions(): void
    {
        $hire = $this->conversion();
        $item = $this->request($hire);
        $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
        $this->assertNotNull($attempt);
        $changed = $this->conversion('blocked', $hire);
        $this->assertSame($hire->scope_version + 1, $changed->scope_version);
        $this->assertSame('cancelled', $item->refresh()->status);
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Stale run persisted.')));
        $this->assertThrows(fn () => $this->conversion('automatic', $hire), ValidationException::class);
        $this->assertThrows(fn () => $this->request($changed, 'blocked'), ValidationException::class);
        $this->assertThrows(fn () => $this->request($hire, 'stale'), ValidationException::class);
        $other = Customer::factory()->create(['advertising_enabled' => false]);
        $this->assertThrows(fn () => $this->work->request($this->admin, $other, $hire, 'reconcile', 'wrong'), ModelNotFoundException::class);
        $this->assertSame(1, $changed->workItems()->count());
    }

    public function test_lost_dispatch_is_recovered_without_republishing_and_interrupted_work_is_not_replayed(): void
    {
        $hire = $this->conversion();
        $item = $this->request($hire);
        $this->tick();
        Queue::assertNothingPushed();
        $this->travel(6)->minutes();
        $this->tick();
        Queue::assertPushed(RunAgentWork::class, fn ($job) => $job->itemId === $item->id);
        $this->runItem($item);
        $this->runItem($item);
        $this->assertSame(1, $item->events()->where('event', 'completed')->count());

        Queue::fake();
        $second = $this->request($hire, 'interrupted');
        $attempt = $this->work->claim($this->business->id, $hire->id, $second->id);
        $this->assertNotNull($attempt);
        $this->travel(6)->minutes();
        $this->tick();
        $this->tick();
        $this->assertSame('failed', $second->refresh()->status);
        $this->assertSame('expired', $second->failure['code']);
        $this->assertSame(1, $second->events()->where('event', 'failed')->count());
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('An expired run persisted.')));
        Queue::assertNothingPushed();
    }

    public function test_weekly_dispatch_keeps_local_time_over_dst_skips_missed_weeks_and_runs_once(): void
    {
        $hire = $this->weekly();
        $this->assertSame('2026-10-04 00:00:00', $hire->next_run_at->utc()->toDateTimeString());
        $this->assertSame('11:00', $hire->next_run_at->setTimezone('Australia/Sydney')->format('H:i'));
        $this->tick();
        Queue::assertNothingPushed();
        $this->travelTo($hire->next_run_at->addWeeks(2));
        $this->tick();
        $this->tick();
        $item = $hire->workItems()->sole();
        $this->assertSame('scheduled', $item->trigger);
        $this->assertSame('report', $item->action);
        $this->assertTrue($hire->refresh()->next_run_at->isFuture());
        $this->runItem($item);
        $this->tick();
        Queue::assertPushed(RunAgentWork::class, 1);
        $this->assertSame(1, $hire->workItems()->count());
    }

    public function test_pausing_and_cancelling_prevent_runs_and_resuming_creates_a_new_due_date(): void
    {
        $hire = $this->weekly('approval');
        $this->travelTo($hire->next_run_at);
        $this->tick();
        $waiting = $hire->workItems()->sole();
        $this->assertSame('awaiting_approval', $waiting->status);
        Queue::assertNothingPushed();
        $paused = $this->hires->pause($this->admin, $this->business, $hire->id);
        $this->assertSame('cancelled', $waiting->refresh()->status);
        $this->assertNull($paused->next_run_at);
        $this->travel(9)->days();
        $this->tick();
        $this->assertSame(1, $hire->workItems()->count());

        $active = $this->hires->resume($this->admin, $this->business, $hire->id);
        $this->assertTrue($active->next_run_at->isFuture());
        $this->travelTo($active->next_run_at);
        $this->tick();
        $second = $hire->workItems()->where('status', 'awaiting_approval')->sole();
        $this->work->decide($this->owner, $this->business, $second, true);
        $cancelled = $this->hires->cancel($this->admin, $this->business, $hire->id);
        $this->runItem($second);
        $this->assertSame('cancelled', $second->refresh()->status);
        $this->assertNull($cancelled->next_run_at);
        $this->assertThrows(fn () => $this->hires->resume($this->admin, $this->business, $hire->id), ValidationException::class);
    }

    public function test_failed_refresh_does_not_replace_a_saved_report(): void
    {
        $hire = $this->hires->assign($this->admin, $this->business, 'reporting_analyst',
            ['url' => self::URL, 'performance_csv' => self::CSV], ['report' => 'automatic'], false, null, null);
        $item = $this->work->request($this->admin, $this->business, $hire, 'report', 'csv');
        $this->runItem($item);
        $stored = $item->events()->where('event', 'completed')->sole()->evidence;
        $this->assertSame('65.50', $stored['metrics'][0]['value']);
        $updated = $this->hires->assign($this->admin, $this->business, 'reporting_analyst',
            ['url' => self::URL], ['report' => 'automatic'], false, $hire->uuid, $hire->scope_version);
        $failed = $this->work->request($this->admin, $this->business, $updated, 'report', 'snapshots');
        $this->runItem($failed);

        $this->assertSame('failed', $failed->refresh()->status);
        $this->assertSame('no_performance', $failed->failure['code']);
        $this->assertFalse($failed->events()->where('event', 'completed')->exists());
        $this->assertSame($stored, $item->events()->where('event', 'completed')->sole()->evidence);
    }

    #[TestWith(['conversion_manager', 'reconcile', self::EVENTS])]
    #[TestWith(['reporting_analyst', 'report', ['url' => self::URL, 'performance_csv' => self::CSV]])]
    #[TestWith(['paid_media_manager', 'review', ['url' => self::URL, 'performance_csv' => self::CSV, 'daily_budget' => '100.00']])]
    public function test_fixed_snapshots_cannot_be_scheduled_as_live_work(string $role, string $action, array $settings): void
    {
        $this->assertThrows(fn () => $this->hires->assign($this->admin, $this->business, $role, $settings,
            [$action => 'automatic'], true, null, null), ValidationException::class);
        $this->assertFalse(AgentHire::forCustomer($this->business)->exists());
    }

    private function conversion(string $mode = 'automatic', ?AgentHire $existing = null): AgentHire
    {
        return $this->hires->assign($this->admin, $this->business, 'conversion_manager', self::EVENTS,
            ['reconcile' => $mode], false, $existing?->uuid, $existing?->scope_version);
    }

    private function weekly(string $mode = 'automatic'): AgentHire
    {
        return $this->hires->assign($this->admin, $this->business, 'reporting_analyst', ['url' => self::URL],
            ['report' => $mode], true, null, null);
    }

    private function request(AgentHire $hire, string $key = 'first'): AgentWorkItem
    {
        return $this->work->request($this->admin, $this->business, $hire, 'reconcile', $key);
    }

    private function runItem(AgentWorkItem $item): void
    {
        (new RunAgentWork($item->customer_id, $item->agent_hire_id, $item->id))->handle($this->work, app(AgentCatalogue::class));
    }

    private function tick(): void
    {
        (new DispatchAgentWork)->handle($this->work, app(AgentCatalogue::class));
    }
}
