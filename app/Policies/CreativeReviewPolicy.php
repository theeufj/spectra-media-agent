<?php

namespace App\Policies;

use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

final class CreativeReviewPolicy extends CustomerOwnedPolicy
{
    // Admin status alone never grants access to a private design.
    public function before(User $user, string $ability): ?bool
    {
        return $user->banned_at || ! $user->hasVerifiedEmail() || session()->has('impersonate_user_id') ? false : null;
    }

    protected function owns(User $user, Model $model): bool
    {
        return $model instanceof CreativeReview && ! $model->revoked_at && $user->id === $model->owner_id
            && $model->customer instanceof Customer && $user->isOwnerOf($model->customer);
    }

    public function view(User $user, Model $model): bool
    {
        return $model instanceof CreativeReview && ($this->owns($user, $model) || $this->respond($user, $model));
    }

    public function respond(User $user, CreativeReview $review): bool
    {
        return ! $review->revoked_at && $user->id === $review->reviewer_id && $review->isOwnedBy($user)
            && $review->customer instanceof Customer && $review->owner && ! $review->owner->banned_at
            && $review->owner->hasVerifiedEmail() && $review->owner->isOwnerOf($review->customer);
    }
}
