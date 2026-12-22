<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $day
 * @property int $revision
 * @property list<array<string, mixed>> $rows
 */
class AgentSourceDay extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $fillable = ['customer_id', 'day', 'revision', 'rows'];

    protected $hidden = ['rows'];

    protected function casts(): array
    {
        return ['rows' => 'array'];
    }
}
