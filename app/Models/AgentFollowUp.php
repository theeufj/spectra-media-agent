<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A specialist's deliverable is separate from the source report. It must never
 * displace that report as the latest observation or start outcome measurement.
 *
 * @property array|null $result
 * @property \Carbon\CarbonImmutable|null $finished_at
 */
final class AgentFollowUp extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $fillable = [
        'customer_id', 'agent_investigation_id', 'agent_work_item_id', 'approved_by',
        'automatic', 'step', 'description', 'selection', 'plan_revision', 'status',
    ];

    protected $hidden = ['result', 'automatic', 'selection', 'approved_by', 'agent_investigation_id', 'agent_work_item_id', 'customer_id'];

    protected function casts(): array
    {
        return ['automatic' => 'boolean', 'result' => 'encrypted:array', 'finished_at' => 'immutable_datetime'];
    }
}
