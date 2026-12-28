<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array $details
 * @property array|null $decision
 * @property \Carbon\CarbonImmutable|null $accepted_at
 */
final class AgentPilotBrief extends Model
{
    use BelongsToCustomer;

    protected $guarded = ['id'];

    protected $visible = ['version'];

    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'decision' => 'encrypted:array',
            'accepted_at' => 'immutable_datetime',
        ];
    }
}
