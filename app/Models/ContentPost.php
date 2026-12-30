<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array $content
 * @property array|null $engagement
 * @property \Carbon\CarbonImmutable|null $publish_at
 * @property-read MarketingExecution|null $execution
 */
final class ContentPost extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $guarded = ['id', 'uuid'];

    protected $visible = ['uuid', 'channel'];

    protected function casts(): array
    {
        return ['content' => 'encrypted:array', 'engagement' => 'encrypted:array', 'publish_at' => 'immutable_datetime'];
    }

    /** @return HasOne<MarketingExecution, $this> */
    public function execution(): HasOne
    {
        return $this->hasOne(MarketingExecution::class);
    }
}
