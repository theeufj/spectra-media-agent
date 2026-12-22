<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/** @property array $settings */
final class StudioBrand extends Model
{
    use BelongsToCustomer;

    protected $hidden = ['settings'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array'];
    }
}
