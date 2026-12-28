<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * @property \Carbon\CarbonImmutable|null $publish_at
 * @property array $preview
 * @property array|null $payload
 * @property string|null $approval_digest
 * @property array|null $recovery
 * @property array|null $receipt
 * @property \Carbon\CarbonImmutable $expires_at
 * @property \Carbon\CarbonImmutable|null $approved_at
 * @property \Carbon\CarbonImmutable|null $started_at
 * @property \Carbon\CarbonImmutable|null $finished_at
 */
final class MarketingExecution extends Model
{
    use BelongsToCustomer, HasPublicUuid;

    protected $guarded = ['id', 'uuid'];

    protected $visible = ['uuid', 'channel', 'status'];

    protected function casts(): array
    {
        return ['approval_digest' => 'encrypted', 'recovery' => 'encrypted:array',
            'preview' => 'encrypted:array', 'payload' => 'encrypted:array', 'receipt' => 'encrypted:array',
            'publish_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'approved_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
