<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCustomer;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array|null $retries
 * @property \Carbon\CarbonImmutable|null $due_at
 * @property \Carbon\CarbonImmutable|null $acknowledged_at
 */
final class AgentDeliveryIssue extends Model
{
    use BelongsToCustomer;

    protected $fillable = ['customer_id', 'delivery'];

    protected $visible = ['delivery'];

    /** PostgreSQL sessions may use a different time zone from the queue workers. */
    public function setDueAtAttribute(?\Carbon\CarbonImmutable $value): void
    {
        $this->attributes['due_at'] = $value?->toIso8601String();
    }

    public function getDueAtAttribute(?string $value): ?\Carbon\CarbonImmutable
    {
        return $value ? \Carbon\CarbonImmutable::parse($value)->utc() : null;
    }

    protected function casts(): array
    {
        return ['due_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime', 'retries' => 'array'];
    }
}
