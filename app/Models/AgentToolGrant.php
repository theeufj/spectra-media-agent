<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/**
 * Only the selected resource is in scope. The granting owner and exact
 * assignments are rechecked before each use, including in queue workers.
 *
 * @property \Carbon\CarbonImmutable|null $checked_at
 * @property \Carbon\CarbonImmutable|null $last_read_at
 * @property int|null $google_authorization_id
 * @property array|null $read_coverage
 * @property array|null $website_check
 * @property \Carbon\CarbonImmutable|null $website_checked_at
 * @property array $credentials
 * @property list<int> $hire_ids
 */
final class AgentToolGrant extends Model
{
    use BelongsToCustomer;

    protected $hidden = ['credentials', 'hire_ids', 'google_authorization_id', 'website_check', 'website_checked_at'];

    protected function casts(): array
    {
        return ['website_check' => 'encrypted:array', 'website_checked_at' => 'immutable_datetime',
            'read_coverage' => 'array', 'checked_at' => 'immutable_datetime', 'last_read_at' => 'immutable_datetime', 'credentials' => 'encrypted:array', 'hire_ids' => 'array'];
    }
}
