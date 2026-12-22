<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array|null $evidence */
class AgentWorkEvent extends Model
{
    use BelongsToCustomer;

    public const UPDATED_AT = null;

    protected $fillable = ['customer_id', 'actor_user_id', 'event', 'evidence', 'staff_minutes'];

    protected function casts(): array
    {
        return ['evidence' => 'array'];
    }
}
