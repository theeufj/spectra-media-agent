<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/** @property array $affected */
final class AgentSiteIssue extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $attributes = ['reopened' => 0, 'affected' => '{}'];

    protected function casts(): array
    {
        return ['affected' => 'array', 'last_seen_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime'];
    }
}
