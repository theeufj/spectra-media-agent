<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\ExecutionChannel;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\Execution\WordPressPage;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Tests\TestCase;

final class MarketingLifecycleTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['host' => '1.1.1.1', 'page_id' => 17, 'username' => 'editor', 'application_password' => 'private-binding-value'];

    private const APPROVE = ['decision' => 'approve', 'confirm' => true];

    private User $owner;

    private Customer $business;

    private ExecutionChannel&MockObject $adapter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = $this->workspace();
        Queue::fake();
        $this->adapter = $this->createMock(ExecutionChannel::class);
        $this->adapter->method('prepare')->willReturn([
            'preview' => ['New title' => 'Private page preview'],
            'payload' => ['title' => 'Private page preview', 'snapshot' => 'private-snapshot'],
        ]);
        $this->app->instance(WordPressPage::class, $this->adapter);
        app(Destinations::class)->bind($this->business, 'wordpress', self::BINDING);
    }

    private function workspace(): Customer
    {
        auth()->forgetGuards();
        $workspace = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor']);
        $workspace->users()->attach($this->owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->actingAs($this->owner)->post(route('agents.setup', $workspace), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $workspace->refresh();
    }

    private function prepare(): MarketingExecution
    {
        $this->post(route('agents.execution.preview', $this->business), [
            'channel' => 'wordpress', 'input' => ['title' => 'Private page preview'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $action = MarketingExecution::forCustomer($this->business)->where('status', 'review')->sole();
        self::assertNull($action->follow_up_uuid);
        self::assertNull($action->approved_at);
        self::assertStringNotContainsString('private-snapshot', $action->getRawOriginal('payload'));

        return $action;
    }

    private function decide(MarketingExecution $action, array $input): void
    {
        $this->post(route('agents.execution.decide', [$this->business, $action]), $input)
            ->assertSessionHasNoErrors()->assertRedirect();
    }

    private function queued(): MarketingExecution
    {
        $action = $this->prepare();
        $this->decide($action, self::APPROVE);
        self::assertSame('queued', $action->refresh()->status);
        self::assertNotNull($action->approved_at);

        return $action;
    }

    private function executeJob(MarketingExecution $action): void
    {
        (new ExecuteMarketingAction($this->business->id, $action->id))->handle(app(MarketingActions::class));
    }

    private function closed(MarketingExecution $action, string $status): void
    {
        self::assertSame($status, $action->refresh()->status);
        self::assertNotNull($action->finished_at);
        self::assertNull($action->payload);
    }

    public function test_approval_requires_confirmation_and_cancellation_survives_late_jobs(): void
    {
        $this->adapter->expects(self::never())->method('execute');
        $review = $this->prepare();
        $this->post(route('agents.execution.decide', [$this->business, $review]), ['decision' => 'approve'])
            ->assertSessionHasErrors('confirm');
        self::assertSame('review', $review->refresh()->status);
        $this->decide($review, ['decision' => 'cancel']);
        $this->decide($review, self::APPROVE);
        $this->closed($review, 'cancelled');
        Queue::assertNotPushed(ExecuteMarketingAction::class);

        $action = $this->queued();
        $this->decide($action, self::APPROVE);
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        $this->decide($action, ['decision' => 'cancel']);
        $this->executeJob($action);
        $this->closed($action, 'cancelled');
    }

    public function test_expiry_and_a_paused_hire_block_even_a_previously_approved_job(): void
    {
        $this->adapter->expects(self::never())->method('execute');
        $action = $this->queued();
        $this->travel(16)->minutes();
        $this->executeJob($action);
        $this->closed($action, 'expired');

        $next = $this->queued();
        $this->business->agentHires()->where('role', 'seo_auditor')->update(['status' => 'paused']);
        $this->executeJob($next);
        $this->closed($next, 'blocked');
    }

    public function test_rebinding_cancels_old_approvals_and_late_delivery_cannot_hit_the_new_page(): void
    {
        $this->adapter->expects(self::never())->method('execute');
        $action = $this->queued();
        app(Destinations::class)->bind($this->business, 'wordpress', ['page_id' => 18] + self::BINDING);
        $this->executeJob($action);
        $this->closed($action, 'cancelled');
    }

    public function test_action_is_private_to_the_requesting_owner_and_the_exact_workspace(): void
    {
        $this->adapter->expects(self::never())->method('execute');
        $action = $this->prepare();
        $index = route('agents.execution.index', $this->business);
        $decide = route('agents.execution.decide', [$this->business, $action]);
        $this->get($index)->assertOk()->assertSee('Private page preview')
            ->assertDontSee('private-binding-value')->assertDontSee('private-snapshot');

        // Even the same owner cannot submit this action against a different workspace.
        $other = $this->workspace();
        $this->post(route('agents.execution.decide', [$other, $action]), self::APPROVE)->assertNotFound();
        $this->get(route('agents.execution.index', $other))->assertOk()->assertDontSee('Private page preview');
        $coOwner = User::factory()->create();
        $this->business->users()->attach($coOwner, ['role' => 'owner']);
        $this->actingAs($coOwner)->get($index)->assertOk()->assertDontSee('Private page preview');
        $this->post($decide, self::APPROVE)->assertNotFound();
        $this->post($decide, ['decision' => 'cancel'])->assertNotFound();

        $this->actingAs(User::factory()->create())->get($index)->assertNotFound();
        $this->post($decide, self::APPROVE)->assertNotFound();
        $this->actingAs($this->owner);
        self::assertSame('review', $action->refresh()->status);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
    }

    public static function knownOutcomes(): array
    {
        return [['succeeded'], ['blocked']];
    }

    #[DataProvider('knownOutcomes')]
    public function test_revoke_during_execution_releases_the_target_only_after_a_known_outcome(string $status): void
    {
        $action = $this->queued();
        $destination = MarketingDestination::forCustomer($this->business)->sole();
        $target = $destination->target;
        self::assertNotNull($target);
        $duringExecution = null;
        $this->adapter->expects(self::once())->method('execute')->willReturnCallback(
            function () use ($status, $destination, &$duringExecution) {
                app(Destinations::class)->bind($this->business, 'wordpress', null);
                $duringExecution = $destination->refresh()->target;
                if ($status === 'blocked') {
                    throw new ExecutionBlocked('No write attempted.');
                }

                return ['reference' => 'page 17', 'summary' => 'Verified title.'];
            }
        );
        $this->executeJob($action);
        self::assertSame($target, $duringExecution);
        $this->closed($action, $status);
        self::assertNull($destination->refresh()->binding);
        self::assertNull($destination->target);
        $this->executeJob($action);
    }

    public function test_worker_disappearing_after_claim_holds_the_revoked_target_without_replay(): void
    {
        $this->adapter->expects(self::never())->method('execute');
        $action = $this->queued();
        $action->update(['status' => 'running', 'started_at' => now()]);
        $destination = MarketingDestination::forCustomer($this->business)->sole();
        $target = $destination->target;
        self::assertNotNull($target);
        app(Destinations::class)->bind($this->business, 'wordpress', null);
        self::assertNull($destination->refresh()->binding);
        self::assertSame($target, $destination->target);
        $this->travel(6)->minutes();
        ExecuteMarketingAction::expire();
        $this->executeJob($action);
        $this->closed($action, 'unconfirmed');
        self::assertSame($target, $destination->refresh()->target);
    }

    public static function outcomes(): array
    {
        return [['applied', 'confirmed_applied'], ['not-applied', 'confirmed_absent']];
    }

    #[DataProvider('outcomes')]
    public function test_unconfirmed_write_requires_verified_reconciliation_before_releasing_revoked_target(string $outcome, string $status): void
    {
        $this->adapter->expects(self::once())->method('execute')->willThrowException(new RuntimeException('private timeout detail'));
        $action = $this->queued();
        try {
            $this->executeJob($action);
            self::fail('The simulated timeout must reach the worker.');
        } catch (RuntimeException $error) {
            self::assertStringNotContainsString('private timeout detail', $error->getMessage());
        }
        $this->executeJob($action);
        $this->closed($action, 'unconfirmed');
        $other = $this->workspace();
        $destinations = app(Destinations::class);
        $destination = MarketingDestination::forCustomer($this->business)->sole();
        $target = $destination->target;
        self::assertNotNull($target);
        $this->artisan('agents:execution-bind', [
            'business' => $this->business->uuid, 'channel' => 'wordpress', '--revoke' => true,
        ])->assertSuccessful();
        self::assertNull($destination->refresh()->binding);
        self::assertSame($target, $destination->target);

        try {
            $destinations->bind($other, 'wordpress', self::BINDING);
            self::fail('A second workspace claimed a destination with an unresolved write.');
        } catch (ExecutionBlocked|UniqueConstraintViolationException) {
            self::assertFalse(MarketingDestination::forCustomer($other)->exists());
        }

        $args = ['business' => $this->business->uuid, 'action' => $action->uuid, 'outcome' => $outcome];
        $command = 'agents:execution-reconcile';
        $this->artisan($command, $args)->assertFailed();
        $this->artisan($command, ['business' => $other->uuid, '--confirm-checked' => true] + $args)->assertFailed();
        $this->closed($action, 'unconfirmed');
        self::assertSame($target, $destination->refresh()->target);
        $this->artisan($command, $args + ['--confirm-checked' => true])->assertSuccessful();
        $opposite = $outcome === 'applied' ? 'not-applied' : 'applied';
        $this->artisan($command, ['outcome' => $opposite, '--confirm-checked' => true] + $args)->assertFailed();
        $this->executeJob($action);
        $this->closed($action, $status);
        self::assertNull($destination->refresh()->target);
        $destinations->bind($other, 'wordpress', self::BINDING);
        self::assertSame($target, MarketingDestination::forCustomer($other)->sole()->target);
    }
}
