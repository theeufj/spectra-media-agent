<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/**
 * One encrypted credential per Google consent, never per hire. A separate
 * AgentToolGrant binds each chosen resource to its approved recipients.
 *
 * @property array $credentials
 */
final class AgentGoogleAuthorization extends Model
{
    use BelongsToCustomer;

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array'];
    }
}
