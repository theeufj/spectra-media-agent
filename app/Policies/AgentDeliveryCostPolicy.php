<?php

namespace App\Policies;

use App\Models\User;

/** Internal costs are append-only. Even a workspace owner cannot view a sheet. */
final class AgentDeliveryCostPolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): bool
    {
        return in_array($ability, ['viewAny', 'view', 'create'], true)
            && $user->isFullAdmin() && ! $user->banned_at && ! session()->has('impersonate_user_id');
    }
}
