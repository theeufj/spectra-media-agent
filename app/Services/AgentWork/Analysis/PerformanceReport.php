<?php

namespace App\Services\AgentWork\Analysis;

use Carbon\CarbonImmutable;

/** Compare the same accounts across two complete calendar periods. */
final class PerformanceReport
{
    public static function build(array $window): array
    {
        $sales = SalesSummary::from($window['sources'], $window['currency']);
        $current = self::period($window, $sales);
        $totals = $current['totals'];
        $previous = $window['previous'];
        $before = $previous ? self::period($previous, SalesSummary::from($previous['sources'], $window['currency'])) : null;
        $findings = [
            $before ? self::comparison($current, $before, $sales) : [
                'title' => 'No complete comparison period',
                'severity' => 'info',
                'detail' => 'A comparison requires every account and the sales provider for every day of the preceding period.',
                'recommendation' => 'Supply any missing days to compare periods.',
            ],
            $sales->breakdown(),
        ];
        foreach ($current['accounts'] as $account) {
            $noConversions = $account['spend_cents'] > 0 && $account['conversions'] == 0;
            $findings[] = [
                'title' => $account['name'],
                'severity' => $noConversions ? 'warning' : 'info',
                'detail' => $sales->money($account['spend_cents']).' spent, '.number_format($account['clicks'])
                    .' clicks and '.self::countLabel($account['conversions']).' attributed conversions.',
                'recommendation' => $noConversions ? 'Check tracking and the attribution window before increasing spend on this account.' : '',
            ];
        }

        return [
            'title' => $current['days'] === 7 ? 'Weekly performance report' : 'Monthly performance report',
            'summary' => "{$current['start']} to {$current['end']}. {$sales->provider} supplies confirmed sales. Platforms can claim credit for the same sale, so attributed conversions may overlap.",
            'metrics' => [
                ...$sales->metrics(),
                ['label' => 'Spend', 'value' => $sales->money($totals['spend_cents'])],
                ['label' => 'Clicks', 'value' => number_format($totals['clicks'])],
                ['label' => 'Attributed conversions', 'value' => self::countLabel($totals['conversions'])],
                ['label' => 'Cost per attributed conversion', 'value' => PerformanceWindow::averageCost(
                    $totals['spend_cents'], $totals['conversions'], $sales->currency)],
            ],
            'findings' => $findings,
            'totals' => $totals,
            'accounts' => array_values($current['accounts']),
        ];
    }

    private static function period(array $window, SalesSummary $sales): array
    {
        $accounts = [];
        foreach ($window['sources'] as $source) {
            if ($source['kind'] !== 'performance') {
                continue;
            }

            $rows = array_merge(...array_values($source['days']));
            $accounts[$source['uuid']] = [
                'name' => $source['name'],
                'spend_cents' => array_sum(array_column($rows, 'spend_cents')),
                'clicks' => array_sum(array_column($rows, 'clicks')),
                'conversions' => round(array_sum(array_column($rows, 'conversions')), 6),
            ];
        }

        return [
            'start' => $window['start'],
            'end' => $window['end'],
            'days' => 1 + (int) CarbonImmutable::parse($window['start'])->diffInDays($window['end']),
            'accounts' => $accounts,
            'totals' => $sales->totals + [
                'spend_cents' => array_sum(array_column($accounts, 'spend_cents')),
                'clicks' => array_sum(array_column($accounts, 'clicks')),
                'conversions' => round(array_sum(array_column($accounts, 'conversions')), 6),
            ],
        ];
    }

    private static function comparison(array $current, array $before, SalesSummary $sales): array
    {
        $old = $before['totals'];
        $new = $current['totals'];
        $detail = "Confirmed sales moved from {$old['confirmed']} to {$new['confirmed']}, net sales from "
            .$sales->money($old['net_cents']).' to '.$sales->money($new['net_cents'])
            .' and spend from '.$sales->money($old['spend_cents']).' to '.$sales->money($new['spend_cents']).'.';
        if ($before['days'] !== $current['days']) {
            $detail .= " The previous period had {$before['days']} days and this one had {$current['days']}.";
        }

        foreach (['spend_cents' => 'spend', 'conversions' => 'attributed conversions'] as $field => $label) {
            $largest = 0;
            $change = '';
            foreach ($current['accounts'] as $id => $account) {
                $from = $before['accounts'][$id][$field];
                $to = $account[$field];
                $difference = abs($to - $from);
                if ($difference > $largest) {
                    $largest = $difference;
                    $change = " {$account['name']} had the largest change in {$label}, from "
                        .($field === 'spend_cents' ? $sales->money($from).' to '.$sales->money($to)
                            : self::countLabel($from).' to '.self::countLabel($to)).'.';
                }
            }
            $detail .= $change;
        }

        $decline = $new['net_cents'] < $old['net_cents'] || $new['confirmed'] < $old['confirmed'];

        return [
            'title' => "Compared with {$before['start']} to {$before['end']}",
            'severity' => $decline ? 'warning' : 'info',
            'detail' => $detail,
            'recommendation' => $decline ? 'Check refunds, cancellations and pending sales before linking the decline to ad activity.' : '',
        ];
    }

    private static function countLabel(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6), '0'), '.');
    }
}
