<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/** @property array $delegations */
final class AgentInvestigation extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $fillable = ['customer_id', 'requested_by', 'agent_connection_id', 'request_id', 'goal', 'objective', 'delegations', 'share_with_ai'];

    protected $hidden = ['customer_id', 'requested_by', 'agent_connection_id', 'request_id', 'objective', 'delegations'];

    protected function casts(): array
    {
        return ['objective' => 'encrypted', 'delegations' => 'array', 'share_with_ai' => 'boolean'];
    }
}
