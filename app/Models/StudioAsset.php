<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/** @property array $settings */
final class StudioAsset extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $hidden = ['settings', 'mcp_request_key'];

    protected function casts(): array
    {
        return ['settings' => 'encrypted:array', 'favourite' => 'boolean', 'approved_at' => 'immutable_datetime'];
    }

    public function path(bool $thumbnail = false): string
    {
        return "studio/{$this->customer_id}/{$this->uuid}/".($thumbnail ? 'preview' : 'original').'.jpg';
    }
}
