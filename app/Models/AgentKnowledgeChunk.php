<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pgvector\Laravel\HasNeighbors;
use Pgvector\Laravel\Vector;

/** @property Vector|null $embedding */
final class AgentKnowledgeChunk extends Model
{
    use BelongsToCustomer, HasNeighbors;

    protected $fillable = ['customer_id', 'agent_knowledge_source_id', 'version', 'position', 'content', 'embedding', 'embedding_model'];

    protected $hidden = ['content', 'embedding'];

    protected function casts(): array
    {
        return ['embedding' => Vector::class, 'position' => 'integer', 'version' => 'integer'];
    }

    /** @return BelongsTo<AgentKnowledgeSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(AgentKnowledgeSource::class, 'agent_knowledge_source_id');
    }
}
