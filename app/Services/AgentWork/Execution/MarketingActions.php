<?php

namespace App\Services\AgentWork\Execution;

use App\Jobs\ExecuteMarketingAction;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Marketing\DelegateFollowUps;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class MarketingActions
{
    public function __construct(private Destinations $destinations, private AgentTools $tools, private ApprovedChanges $changes) {}

    /** A linked action also requires the original active connection or plan. */
    public function context(User $owner, Customer $business, string $uuid): array
    {
        $task = AgentFollowUp::forCustomer($business)->where('uuid', $uuid)
            ->whereIn('status', ['completed', 'needs_input'])->where('approved_by', $owner->id)->firstOrFail();
        $run = AgentInvestigation::forCustomer($business)->findOrFail($task->agent_investigation_id);
        $brief = app(DelegateFollowUps::class)->review($owner, $business, $run)['brief'];
        $step = collect($brief['priorities'] ?? [])->firstWhere('follow_up.task_uuid', $uuid);
        abort_unless($step && $step['status'] === 'approved', 404);

        return ['uuid' => $uuid, 'title' => $step['title'], 'role' => $step['role'], 'status' => $task->status,
            'source' => route('agents.follow-ups.show', [$business, $run]), 'from_plan' => $run->marketing_plan_id !== null,
            'step' => $task->step, 'result' => $task->result];
    }

    public function options(Customer $business, ?array $context): array
    {
        return $this->destinations->options($business, role: $context['role'] ?? null);
    }

    private function check(User $owner, Customer $business, MarketingDestination $destination, ?string $task): AgentHire
    {
        $this->tools->requireOwner($owner, $business);
        $hire = $this->destinations->hire($business, $destination);
        if (! $hire) {
            throw new ExecutionBlocked('This destination or assignment is no longer active.');
        }
        if ($task && $this->context($owner, $business, $task)['role'] !== $hire->role) {
            throw new ExecutionBlocked('The recommendation belongs to a different agent.');
        }

        return $hire;
    }

    public function prepare(User $owner, Customer $business, string $channel, array $input, ?string $task, ?ContentPost $post = null): MarketingExecution
    {
        $this->tools->requireOwner($owner, $business);
        if ($post) {
            abort_unless($post->customer_id === $business->id && $post->user_id === $owner->id
                && $post->channel === $channel && $input === $post->content && in_array($channel, Destinations::SOCIAL, true), 404);
        } elseif (isset($input['asset_uuid']) || in_array($channel, ['instagram', 'google_business_profile'], true)) {
            throw new ExecutionBlocked('Review this post in Content Studio.');
        }
        $destination = MarketingDestination::forCustomer($business)->where('channel', $channel)->first();
        if (! $destination) {
            throw new ExecutionBlocked('Connect a verified publishing destination before previewing.');
        }
        $hire = $this->check($owner, $business, $destination, $task);
        $input = $this->destinations->input($channel, $input);
        if ($channel === 'wordpress' && isset($input['restore_uuid'])) {
            MarketingExecution::forCustomer($business)->where('uuid', $input['restore_uuid'])->where('channel', 'wordpress')
                ->where('requested_by', $owner->id)->where('status', 'succeeded')->firstOrFail();
        }
        try {
            $snapshot = $this->destinations->adapter($channel)->prepare($business, $destination->binding, $input);
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ExecutionBlocked('The destination could not be read. Check the connection before trying again.');
        }

        return DB::transaction(function () use ($business, $owner, $destination, $hire, $task, $snapshot, $post) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $owner = User::findOrFail($owner->id);
            $bound = MarketingDestination::forCustomer($business)->lockForUpdate()->findOrFail($destination->id);
            $current = $this->check($owner, $business, $bound, $task);
            if ($bound->revision !== $destination->revision || $bound->target !== $destination->target || $bound->binding !== $destination->binding
                || $bound->channel !== $destination->channel || $current->id !== $hire->id || $current->scope_version !== $hire->scope_version) {
                throw new ExecutionBlocked('The assignment or destination changed. Preview again.');
            }
            $at = $post?->publish_at;
            if ($post) {
                $draft = ContentPost::forCustomer($business)->where('user_id', $owner->id)->lockForUpdate()->findOrFail($post->id);
                if ($draft->revision !== $post->revision || $draft->content !== $post->content || $draft->channel !== $post->channel
                    || $draft->publish_at?->timestamp !== $at?->timestamp || $draft->execution()->exists()) {
                    throw new ExecutionBlocked('This draft has changed. Refresh the calendar before reviewing it.');
                }
                if ($at && ! $at->isFuture()) {
                    throw new ExecutionBlocked('Choose a future time for this post.');
                }
                $snapshot['preview']['Publish time'] = $at ? $at->setTimezone($business->timezone ?: 'UTC')->format('D j M Y, H:i T (P)') : 'As soon as you approve';
            }

            return $this->changes->record($business, $owner, $bound, $hire, $snapshot, $post, $task);
        });
    }

    /** Serialise approvals and recheck the exact assignment and destination on each transition. */
    private function transition(Customer $business, int $id, ?User $approver, bool $cancel = false): ?array
    {
        return DB::transaction(function () use ($business, $id, $approver, $cancel) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $action = MarketingExecution::forCustomer($business)->lockForUpdate()->findOrFail($id);
            if ($approver) {
                $this->tools->requireOwner($approver, $business);
                abort_unless($action->requested_by === $approver->id, 404);
            }
            if ($cancel && in_array($action->status, ['review', 'queued', 'scheduled'], true)) {
                $this->close($action, 'cancelled');

                return null;
            }
            if ($cancel || $action->status !== ($approver ? 'review' : ($action->publish_at ? 'scheduled' : 'queued'))) {
                return null;
            }
            if (! $approver && $action->publish_at?->isFuture()) {
                return null;
            }
            if (! $action->expires_at->isFuture() || ($approver && $action->publish_at && ! $action->publish_at->isFuture())) {
                $this->close($action, 'expired');

                return null;
            }

            [$bound, $post] = $this->authorise($business, $action, $approver !== null);
            $other = MarketingExecution::forCustomer($business)->where('marketing_destination_id', $bound->id)->where('id', '!=', $action->id);
            if ((clone $other)->where('status', 'unconfirmed')->exists()) {
                throw new ExecutionBlocked('Verify the previous publication before proceeding.');
            }
            if ($approver && $action->publish_at && $action->content_post_id) {
                $this->changes->approve($business, $bound, $action, $post);

                return null;
            }
            if ($other->where('status', 'running')->exists()) {
                if (! $approver && $action->publish_at) {
                    return null; // The next dispatcher tick can claim it after the earlier write finishes.
                }
                throw new ExecutionBlocked('Another action is running on this destination.');
            }
            if ($approver) {
                $this->changes->approve($business, $bound, $action, $post);
                ExecuteMarketingAction::dispatch($business->id, $id)->afterCommit();

                return null;
            }
            $action->update(['status' => 'running', 'started_at' => now()]);

            return [$business, $bound, $action];
        });
    }

    /** Under the business lock, at approval, dispatch and immediately before each external write. */
    private function authorise(Customer $business, MarketingExecution $action, bool $approving): array
    {
        $owner = User::findOrFail($action->requested_by);
        $bound = MarketingDestination::forCustomer($business)->lockForUpdate()->findOrFail($action->marketing_destination_id);
        $hire = $this->check($owner, $business, $bound, $action->follow_up_uuid);
        if ($bound->channel !== $action->channel || $bound->revision !== $action->revision ||
            $hire->id !== $action->agent_hire_id || $hire->scope_version !== $action->scope_version ||
            ! $action->payload || (! $approving && ! $action->approved_at)) {
            throw new ExecutionBlocked('The destination or assignment changed. Cancel and preview again.');
        }
        if ($action->budget_investigation_id !== null) {
            app(PlanBudgetGuard::class)->authorise($business, $action);
        }

        $post = null;
        if ($action->content_post_id !== null) {
            $post = ContentPost::forCustomer($business)->where('user_id', $owner->id)->findOrFail($action->content_post_id);
            if ($post->channel !== $action->channel || $post->publish_at?->timestamp !== $action->publish_at?->timestamp) {
                throw new ExecutionBlocked('The post or publish time changed. Create another draft.');
            }
            if ($approving && isset($post->content['asset_uuid'])) {
                $image = app(PostImages::class)->snapshot($business, $post->content['asset_uuid'], $post->channel === 'instagram');
                if ($image !== ($action->payload['image'] ?? null)) {
                    throw new ExecutionBlocked('The approved image changed. Cancel and create a new preview.');
                }
            }
        }
        $this->changes->verify($business, $bound, $action, $post);

        return [$bound, $post];
    }

    /** Never hold database locks while waiting for the provider. */
    public function beforeWrite(MarketingExecution $claim): void
    {
        try {
            DB::transaction(function () use ($claim) {
                $business = Customer::lockForUpdate()->findOrFail($claim->customer_id);
                $current = MarketingExecution::forCustomer($business)->where('status', 'running')->lockForUpdate()->findOrFail($claim->id);
                if (! $current->expires_at->isFuture() || $current->publish_at?->isFuture()
                    || $claim->approval_digest !== $current->approval_digest || $claim->payload !== $current->payload) {
                    throw new ExecutionBlocked('The approved change expired or changed during verification.');
                }
                $this->authorise($business, $current, false);
            });
        } catch (\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            throw new ExecutionBlocked('This change is no longer authorised.');
        }
    }

    public function decide(User $owner, Customer $business, MarketingExecution $action, bool $cancel): void
    {
        $this->transition($business, $action->id, $owner, $cancel);
    }

    public function run(int $businessId, int $id): void
    {
        try {
            $context = $this->transition(Customer::findOrFail($businessId), $id, null);
        } catch (ExecutionBlocked|\Illuminate\Auth\Access\AuthorizationException|\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
            MarketingExecution::forCustomer($businessId)->whereKey($id)->whereIn('status', ['queued', 'scheduled'])
                ->update(['status' => 'blocked', 'finished_at' => now(), 'payload' => null]);

            return;
        }
        if (! $context) {
            return;
        }
        [$business, $destination, $action] = $context;
        try {
            $receipt = $this->destinations->adapter($action->channel)->execute($business, $destination->binding,
                $action->payload, fn () => $this->beforeWrite($action));
            $this->close($action, 'succeeded', $this->changes->receipt($receipt));
        } catch (ExecutionBlocked $e) {
            // Only our preflight messages are safe for the owner. Never expose provider errors.
            $this->close($action, 'blocked', $action->content_post_id ? ['summary' => $e->getMessage()] : null);
        } catch (\Throwable) {
            // Credentials and provider response bodies must never reach queue logs.
            $this->close($action, 'unconfirmed');
            throw new \RuntimeException('Marketing action '.$action->uuid.' needs provider reconciliation. Do not replay.');
        }
    }

    private function close(MarketingExecution $action, string $status, ?array $receipt = null): void
    {
        DB::transaction(function () use ($action, $status, $receipt) {
            $business = Customer::lockForUpdate()->findOrFail($action->customer_id);
            $current = MarketingExecution::forCustomer($business)->where('status', $action->status)
                ->lockForUpdate()->find($action->id);
            if (! $current) {
                // A lost worker may already have been flagged for manual verification.
                return;
            }
            $current->update(['status' => $status, 'finished_at' => now(), 'payload' => null, 'receipt' => $receipt]);
            if ($action->status === 'running' && $status !== 'unconfirmed') {
                MarketingDestination::forCustomer($business)->whereKey($action->marketing_destination_id)
                    ->whereNull('binding')->update(['target' => null]);
            }
            Log::info('Marketing execution finished', ['action' => $action->uuid, 'channel' => $action->channel, 'status' => $status]);
        });
    }
}
