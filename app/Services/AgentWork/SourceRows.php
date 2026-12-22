<?php

namespace App\Services\AgentWork;

use Illuminate\Validation\ValidationException;

/** Validate only anonymous identifiers and the fields needed to close the day. */
final class SourceRows
{
    private const FIELDS = [
        'provider' => ['reference', 'status', 'amount_cents', 'refunded_cents'],
        'website' => ['event_id', 'reference', 'kind'],
        'performance' => ['spend_cents', 'clicks', 'conversions'],
    ];

    public static function validate(string $kind, array $rows): array
    {
        $limit = $kind === 'performance' ? 1 : 5000;
        if (! array_is_list($rows) || count($rows) > $limit) {
            throw ValidationException::withMessages(['rows' => "Send a list of up to {$limit} rows."]);
        }

        $seen = [];
        foreach ($rows as $index => $row) {
            $number = $index + 1;
            if (! is_array($row) || array_diff(array_keys($row), self::FIELDS[$kind])) {
                throw ValidationException::withMessages(['rows' => "Check the fields on row {$number}. Send anonymous records only."]);
            }

            $rows[$index] = match ($kind) {
                'provider' => self::provider($row, $number),
                'website' => self::website($row, $number),
                'performance' => self::performance($row),
                default => throw new \InvalidArgumentException('Unknown source kind.'),
            };

            // Multiple distinct website events may share a transaction reference.
            $id = $row['event_id'] ?? $row['reference'] ?? null;
            if ($id !== null) {
                if (isset($seen[$id])) {
                    throw ValidationException::withMessages(['rows' => "Duplicate identifier on rows {$seen[$id]} and {$number}."]);
                }
                $seen[$id] = $number;
            }
        }

        return $rows;
    }

    private static function provider(array $row, int $number): array
    {
        $row += ['refunded_cents' => 0];
        if (! self::identifier($row['reference'] ?? null)
            || ! in_array($row['status'] ?? null, ['confirmed', 'cancelled', 'pending'], true)
            || ! self::cents($row['amount_cents'] ?? null) || ! self::cents($row['refunded_cents'])
            || $row['refunded_cents'] > $row['amount_cents']) {
            throw ValidationException::withMessages(['rows' => "Check the anonymous reference, status, amount and cumulative refund on provider row {$number}."]);
        }

        return [
            'reference' => $row['reference'], 'status' => $row['status'],
            'amount_cents' => $row['amount_cents'], 'refunded_cents' => $row['refunded_cents'],
        ];
    }

    private static function website(array $row, int $number): array
    {
        $row += ['kind' => 'confirmation'];
        if (! self::identifier($row['reference'] ?? null) || ! self::identifier($row['event_id'] ?? null)
            || ! in_array($row['kind'], ['confirmation', 'referral'], true)) {
            throw ValidationException::withMessages(['rows' => "Check the anonymous reference, event ID and event kind on website row {$number}."]);
        }

        return ['reference' => $row['reference'], 'event_id' => $row['event_id'], 'kind' => $row['kind']];
    }

    private static function performance(array $row): array
    {
        $clicks = $row['clicks'] ?? null;
        $conversions = $row['conversions'] ?? null;
        if (! self::cents($row['spend_cents'] ?? null)
            || ! is_int($clicks) || $clicks < 0 || $clicks > 2147483647
            || (! is_int($conversions) && ! is_float($conversions))
            || ! is_finite($conversions) || $conversions < 0 || $conversions > 2147483647
            || round($conversions, 6) != $conversions) {
            throw ValidationException::withMessages(['rows' => 'Use nonnegative integer cents and clicks, with up to six decimal places for conversions.']);
        }

        return ['spend_cents' => $row['spend_cents'], 'clicks' => $clicks, 'conversions' => (float) $conversions];
    }

    private static function cents(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= 99999999999;
    }

    private static function identifier(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/D', $id) === 1;
    }
}
