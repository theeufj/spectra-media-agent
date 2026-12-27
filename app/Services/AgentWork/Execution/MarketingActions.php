<?php

namespace App\Services\AgentWork\Execution;

use App\Jobs\ExecuteMarketingAction;
use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Marketing\DelegateFollowUps;
use App\Services\AgentWork\Marketing\MarketingManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final readonly class MarketingActions
{
    public function __construct(private Destinations $destinations, private AgentTools $tools) {}

    /** Only a worker or owner with the original follow-up and an active grant can use the link. */
    public function context(User $owner, Customer $business, string $uuid): array
    {
        $task = AgentFollowUp::forCustomer($business)->where('uuid', $uuid)
            ->whereIn('status', ['completed', 'needs_input'])->where('approved_by', $owner->id)->firstOrFail();
        $run = AgentInvestigation::forCustomer($business)->findOrFail($task->agent_investigation_id);
        $grant = app(DelegateFollowUps::class)->connection($owner, $business, $run);
        $brief = app(MarketingManager::class)->answer($grant, $run->uuid);
        $step = collect($brief['priorities'] ?? [])->firstWhere('follow_up.task_uuid', $uuid);
        abort_unless($step && $step['status'] === 'approved', 404);

        return ['uuid' => $uuid, 'title' => $step['title'], 'role' => $step['role'], 'status' => $task->status,
            'source' => route('agents.follow-ups.show', [$business, $run]),
            'step' => $task->step, 'result' => $task->result];
    }

    public function options(Customer $business, ?array $context): array
    {
        return array_filter($this->destinations->options($business), fn ($channel) => ! $context ||
            Destinations::CHANNELS[$channel]['agent'] === $context['role'], ARRAY_FILTER_USE_KEY);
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

    public function prepare(User $owner, Customer $business, string $channel, array $input, ?string $task): MarketingExecution
    {
        $this->tools->requireOwner($owner, $business);
        $destination = MarketingDestination::forCustomer($business)->where('channel', $channel)->firstOrFail();
        $hire = $this->check($owner, $business, $destination, $task);
        $input = $this->destinations->input($channel, $input);
        try {
            $snapshot = $this->destinations->adapter($channel)->prepare($business, $destination->binding, $input);
            $preview = $snapshot['preview'] ?? null;
            $payload = $snapshot['payload'] ?? null;
            if (! is_array($preview) || ! $preview || ! array_all($preview, fn ($v) => is_string($v))
                || ! is_array($payload) || ! $payload || strlen(json_encode($preview, JSON_THROW_ON_ERROR)) > 131072
                || strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > 262144) {
                throw new ExecutionBlocked('The full change could not be previewed safely.');
            }
        } catch (ExecutionBlocked $e) {
            throw $e;
        } catch (\Throwable) {
            throw new ExecutionBlocked('The destination could not be read. Check the connection before trying again.');
        }

        return DB::transaction(function () use ($business, $owner, $destination, $hire, $task, $preview, $payload) {
            $business = Customer::lockForUpdate()->findOrFail($business->id);
            $bound = MarketingDestination::forCustomer($business)->lockForUpdate()->findOrFail($destination->id);
            $current = $this->check($owner, $business, $bound, $task);
            if ($bound->revision !== $destination->revision || $current->id !== $hire->id || $current->scope_version !== $hire->scope_version) {
                throw new ExecutionBlocked('The assignment or destination changed. Preview again.');
            }
            $pending = MarketingExecution::forCustomer($business)->where('marketing_destination_id', $bound->id)
                ->whereIn('status', ['review', 'queued', 'running', 'unconfirmed'])->first();
            if ($pending) {
                throw new ExecutionBlocked('There is already a pending action for this destination. Finish or cancel it first.');
            }

            return MarketingExecution::create([
                'customer_id' => $business->id, 'marketing_destination_id' => $bound->id, 'channel' => $bound->channel,
                'agent_hire_id' => $hire->id, 'scope_version' => $hire->scope_version, 'revision' => $bound->revision,
                'follow_up_uuid' => $task, 'requested_by' => $owner->id, 'status' => 'review',
                'preview' => $preview, 'payload' => $payload, 'expires_at' => now()->addMinutes(15),
            ]);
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
            if ($cancel && in_array($action->status, ['review', 'queued'], true)) {
                $this->close($action, 'cancelled');

                return null;
            }
            if ($cancel || $action->status !== ($approver ? 'review' : 'queued')) {
                return null;
            }
            if ($action->expires_at->isPast()) {
                $this->close($action, 'expired');

                return null;
            }

            $owner = User::findOrFail($action->requested_by);
            $bound = MarketingDestination::forCustomer($business)->lockForUpdate()->findOrFail($action->marketing_destination_id);
            $hire = $this->check($owner, $business, $bound, $action->follow_up_uuid);
            if ($bound->channel !== $action->channel || $bound->revision !== $action->revision ||
                $hire->id !== $action->agent_hire_id || $hire->scope_version !== $action->scope_version ||
                ! $action->payload || (! $approver && ! $action->approved_at)) {
                throw new ExecutionBlocked('The destination or assignment changed. Cancel and preview again.');
            }

            if ($approver) {
                $action->update(['status' => 'queued', 'approved_at' => now()]);
                ExecuteMarketingAction::dispatch($business->id, $id)->afterCommit();

                return null;
            }
            $action->update(['status' => 'running', 'started_at' => now()]);

            return [$business, $bound, $action];
        });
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
            MarketingExecution::forCustomer($businessId)->whereKey($id)->where('status', 'queued')
                ->update(['status' => 'blocked', 'finished_at' => now(), 'payload' => null]);

            return;
        }
        if (! $context) {
            return;
        }
        [$business,$destination,$action] = $context;
        try {
            $receipt = $this->destinations->adapter($action->channel)->execute($business, $destination->binding, $action->payload);
            if (! is_string($receipt['reference'] ?? null) || ! is_string($receipt['summary'] ?? null)) {
                throw new \UnexpectedValueException;
            }
            $this->close($action, 'succeeded', array_intersect_key($receipt, ['reference' => true, 'summary' => true]));
        } catch (ExecutionBlocked) {
            $this->close($action, 'blocked');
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
