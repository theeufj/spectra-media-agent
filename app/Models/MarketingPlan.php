<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array $team
 * @property array $settings
 * @property \Carbon\CarbonImmutable|null $next_at
 */
final class MarketingPlan extends Model
{
    use BelongsToCustomer;

    protected $guarded = ['id'];

    protected $visible = ['status', 'revision', 'next_at'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'team' => 'encrypted:array', 'next_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return HasMany<AgentInvestigation, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(AgentInvestigation::class);
    }
}
