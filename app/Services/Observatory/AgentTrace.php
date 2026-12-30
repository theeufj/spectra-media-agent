<?php

namespace App\Services\Observatory;

use App\Models\AgentActivity;
use App\Models\AgentRun;
use App\Models\AiCost;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\ExceptionLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Scoped to the request/worker attempt. Nested synchronous dispatch gets a separate frame. */
final class AgentTrace
{
    private array $stack = [];

    public bool $scheduled = false;

    public function current(): array
    {
        return $this->stack ? $this->stack[array_key_last($this->stack)] : [];
    }

    private function initiator(): array
    {
        if ($this->scheduled) {
            return ['origin' => 'schedule', 'actor_id' => null];
        }
        $user = auth()->hasUser() ? auth()->id() : null;

        return ['origin' => $user ? 'user' : (app()->runningInConsole() ? 'console' : 'request'), 'actor_id' => $user];
    }

    /** Passed to the queue as opaque identifiers, never the job input. */
    public function envelope(object $job): array
    {
        $parent = $this->current();
        $props = [];
        foreach ((array) $job as $key => $value) {
            // The deployment jobs store their models in protected properties.
            $name = last(explode("\0", (string) $key));
            if (in_array($name, ['campaign', 'customer', 'campaignId', 'customerId'], true)) {
                $props[$name] = $value;
            }
        }
        $campaign = $props['campaign'] ?? null;
        $customer = $props['customer'] ?? null;
        $campaignId = $campaign instanceof Campaign ? $campaign->getKey() : ($props['campaignId'] ?? null);
        $customerId = $customer instanceof Customer ? $customer->getKey() : ($campaign instanceof Campaign ? $campaign->customer_id : ($props['customerId'] ?? null));

        return [
            ...($parent ? ['origin' => $parent['origin'], 'actor_id' => $parent['actor_id']] : $this->initiator()),
            'trace_id' => $parent['trace_id'] ?? (string) Str::uuid(),
            'parent_run_id' => $parent['run_id'] ?? null,
            'campaign_id' => is_int($campaignId) ? $campaignId : null,
            'customer_id' => is_int($customerId) ? $customerId : null,
        ];
    }

    public function begin(string $job, array $context, ?string $queueId = null, int $attempt = 1): void
    {
        $row = [
            'run_id' => (string) Str::uuid(), 'trace_id' => $context['trace_id'] ?? $queueId ?? (string) Str::uuid(),
            'parent_run_id' => $context['parent_run_id'] ?? null, 'queue_id' => $queueId,
            'attempt' => $attempt, 'job' => class_basename($job), 'origin' => $context['origin'] ?? 'unknown',
            'actor_id' => $context['actor_id'] ?? null, 'campaign_id' => $context['campaign_id'] ?? null,
            'customer_id' => $context['customer_id'] ?? null, 'status' => 'running',
        ];
        $this->stack[] = [...$row, 'persisted' => false];
        $this->observe(function () use ($row) {
            DB::table('agent_executions')->insert([...$row, 'started_at' => now()->format('Y-m-d H:i:s.u')]);
            $this->stack[array_key_last($this->stack)]['persisted'] = true;
        });
    }

    /** Bind only the current batch item. Callers always release it in finally. */
    public function target(?Campaign $campaign): void
    {
        $key = array_key_last($this->stack);
        if ($key === null) {
            return;
        }
        $this->stack[$key]['campaign_id'] = $campaign?->getKey();
        $this->stack[$key]['customer_id'] = $campaign?->customer_id;
    }

    public function beginDirect(object $job): void
    {
        if (! $this->current()) {
            $this->begin($job::class, $this->envelope($job));
        }
    }

    public function finish(?string $queueId = null, ?string $status = null): void
    {
        $frame = $this->current();
        if (! $frame || $frame['queue_id'] !== $queueId) {
            return;
        }
        array_pop($this->stack);
        if (! $frame['persisted']) {
            return;
        }
        $this->observe(function () use ($frame, $status) {
            DB::table('agent_executions')->where('run_id', $frame['run_id'])->update([
                'finished_at' => now()->format('Y-m-d H:i:s.u'),
                'status' => $status ?? ($frame['status'] === 'running' ? 'finished' : $frame['status']),
            ]);
        });
    }

