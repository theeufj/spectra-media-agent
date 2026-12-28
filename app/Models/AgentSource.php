<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array|null $import_settings
 * @property CarbonImmutable|null $next_import_at
 * @property int $customer_id
 * @property CarbonImmutable|null $revoked_at
 */
class AgentSource extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    public const CURRENCIES = ['AUD', 'NZD', 'USD', 'CAD', 'GBP', 'EUR', 'SGD', 'HKD'];

    protected $fillable = ['name', 'kind', 'currency'];

    protected $hidden = ['token_hash', 'native_binding', 'import_settings', 'import_failed_since'];

    protected function casts(): array
    {
        return ['revoked_at' => 'immutable_datetime', 'next_import_at' => 'immutable_datetime', 'import_settings' => 'array'];
    }

    /** @return HasMany<AgentSourceDay, $this> */
    public function days(): HasMany
    {
        return $this->hasMany(AgentSourceDay::class);
    }
}
