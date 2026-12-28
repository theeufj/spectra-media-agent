<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array $sheet */
final class AgentDeliveryCost extends Model
{
    use BelongsToCustomer;

    protected $guarded = ['id'];

    protected $visible = ['week_start', 'revision'];

    protected function casts(): array
    {
        return ['sheet' => 'encrypted:array'];
    }
}
