<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array $assessment */
final class AgentWeeklyReview extends Model
{
    use BelongsToCustomer;

    protected $guarded = ['id'];

    protected $visible = ['week_start', 'revision'];

    protected function casts(): array
    {
        return ['assessment' => 'encrypted:array'];
    }
}
