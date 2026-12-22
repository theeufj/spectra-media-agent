<?php

namespace App\Policies;

use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\StudioBrand;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Private workspace assets require an owner, including for staff accounts. */
final class StudioPolicy extends CustomerOwnedPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return null;
    }

    protected function owns(User $user, Model $model): bool
    {
        return ($model instanceof StudioAsset || $model instanceof StudioBrand)
            && $model->customer instanceof Customer && $user->isOwnerOf($model->customer);
    }
}
