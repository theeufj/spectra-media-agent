<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use App\Services\AgentWork\AgentCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array $roles
 * @property array $hire_ids
 * @property array $details
 */
final class AgentKnowledgeSource extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $hidden = ['details', 'file_ref', 'hire_ids'];

    protected function casts(): array
    {
        return [
            'roles' => 'array', 'hire_ids' => 'array', 'details' => 'encrypted:array',
            'enabled' => 'boolean', 'semantic' => 'boolean', 'version' => 'integer',
        ];
    }

    /** @return HasMany<AgentKnowledgeChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(AgentKnowledgeChunk::class);
    }

    public function path(): string
    {
        return "agent-knowledge/{$this->customer_id}/{$this->uuid}/".($this->file_ref ?? $this->version);
    }

    /** An upload cannot outlive the authority of the owner who shared it.
     * @phpstan-impure
     */
    public function authorised(): bool
    {
        $business = $this->customer;

        return $this->enabled && $this->user_id && $business instanceof Customer
            && $business->agent_invite_only && ! $business->hasAdvertising() && ! $business->is_sandbox
            && app(AgentCatalogue::class)->enabledFor($business->id)
            && $business->users()->whereKey($this->user_id)->wherePivot('role', 'owner')
                ->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
    }
}
