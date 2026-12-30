<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A sales enquiry is private to SiteToSpend staff and has no workspace membership.
 *
 * @property array{name:string, email:string, business:string, service?:string|null, preferred_time?:string|null, message:string} $details
 * @property \Illuminate\Support\Carbon|null $contacted_at
 */
final class ConsultationRequest extends Model
{
    protected $fillable = ['details'];

    protected $hidden = ['details', 'contacted_by'];

    protected function casts(): array
    {
        return ['details' => 'encrypted:array', 'contacted_at' => 'datetime'];
    }
}