    public function step(string $event, string $status, array $evidence = [], ?int $campaignId = null): void
    {
        $frame = $this->current();
        $this->observe(function () use ($frame, $event, $status, $evidence, $campaignId) {
            if (! $frame) {
                $this->begin($event, [...$this->initiator(), 'campaign_id' => $campaignId]);
            }
            try {
                $current = $this->current();
                if (! $current['persisted']) {
                    return;
                }
                $safe = Evidence::safe($evidence);
                $data = json_encode($safe, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                DB::table('agent_steps')->insert([
                    'run_id' => $current['run_id'], 'campaign_id' => $campaignId ?? $current['campaign_id'],
                    'event' => Evidence::code($event) ?? 'event', 'status' => Evidence::code($status) ?? 'unknown',
                    'created_at' => now()->format('Y-m-d H:i:s.u'),
                    'evidence' => strlen($data) > 32768 ? '{"status":"evidence_too_large"}' : $data,
                ]);
                if (in_array($status, ['failed', 'rejected', 'unverified', 'degraded', 'blocked', 'unavailable', 'needs_review', 'attention', 'partial'], true)
                    && ! in_array($current['status'], ['partial', 'failed'], true)) {
                    $this->stack[array_key_last($this->stack)]['status'] = 'attention';
                }
            } finally {
                if (! $frame) {
                    $this->finish();
                }
            }
        });
    }

    /** Attach telemetry without guessing campaign identity from a different tenant or a prior loop item. */
    public function link(Model $model): void
    {
        $frame = $this->current();
        // During a rolling release the new worker may run before its migration.
        if (! ($frame['persisted'] ?? false)) {
            return;
        }
        $model->setAttribute('run_id', $frame['run_id']);
        $model->setAttribute('trace_id', $frame['trace_id']);
        if ($model instanceof AgentRun) {
            $model->campaign_id = $frame['campaign_id'] ?? $model->details['campaign_id'] ??
                (preg_match('/^Campaign (\d+)$/D', (string) $model->scope, $m) ? (int) $m[1] : null);
        }
        if ($model instanceof AiCost) {
            $this->observe(function () use ($frame, $model) {
                $campaign = $model->campaign_id ?? $frame['campaign_id'];
                if ($campaign) {
                    $owner = DB::table('campaigns')->where('id', $campaign)->value('customer_id');
                    if ($owner && (! $model->customer_id || (int) $model->customer_id === (int) $owner)) {
                        $model->campaign_id = $campaign;
                        $model->customer_id = $owner;
                    }
                } elseif (! $model->customer_id && $frame['customer_id']) {
                    $model->customer_id = $frame['customer_id'];
                }
            });
        }
    }

    public function receipt(Model $model): void
    {
        $this->observe(function () use ($model) {
            // Requests and console tools can call a model or log an activity without dispatching a job.
            // Link their individual receipt without guessing a relationship to a nearby queue attempt.
            if (! $this->current() && ($model instanceof AgentActivity || $model instanceof AiCost)) {
                $name = $model instanceof AiCost ? 'DirectModelCall' : (Evidence::code($model->agent_type) ?? 'DirectActivity');
                $this->begin($name, [...$this->initiator(), 'campaign_id' => $model->campaign_id, 'customer_id' => $model->customer_id]);
                try {
                    $current = $this->current();
                    if ($current['persisted']) {
                        $links = ['run_id' => $current['run_id'], 'trace_id' => $current['trace_id']];
                        DB::table($model->getTable())->where('id', $model->getKey())->update($links);
                        $model->forceFill($links)->syncOriginalAttributes(array_keys($links));
                        $this->recordEvidence($model);
                    }
                } finally {
                    $this->finish();
                }

                return;
            }
            $this->recordEvidence($model);
        });
    }

    private function recordEvidence(Model $model): void
    {
        $id = ['receipt_id' => $model->getKey()];
        if ($model instanceof AgentRun && $this->current()) {
            if ($this->current()['status'] !== 'attention' || in_array($model->status, ['failed', 'partial'], true)) {
                $this->stack[array_key_last($this->stack)]['status'] = $model->status;
            }
            $this->step('decision', $model->status, [
                ...($model->details ?? []), ...$id, 'reason' => Evidence::code($model->details['reason'] ?? $model->note),
                'actions_taken' => $model->actions_taken, 'warnings' => $model->warnings, 'errors' => $model->errors,
            ], $model->campaign_id);
        } elseif ($model instanceof AgentActivity) {
            if ($model->action === 'campaign_spend_safety_paused' && ($model->details['verified_platform_status'] ?? null) === 'PAUSED') {
                $this->step('platform_write', 'verified', ['action' => 'spend_safety_pause', 'platform' => 'google',
                    'observed' => 'PAUSED', 'reason' => $model->details['reason'] ?? null, ...$id], $model->campaign_id);
            }
            $activityStatus = $model->action === 'keyword_themes_researched' ? ($model->details['status'] ?? 'unavailable') : $model->status;
            $this->step($model->action, $activityStatus, [...($model->details ?? []), ...$id, 'agent_type' => $model->agent_type], $model->campaign_id);
        } elseif ($model instanceof AiCost && $this->current()) {
            $this->step('model_call', 'recorded', [...$model->only(['model', 'service', 'task_type', 'operation', 'input_tokens', 'output_tokens', 'cost', 'duration_ms']), ...$id], $model->campaign_id);
        } elseif ($model instanceof ExceptionLog && $this->current()) {
            $this->step('exception', 'failed', [...$id, 'error_type' => class_basename($model->type)]);
        }
    }

    /** Savepoint protects a surrounding PostgreSQL transaction if telemetry storage fails. */
    private function observe(callable $callback): void
    {
        try {
            if (DB::transactionLevel() > 0) {
                DB::transaction($callback);
            } else {
                $callback();
            }
        } catch (\Throwable $e) {
            Log::warning('Observatory receipt unavailable', ['type' => get_class($e), 'run_id' => $this->current()['run_id'] ?? null]);
        }
    }
}
