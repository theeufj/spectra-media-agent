<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Client;

/**
 * @property array<string, string> $assignments Hire UUID to role at the time of consent.
 * @property bool $can_investigate
 * @property bool $can_create
 * @property-read Customer|null $customer
 * @property \Carbon\CarbonImmutable|null $last_listed_at
 * @property \Carbon\CarbonImmutable|null $last_used_at
 * @property \Carbon\CarbonImmutable|null $revoked_at
 * @property \Carbon\CarbonImmutable $expires_at
 */
final class AgentConnection extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $hidden = ['token_hash', 'assignments', 'client_id', 'customer_id', 'user_id'];

    protected function casts(): array
    {
        return [
            'assignments' => 'array',
            'can_investigate' => 'boolean',
            'can_create' => 'boolean',
            'list_revision' => 'integer',
            'last_listed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'last_used_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /** Check a current Studio assignment against the specific hire approved on this connection. */
    public function allowsCreative(AgentHire $hire): bool
    {
        return $this->can_create && $this->customer_id === $hire->customer_id
            && $hire->role === 'ad_creative_producer'
            && ($this->assignments[$hire->uuid] ?? null) === $hire->role;
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where('expires_at', '>', now())
            ->where(fn (Builder $q) => $q
                ->whereHas('client', fn (Builder $client) => $client->where('revoked', false))
                ->orWhere(fn (Builder $token) => $token->whereNull('client_id')->whereNotNull('token_hash')));
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
