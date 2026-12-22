<?php

namespace App\Policies;

use App\Models\User;

/** Members receive the reports, never the raw source or ingestion credentials. */
final class AgentSourcePolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): bool
    {
        return $user->isFullAdmin();
    }
}
