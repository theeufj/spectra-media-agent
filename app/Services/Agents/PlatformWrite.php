<?php

namespace App\Services\Agents;

use App\Models\Campaign;
use App\Services\Observatory\AgentTrace;

/**
 * Keep request acceptance distinct from a matching platform read.
 * Only pass the allowlisted values the write was meant to change, never raw API payloads.
 */
final class PlatformWrite
{
    public static function record(Campaign $campaign, string $platform, string $resource, string $action,
        string $status, array $evidence = []): void
    {
        if ($campaign->customer?->is_sandbox) {
            return;
        }
        app(AgentTrace::class)->step($status === 'blocked' ? 'platform_decision' : 'platform_write', $status, [
            'platform' => $platform, 'resource_id' => $resource, 'action' => $action,
        ] + $evidence, $campaign->id);
    }

    /**
     * A timed-out request may still have landed. Never retry the mutation here.
     * A missing/incorrect remote value or rejected request cannot be a verified change.
     */
    public static function confirm(Campaign $campaign, string $platform, string $resource, string $action,
        int|string $expected, int|string|null $before, callable $submit, callable $observe, string $reason): bool
    {
        $submitted = null;
        $observed = null;
        try {
            $submitted = $submit();
            if ($submitted === true) {
                $observed = $observe();
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        $status = match (true) {
            $submitted === false => 'rejected',
            $submitted === true && $observed === $expected => 'verified',
            default => 'unverified',
        };
        self::record($campaign, $platform, $resource, $action, $status, compact('reason', 'before', 'expected', 'observed', 'submitted'));

        return $status === 'verified';
    }
}
