<?php

namespace Tests\Feature;

use App\Jobs\RecoverAgentDelivery;
use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentDeliveryIssue;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\DeliveryQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentRecoveryTest extends TestCase
{
    use DatabaseTransactions;

    private const PAGE = 'https://1.1.1.1/shop';

    private User $admin;

    private Customer $business;

    private AgentHire $hire;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'auth.admin_require_2fa' => false]);
        $this->withoutVite();
        $this->travelTo(now()->startOfSecond());
        Queue::fake();
        Mail::fake();
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($this->admin);
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney']);
        $this->url = route('admin.agents.delivery.recovery', $this->business);
        $this->hire = app(AgentHires::class)->assign($this->admin, $this->business, 'seo_auditor',
            ['url' => self::PAGE], ['audit' => 'automatic', 'recheck' => 'automatic'], true, null, null);
    }

    private function enable(): void
    {
        $this->post($this->url, ['admin' => $this->admin->id, 'previous' => null])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function failure(int $code = 503, array $headers = [], int $retry = 200): AgentWorkItem
    {
        Http::fake([self::PAGE => Http::sequence()->push('', $code, $headers)
            ->push('<html><head><title>Shop repairs</title></head><body><h1>Repairs</h1></body></html>', $retry)]);
        $this->hire->forceFill(['next_run_at' => now()])->save();
        $item = app(AgentWork::class)->due($this->hire);
        $this->assertNotNull($item);
        $this->execute($item);
        $this->assertSame('failed', $item->status);

        return $item;
    }

    private function execute(AgentWorkItem $item): void
    {
        app()->call([new RunAgentWork($this->business->id, $this->hire->id, $item->id), 'handle']);
        $item->refresh();
    }

    private function recover(): void
    {
        app()->call([new RecoverAgentDelivery($this->business->id), 'handle']);
    }

    public function test_default_off_only_current_admin_can_enable_and_historical_work_is_not_retried(): void
    {
        $user = User::factory()->create();
        $this->business->users()->attach($user, ['role' => 'owner']);
        $data = ['previous' => null, 'admin' => $this->admin->id];
        $this->postJson($this->url, ['previous' => null, 'admin' => $user->id])->assertJsonValidationErrors('admin');
        $this->actingAs($user)->postJson($this->url, $data)->assertForbidden();
        $this->actingAs($this->admin);
        $this->failure();
        $this->travel(10)->minutes();
        $this->recover();
        $this->assertDatabaseCount('agent_delivery_issues', 0);
        $this->enable();
        $this->postJson($this->url, $data)->assertJsonValidationErrors('admin');
        $this->recover();
        Queue::assertNotPushed(RunAgentWork::class);
        $this->assertSame($this->admin->id, AgentDeliveryIssue::sole()->assignee_id);
    }

    public function test_transient_read_retries_once_and_complete_report_clears_the_exception(): void
    {
        $this->enable();
        $first = $this->failure();
        $this->recover();
        Queue::assertNotPushed(RunAgentWork::class);
        $this->travel(5)->minutes();
        app()->call([new DispatchAgentWork, 'handle']);
        Queue::assertPushed(RecoverAgentDelivery::class, fn ($job) => $job->customerId === $this->business->id);
        $this->recover();
        $this->recover();
        Queue::assertPushed(RunAgentWork::class, 1);
        $replacement = $this->hire->workItems()->latest('id')->firstOrFail();
        $this->assertNotSame($replacement->uuid, $first->uuid);
        $this->assertSame('scheduled', $replacement->trigger);
        $this->assertSame($first->target, $replacement->target);
        $this->assertTrue(AgentDeliveryIssue::sole()->retries[0]['automatic']);
        $this->execute($replacement);
        $this->assertSame('completed', $replacement->status);
        $this->recover();
        $this->assertSame([], app(DeliveryQueue::class)->current($this->business));
        Http::assertSentCount(2);
        Mail::assertNothingOutgoing();
    }

    public function test_second_failure_escalates_once_with_due_date_and_reason(): void
    {
        $this->enable();
        $this->failure(retry: 502);
        $this->travel(6)->minutes();
        $this->recover();
        $this->execute($this->hire->workItems()->latest('id')->firstOrFail());
        $this->travel(7)->minutes();
        $this->recover();
        $this->recover();
        $ticket = AgentDeliveryIssue::sole();
        $this->assertSame($this->admin->id, $ticket->assignee_id);
        $this->assertSame(2, $ticket->version);
        $this->assertTrue($ticket->due_at->eq(now()->addHours(4)));
        $props = $this->get(route('admin.agents.index'))->assertOk()->viewData('page')['props'];
        $this->assertStringContainsString('automatic retry', $props['exceptions'][0]['recoveryReason']);
        $this->assertSame($this->admin->id, $props['recoverySettings'][0]['admin']);
        Queue::assertPushed(RunAgentWork::class, 1);
        Http::assertSentCount(2);
    }

    #[TestWith(['throttled'])]
    #[TestWith(['retry_after'])]
    #[TestWith(['mixed'])]
    #[TestWith(['manual'])]
    #[TestWith(['plan'])]
    #[TestWith(['publish'])]
    #[TestWith(['permission'])]
    #[TestWith(['acknowledged'])]
    public function test_never_replays_unsafe_or_manually_handled_work(string $case): void
    {
        $this->enable();
        $first = $this->failure($case === 'throttled' ? 429 : 503, $case === 'retry_after' ? ['Retry-After' => '3600'] : []);
        if ($case === 'mixed') {
            $this->hire->forceFill(['settings' => ['tool_ids' => ['clarity' => 123]] + $this->hire->settings])->save();
        }
        if ($case === 'manual') {
            $first->forceFill(['trigger' => 'manual'])->save();
        }
        if ($case === 'plan') {
            $first->forceFill(['request_key' => 'plan:'.$first->uuid])->save();
        }
        if ($case === 'publish') {
            $first->forceFill(['action' => 'publish_tag'])->save();
        }
        if ($case === 'permission') {
            $this->hire->rules()->update(['mode' => 'approval']);
        }
        if ($case === 'acknowledged') {
            $key = array_key_first(app(DeliveryQueue::class)->current($this->business));
            $this->post(route('admin.agents.delivery.update', [$this->business, $key]), ['version' => 0, 'operation' => 'acknowledge'])
                ->assertSessionHasNoErrors();
        }
        $this->travel(6)->minutes();
        $this->recover();
        $this->recover();
        $this->assertSame($case === 'acknowledged' ? null : $this->admin->id, AgentDeliveryIssue::sole()->assignee_id);
        $this->assertSame(1, $this->hire->workItems()->count());
        Queue::assertNotPushed(RunAgentWork::class);
        Http::assertSentCount(1);
    }

    public function test_disabling_after_enqueue_stops_the_replacement_before_it_reads(): void
    {
        $this->enable();
        $this->failure();
        $this->travel(6)->minutes();
        $this->recover();
        Queue::assertPushed(RunAgentWork::class, 1);
        $this->post($this->url, ['admin' => null, 'previous' => $this->admin->id])->assertSessionHasNoErrors();
        $next = $this->hire->workItems()->latest('id')->firstOrFail();
        $this->execute($next);
        $this->assertSame('cancelled', $next->status);
        Http::assertSentCount(1);
    }
}
