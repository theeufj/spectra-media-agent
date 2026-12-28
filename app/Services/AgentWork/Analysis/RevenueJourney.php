<?php

namespace App\Services\AgentWork\Analysis;

use App\Services\AgentWork\WorkUnavailable;

/**
 * Consume immutable days chronologically, events first within a business day.
 * Only anonymous references join stages. Never infer a match from dates, spend or clicks.
 */
final class RevenueJourney
{
    private const MEASURES = [
        'website' => ['enquiries', 'bookings'],
        'provider' => ['orders', 'gross_cents', 'refunded_cents', 'net_cents', 'unattributed_cents'],
        'performance' => ['spend_cents', 'untagged_spend_cents', 'clicks', 'impressions', 'conversions'],
    ];

    private array $openAndCancelled = ['pending' => 0, 'cancelled' => 0];

    private array $touches = [];

    private array $stages = [];

    private array $groups = [];

    private array $costsToday = [];

    private ?string $costDay = null;

    /** @param array<string,bool> $available Complete selected feeds by kind */
    public function __construct(private readonly array $available) {}

    public function add(string $day, string $kind, array $row): void
    {
        match ($kind) {
            'website' => $this->event($row),
            'provider' => $this->sale($row),
            'performance' => $this->spend($day, $row),
            default => throw new WorkUnavailable('feed_type', 'The selected feed type cannot be used for attribution.'),
        };
    }

    private function event(array $row): void
    {
        $ref = $row['reference'];
        if (isset($row['source'])) {
            $this->touches[$ref] ??= $this->key($row);
        }
        $stage = match ($row['kind']) {
            'enquiry' => 'enquiries',
            'booking' => 'bookings',
            default => null,
        };
        if ($stage !== null && ! isset($this->stages[$stage][$ref])) {
            $this->stages[$stage][$ref] = true;
            $key = $this->touches[$ref] ?? $this->key([]);
            $this->groups[$key][$stage]++;
        }
    }

    private function sale(array $row): void
    {
        if ($row['status'] !== 'confirmed') {
            $this->openAndCancelled[$row['status']]++;

            return;
        }
        // One provider per report. SourceLedger pins each transaction to one day.
        $ref = $row['reference'];
        $key = isset($row['source']) ? $this->key($row) : ($this->touches[$ref] ?? $this->key([]));
        $group = &$this->groups[$key];
        $net = $row['amount_cents'] - $row['refunded_cents'];
        $group['gross_cents'] += $row['amount_cents'];
        $group['refunded_cents'] += $row['refunded_cents'];
        $group['net_cents'] += $net;
        if ($group['source'] === null) {
            $group['unattributed_cents'] += $net;
        }
        if ($row['amount_cents'] === 0 || $net > 0) {
            $group['orders']++;
            $group['linked_enquiries'] += (int) isset($this->stages['enquiries'][$ref]);
            $group['linked_bookings'] += (int) isset($this->stages['bookings'][$ref]);
        }
    }

    private function spend(string $day, array $row): void
    {
        if ($day !== $this->costDay) {
            $this->costDay = $day;
            $this->costsToday = [];
        }
        foreach ($row['campaigns'] ?? [$row] as $part) {
            $source = $row['source'] ?? null;
            $campaign = $part['campaign_id'] ?? null;
            if ($source !== null) {
                $seen = &$this->costsToday[$source];
                // Never combine a tagged account total with an overlapping campaign feed.
                if ($seen && ($campaign === null || isset($seen['']) || isset($seen[$campaign]))) {
                    throw new WorkUnavailable('overlapping_costs', 'The same source or campaign appears in multiple cost feeds for '.$day.'. Choose non-overlapping feeds.');
                }
                $seen[$campaign ?? ''] = true;
            }
            $key = $this->key($part + ['source' => $source]);
            $group = &$this->groups[$key];
            $group['spend_cents'] += $part['spend_cents'];
            if ($source === null) {
                $group['untagged_spend_cents'] += $part['spend_cents'];
            }
            $group['clicks'] += $part['clicks'];
            $group['conversions'] += (int) round($part['conversions'] * 1000000);
            if (! isset($part['impressions'])) {
                $group['impressions'] = null;
            } elseif (isset($group['impressions'])) {
                $group['impressions'] += $part['impressions'];
            }
        }
    }

    private function key(array $row): string
    {
        $key = ($row['source'] ?? '').'/'.($row['campaign_id'] ?? '');
        if (! isset($this->groups[$key])) {
            if (count($this->groups) >= 5000) {
                throw new WorkUnavailable('campaign_limit', 'Choose a shorter period or fewer sources to compare up to 5,000 campaign groups.');
            }
            $this->groups[$key] = ['source' => $row['source'] ?? null, 'campaign_id' => $row['campaign_id'] ?? null] + self::blank();
        }

        return $key;
    }

    private static function blank(): array
    {
        return array_fill_keys([...array_merge(...array_values(self::MEASURES)), 'linked_enquiries', 'linked_bookings', 'matched_cents'], 0);
    }

    public function result(): array
    {
        $totals = self::blank();
        $unmatched = array_any($this->groups, static fn ($group) => $group['net_cents'] > 0
            && ($group['source'] === null || $group['spend_cents'] === 0));
        $campaigns = [];
        foreach ($this->groups as $group) {
            if ($group['source'] !== null && $group['spend_cents'] > 0) {
                $group['matched_cents'] = $group['net_cents'];
            }
            foreach ($totals as $key => $value) {
                $totals[$key] = ! isset($group[$key]) || $value === null ? null : $value + $group[$key];
            }
            $campaigns[] = $this->visible($group, $unmatched);
        }
        usort($campaigns, static fn ($a, $b) => $b['spend_cents'] <=> $a['spend_cents'] ?: $b['net_cents'] <=> $a['net_cents']);

        foreach ($this->openAndCancelled as $status => $count) {
            $totals[$status] = $this->available['provider'] ? $count : null;
        }

        return ['totals' => $this->visible($totals, $unmatched), 'campaigns' => $campaigns];
    }

    private function visible(array $row, bool $unmatched): array
    {
        $row['conversions'] /= 1000000;
        foreach (self::MEASURES as $kind => $keys) {
            if (! $this->available[$kind]) {
                foreach ($keys as $key) {
                    $row[$key] = null;
                }
            }
        }
        if (! $this->available['website'] || ! $this->available['provider']) {
            $row['linked_enquiries'] = $row['linked_bookings'] = null;
        }
        if (! $this->available['performance'] || ! $this->available['provider']) {
            $row['matched_cents'] = null;
        }
        $row['roas'] = null;
        // Missing tags can conceal sales. A zero return needs positive tagged spend and no unmatched sales.
        if ($row['matched_cents'] !== null && $row['spend_cents'] > $row['untagged_spend_cents']
            && ($row['matched_cents'] > 0 || ! $unmatched)) {
            // No floating point money, even when the total is above the exact integer range of a double.
            $hundredths = intdiv($row['matched_cents'] * 100 + intdiv($row['spend_cents'], 2), $row['spend_cents']);
            $row['roas'] = sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
        }

        return $row;
    }
}
