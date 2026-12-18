<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Operational record. A batch can span customers. Access is restricted to admin routes. */
final class AgentExecution extends Model
{
    use MassPrunable;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'run_id';

    protected $keyType = 'string';

    public function prunable(): Builder
    {
        return self::where('started_at', '<', now()->subDays(90));
    }
}
