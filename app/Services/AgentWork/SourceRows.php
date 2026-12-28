<?php

namespace App\Services\AgentWork;

use Illuminate\Validation\ValidationException;

/** Validate only anonymous identifiers and the fields needed to close the day. */
final class SourceRows
{
    public const MAX_BYTES = 2097152;

    private const COST = ['spend_cents', 'clicks', 'conversions', 'impressions'];

    private const FIELDS = [
        'provider' => ['reference', 'status', 'amount_cents', 'refunded_cents'],
        'website' => ['event_id', 'reference', 'kind'],
        'performance' => [...self::COST, 'campaigns'],
    ];

    /**
     * Keep the sample checker and server-to-server endpoint on the same JSON contract.
     *
     * @return array{string, int, array}
     */
    public static function decodeDay(#[\SensitiveParameter] string $json): array
    {
        // Laravel decodes {} and [] identically. Only an explicit empty list
        // can assert zero sales, events or spend for this business day.
        $body = json_decode($json, false, 8);
        if (! is_object($body) || array_diff(array_keys((array) $body), ['day', 'revision', 'rows'])
            || ! is_string($body->day ?? null) || ! is_int($body->revision ?? null)
            || ! is_array($body->rows ?? null)) {
            throw ValidationException::withMessages(['snapshot' => 'Send a business day, integer revision and complete list of rows.']);
        }

        return [$body->day, $body->revision, self::rows($body->rows)];
    }

    /** @return array{string, int, string, array, array} */
    public static function decodeBookingDay(#[\SensitiveParameter] string $json): array
    {
        $body = json_decode($json, false, 8);
        if (! is_object($body) || array_diff(array_keys((array) $body), ['day', 'revision', 'currency', 'provider', 'website'])
            || ! is_string($body->day ?? null) || ! is_int($body->revision ?? null)
            || ! in_array($body->currency ?? null, \App\Models\AgentSource::CURRENCIES, true)
            || ! is_array($body->provider ?? null) || ! is_array($body->website ?? null)) {
            throw ValidationException::withMessages(['snapshot' => 'Send a business day, integer revision, currency and separate provider and website lists.']);
        }

        foreach ($body->provider as $row) {
            if (($row->refunded_cents ?? 0) !== 0 && ($row->status ?? null) !== 'confirmed') {
                throw ValidationException::withMessages(['provider' => 'Apply a refund to the original confirmed sale.']);
            }
        }
        foreach ($body->website as $row) {
            if (! isset($row->kind)) {
                throw ValidationException::withMessages(['website' => 'Specify the kind of each recorded website event.']);
            }
        }

        return [$body->day, $body->revision, $body->currency, self::rows($body->provider), self::rows($body->website)];
    }

    private static function rows(array $rows): array
    {
        return array_map(static function ($row) {
            if (! is_object($row)) {
                return null;
            }
            if (is_array($row->campaigns ?? null)) {
                $row->campaigns = array_map(static fn ($part) => is_object($part) ? (array) $part : null, $row->campaigns);
            }

            return (array) $row;
        }, $rows);
    }

    public static function validate(string $kind, array $rows): array
    {
        $limit = $kind === 'performance' ? 1 : 5000;
        if (! array_is_list($rows) || count($rows) > $limit) {
            throw ValidationException::withMessages(['rows' => "Send a list of up to {$limit} rows."]);
        }

        $allowed = [...self::FIELDS[$kind], 'source', 'campaign_id'];
        $seen = [];
        foreach ($rows as $index => $row) {
            $number = $index + 1;
            if (! is_array($row) || array_diff(array_keys($row), $allowed)) {
                throw ValidationException::withMessages(['rows' => "Check the fields on row {$number}. Send anonymous records only."]);
            }

            $rows[$index] = match ($kind) {
                'provider' => self::provider($row, $number),
                'website' => self::website($row, $number),
                'performance' => self::performance($row),
                default => throw new \InvalidArgumentException('Unknown source kind.'),
            } + self::tags($row, $number);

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
            || ! in_array($row['kind'], ['confirmation', 'referral', 'enquiry', 'booking'], true)) {
            throw ValidationException::withMessages(['rows' => "Check the anonymous reference, event ID and event kind on website row {$number}."]);
        }

        return ['reference' => $row['reference'], 'event_id' => $row['event_id'], 'kind' => $row['kind']];
    }

    private static function tags(array $row, int $number): array
    {
        if (! array_key_exists('source', $row) && ! array_key_exists('campaign_id', $row)) {
            return [];
        }
        // Attribution keys are machine codes, never free-form names, URLs or click identifiers.
        if (! is_string($row['source'] ?? null) || ! preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $row['source'])
            || $row['source'] === 'unattributed'
            || (array_key_exists('campaign_id', $row) && ! self::campaignId($row['campaign_id']))) {
            throw ValidationException::withMessages(['rows' => "Check the anonymous source and campaign code on row {$number}."]);
        }

        return ['source' => $row['source']] + (isset($row['campaign_id']) ? ['campaign_id' => $row['campaign_id']] : []);
    }

    private static function campaignId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $id) === 1;
    }

    private static function performance(array $row): array
    {
        $total = self::cost($row);
        if (! array_key_exists('campaigns', $row)) {
            return $total;
        }

        // The breakdown partitions a single account total. Legacy readers still see exactly one row.
        $campaigns = $row['campaigns'];
        if (! isset($row['source']) || array_key_exists('campaign_id', $row) || ! is_array($campaigns)
            || ! array_is_list($campaigns) || ! $campaigns || count($campaigns) > 500) {
            throw ValidationException::withMessages(['rows' => 'Send a source and a breakdown of 1–500 campaigns with the account totals.']);
        }

        $seen = [];
        $remaining = $total;
        $remaining['conversions'] = (int) round($total['conversions'] * 1000000);
        foreach ($campaigns as $i => $campaign) {
            if (! is_array($campaign) || array_diff(array_keys($campaign), [...self::COST, 'campaign_id'])
                || ! self::campaignId($campaign['campaign_id'] ?? null) || isset($seen[$campaign['campaign_id']])
                || array_key_exists('impressions', $campaign) !== isset($total['impressions'])) {
                throw ValidationException::withMessages(['rows' => 'Use unique campaign codes and the same measures as the account total.']);
            }
            $seen[$campaign['campaign_id']] = true;
            $cost = self::cost($campaign);
            foreach ($cost as $key => $value) {
                $remaining[$key] -= $key === 'conversions' ? (int) round($value * 1000000) : $value;
            }
            $campaigns[$i] = ['campaign_id' => $campaign['campaign_id']] + $cost;
        }
        if (array_filter($remaining)) {
            throw ValidationException::withMessages(['rows' => 'Campaign figures must add up to the supplied account figures.']);
        }

        return $total + ['campaigns' => $campaigns];
    }

    private static function cost(array $row): array
    {
        $clicks = $row['clicks'] ?? null;
        $conversions = $row['conversions'] ?? null;
        if (! self::cents($row['spend_cents'] ?? null)
            || ! is_int($clicks) || $clicks < 0 || $clicks > 2147483647
            || (array_key_exists('impressions', $row) && (! is_int($row['impressions']) || $row['impressions'] < 0 || $row['impressions'] > 2147483647))
            || (! is_int($conversions) && ! is_float($conversions))
            || ! is_finite($conversions) || $conversions < 0 || $conversions > 2147483647
            || round($conversions, 6) != $conversions) {
            throw ValidationException::withMessages(['rows' => 'Use nonnegative integer cents and clicks, with up to six decimal places for conversions.']);
        }

        return ['spend_cents' => $row['spend_cents'], 'clicks' => $clicks, 'conversions' => (float) $conversions]
            + (isset($row['impressions']) ? ['impressions' => $row['impressions']] : []);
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
