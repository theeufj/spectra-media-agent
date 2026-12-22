<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Members can read scoped records. All changes go through the owning
 * business's lifecycle operations, never generic model updates or deletes.
 */
final class AgentWorkPolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return match ($ability) {
            'viewAny', 'view' => parent::before($user, $ability),
            'manage' => null,
            default => false,
        };
    }

    public function manage(User $user, Customer $business): Response
    {
        if (! $user->can('view', $business)) {
            return Response::denyAsNotFound();
        }

        return $user->isFullAdmin() || $user->isOwnerOf($business)
            ? Response::allow()
            : Response::deny('Only a business owner can manage agents.');
    }
}
