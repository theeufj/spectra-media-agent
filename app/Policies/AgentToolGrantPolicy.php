<?php

namespace App\Policies;

use App\Models\User;

/** No direct CRUD or serialization. The workspace presents a safe summary to owners. */
final class AgentToolGrantPolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): bool
    {
        return false;
    }
}
