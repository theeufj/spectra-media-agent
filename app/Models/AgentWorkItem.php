<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property 'queued'|'running'|'waiting_for_data'|'awaiting_approval'|'failed'|'cancelled'|'partial'|'completed' $status
 * @property int $customer_id
 * @property int $agent_hire_id
 * @property CarbonImmutable $deadline_at
 * @property array|null $scan_state
 * @property array|null $change_plan
 * @property array|null $failure
 * @property array|null $input_coverage
 * @property array|null $source_versions
 * @property string|null $period_start
 * @property string|null $period_end
 * @property string|null $comparison_start
 */
class AgentWorkItem extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    public const OPEN_STATUSES = ['awaiting_approval', 'queued', 'running', 'waiting_for_data'];

    protected $hidden = ['scan_state', 'change_plan', 'input_coverage'];

    protected $fillable = [
        'period_start', 'period_end', 'comparison_start', 'source_versions', 'failure',
        'customer_id', 'trigger', 'request_key', 'action', 'target', 'scope_version', 'status', 'deadline_at',
    ];

    protected function casts(): array
    {
        return [
            'approved_at' => 'immutable_datetime',
            'deadline_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'failure' => 'array',
            'scan_state' => 'array',
            'input_coverage' => 'array',
            'change_plan' => 'array',
            'source_versions' => 'array',
            'is_current' => 'boolean',
            'needs_refresh' => 'boolean',
        ];
    }

    /** A live change or delegated investigation must keep its original approval path. */
    public function canRetryReport(): bool
    {
        return $this->action !== 'publish_tag'
            && ! str_starts_with($this->request_key, 'plan:')
            && ! str_starts_with($this->request_key, 'manager:')
            && in_array($this->status, ['failed', 'waiting_for_data', 'partial', 'completed'], true);
    }

    public function hasIncompleteInputs(): bool
    {
        return array_any($this->input_coverage ?? [], static fn ($source) => empty($source['complete']));
    }

    public function periodLabel(): ?string
    {
        if (! $this->period_end || $this->period_start === $this->period_end) {
            return $this->period_end;
        }

        return $this->period_start.' – '.$this->period_end;
    }

    /** @return HasMany<AgentWorkEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(AgentWorkEvent::class);
    }

    public function record(string $event, ?User $actor, array $evidence = [], ?int $staffMinutes = null): void
    {
        $this->events()->create([
            'customer_id' => $this->customer_id,
            'actor_user_id' => $actor?->id,
            'event' => $event,
            'evidence' => $evidence,
            'staff_minutes' => $staffMinutes,
        ]);
    }
}
