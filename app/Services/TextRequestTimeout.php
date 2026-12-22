<?php

namespace App\Services;

/** Per-request cap, optionally bounded by a monotonic deadline shared across providers. */
final class TextRequestTimeout
{
    /** @param  array<string, mixed>  $context */
    public static function seconds(array $context, int $maximum): ?int
    {
        $timeout = max(1, min($maximum, (int) ($context['text_timeout_seconds'] ?? $maximum)));
        if (! isset($context['text_deadline'])) {
            return $timeout;
        }

        // A zero HTTP timeout can mean "wait forever". Skip the attempt instead.
        $left = (int) floor($context['text_deadline'] - hrtime(true) / 1e9);

        return $left > 0 ? min($timeout, $left) : null;
    }
}
