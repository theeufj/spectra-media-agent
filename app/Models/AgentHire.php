<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array $settings
 * @property CarbonImmutable|null $paid_through
 * @property CarbonImmutable|null $next_run_at
 */
class AgentHire extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $hidden = ['billing_subscription_id', 'billing_item_id'];

    protected $attributes = [
        'status' => 'pending',
        'billing_status' => 'pending',
        'scope_version' => 1,
        'recurrence' => 'weekly',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'operator_managed' => 'boolean',
            'paid_through' => 'immutable_datetime',
            'next_run_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<AgentActionRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(AgentActionRule::class);
    }

    /** @return HasMany<AgentWorkItem, $this> */
    public function workItems(): HasMany
    {
        return $this->hasMany(AgentWorkItem::class);
    }

    public function monitored(): bool
    {
        return $this->operator_managed && in_array($this->role, ['seo_auditor', 'tag_manager'], true)
            && ($this->settings['monitor'] ?? false) === true;
    }

    public function connected(): bool
    {
        return ($this->settings['input_mode'] ?? null) === 'connected';
    }

    public function usesOwnerSetup(): bool
    {
        return $this->operator_managed && ($this->settings === [] || ($this->settings['invited'] ?? false));
    }

    public function hasWorkAccess(): bool
    {
        return $this->operator_managed || $this->hasCurrentPayment();
    }

    /** Keep the same local wall time across daylight saving and skip missed weeks. */
    public function nextWeek(?CarbonImmutable $from = null): CarbonImmutable
    {
        $next = ($from ?? CarbonImmutable::now())->setTimezone($this->timezone);
        do {
            $next = $next->addWeek();
        } while (! $next->isFuture());

        return $next->utc();
    }

    public function hasCurrentPayment(): bool
    {
        return $this->billing_status === 'paid' && $this->paid_through?->isFuture();
    }
}
