<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array|null $binding */
final class MarketingDestination extends Model
{
    use BelongsToCustomer;

    protected $guarded = ['id'];

    protected $hidden = ['binding', 'target', 'id', 'customer_id', 'agent_hire_id'];

    protected function casts(): array
    {
        return ['binding' => 'encrypted:array'];
    }
}
