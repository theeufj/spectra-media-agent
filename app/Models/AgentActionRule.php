<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $customer_id
 * @property int $agent_hire_id
 */
class AgentActionRule extends Model
{
    use BelongsToCustomer;

    protected $fillable = ['customer_id', 'action', 'target', 'mode'];
}
