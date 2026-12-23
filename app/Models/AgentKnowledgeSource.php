<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use App\Services\AgentWork\AgentCatalogue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array $roles
 * @property array $hire_ids
 * @property array $details
 * @property \Illuminate\Support\Carbon|null $synced_at
 * @property \Illuminate\Support\Carbon|null $sync_after
 */
final class AgentKnowledgeSource extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $hidden = ['details', 'file_ref', 'hire_ids', 'cloud_item_hash', 'cloud_connection_id'];

    protected function casts(): array
    {
        return [
            'roles' => 'array', 'hire_ids' => 'array', 'details' => 'encrypted:array',
            'enabled' => 'boolean', 'semantic' => 'boolean', 'version' => 'integer', 'synced_at' => 'datetime', 'sync_after' => 'datetime',
        ];
    }

    /** @return HasMany<AgentKnowledgeChunk, $this> */
    public function chunks(): HasMany
    {
        return $this->hasMany(AgentKnowledgeChunk::class);
    }

    /** @return BelongsTo<AgentKnowledgeConnection,$this> */
    public function cloudConnection(): BelongsTo
    {
        return $this->belongsTo(AgentKnowledgeConnection::class, 'cloud_connection_id');
    }

    // Stop using stale content even when a provider or queue is offline.
    public function currentCloudAccess(): bool
    {
        return ! $this->cloud_connection_id || ($this->synced_at && $this->synced_at->gt(now()->subHours(2)));
    }

    /** Insert only inside the source version's locked transaction.
     * @param  list<string>  $passages
     */
    public function insertPassages(#[\SensitiveParameter] array $passages): void
    {
        $rows = [];
        $now = now();
        foreach ($passages as $position => $content) {
            $rows[] = [
                'customer_id' => $this->customer_id,
                'agent_knowledge_source_id' => $this->id,
                'version' => $this->version,
                'position' => $position,
                'content' => $content,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        AgentKnowledgeChunk::insert($rows);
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

        return $this->enabled && $this->currentCloudAccess() && $this->user_id && $business instanceof Customer
            && $business->agent_invite_only && ! $business->hasAdvertising() && ! $business->is_sandbox
            && app(AgentCatalogue::class)->enabledFor($business->id)
            && $business->users()->whereKey($this->user_id)->wherePivot('role', 'owner')
                ->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
    }
}
