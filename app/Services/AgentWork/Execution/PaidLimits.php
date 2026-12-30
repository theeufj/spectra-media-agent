<?php

namespace App\Services\AgentWork\Execution;

/** Never round up to a larger amount than the owner or operator authorised. */
final class PaidLimits
{
    private const DECIMAL = '/^(?!0(?:\.0{1,2})?$)(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,2})?$/D';

    public const AMOUNT = 'regex:'.self::DECIMAL;

    public static function micros(mixed $amount): int
    {
        if (! is_string($amount) || ! preg_match(self::DECIMAL, $amount)) {
            throw new ExecutionBlocked('Enter a positive amount with up to two decimal places.');
        }
        [$whole, $fraction] = array_pad(explode('.', $amount), 2, '');

        return (int) $whole * 1000000 + (int) str_pad($fraction, 2, '0') * 10000;
    }

    public static function check(int $daily, array $binding, ?int $bid = null): void
    {
        if ($daily < 1 || $daily > self::micros($binding['budget_limit'] ?? null)) {
            throw new ExecutionBlocked('The average daily budget exceeds the permitted amount.');
        }
        if ($bid !== null && ($bid > $daily || $bid > self::micros($binding['bid_limit'] ?? null))) {
            throw new ExecutionBlocked('Check the bid limit and daily budget.');
        }
    }

    public static function display(int $micros): string
    {
        $fraction = rtrim(str_pad((string) ($micros % 1000000), 6, '0', STR_PAD_LEFT), '0');

        return intdiv($micros, 1000000).'.'.str_pad($fraction, 2, '0');
    }
}
