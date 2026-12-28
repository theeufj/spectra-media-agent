<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

final class DeliveryHealth
{
    private const KEY = 'agent-work:last-dispatch-completed';

    public static function heartbeat(): void
    {
        // The HTTP server and workers may not share a filesystem.
        Cache::store('database')->put(self::KEY, now()->timestamp, now()->addWeek());
    }

    /** Safe to run from an external monitor even if neither cron nor the workers run. */
    public static function check(): array
    {
        $timestamp = Cache::store('database')->get(self::KEY);
        $last = is_int($timestamp) ? CarbonImmutable::createFromTimestampUTC($timestamp) : null;
        $threshold = now()->subMinutes(15);
        $stalled = AgentWorkItem::whereIn('customer_id', Customer::agentBusinesses()->select('id'))
            ->whereIn('agent_hire_id', AgentHire::where('operator_managed', true)->where('status', 'active')->select('id'))
            ->whereIn('status', ['queued', 'running'])->where('updated_at', '<=', $threshold)->count();

        return ['healthy' => $last && $last->gt($threshold) && ! $stalled, 'last' => $last?->toIso8601String(), 'stalled' => $stalled];
    }
}
