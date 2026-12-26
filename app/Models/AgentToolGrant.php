<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/**
 * Only the selected resource is in scope. The granting owner and exact
 * assignments are rechecked before each use, including in queue workers.
 *
 * @property int|null $google_authorization_id
 * @property array $credentials
 * @property list<int> $hire_ids
 */
final class AgentToolGrant extends Model
{
    use BelongsToCustomer;

    protected $hidden = ['credentials', 'hire_ids', 'google_authorization_id'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'hire_ids' => 'array'];
    }
}
