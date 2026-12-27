<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A named reviewer gets a single immutable image and caption, never the Studio library. */
final class CreativeReview extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $visible = ['uuid', 'version', 'status'];

    protected function casts(): array
    {
        return ['caption' => 'encrypted', 'comment' => 'encrypted', 'revoked_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<StudioAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(StudioAsset::class);
    }

    /** @return BelongsTo<StudioAsset, $this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(StudioAsset::class, 'revision_asset_id');
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
