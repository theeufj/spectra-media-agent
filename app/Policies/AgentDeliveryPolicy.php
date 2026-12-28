<?php

namespace App\Policies;

use App\Models\User;

final class AgentDeliveryPolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): bool
    {
        return $user->isFullAdmin();
    }
}
