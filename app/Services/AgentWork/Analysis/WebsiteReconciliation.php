<?php

namespace App\Services\AgentWork\Analysis;

/** A provider sale survives a missing website callback. A referral can never confirm a sale. */
final class WebsiteReconciliation
{
    public static function build(array $window): array
    {
        $sales = SalesSummary::from($window['sources'], $window['currency']);
        $website = array_find($window['sources'], fn ($source) => $source['kind'] === 'website');
        $date = $window['start'];
        $events = $duplicates = [];
        $referrals = 0;
        foreach ($website['days'][$date] as $index => $row) {
            $reference = $row['reference'];
            if ($row['kind'] === 'referral') {
                $referrals++;
            } elseif ($row['kind'] !== 'confirmation') {
                // An enquiry or booking is a funnel stage, never an order confirmation.
                continue;
            } elseif (isset($events[$reference])) {
                $duplicates[] = $index + 1;
            } else {
                $events[$reference] = $index + 1;
            }
        }

        $missing = $pending = $reversed = [];
        $providerRow = 0;
        foreach ($sales->states as $reference => $state) {
            $providerRow++;
            if (! isset($events[$reference])) {
                if ($state === 'confirmed') {
                    $missing[] = $providerRow;
                }
            } elseif ($state === 'pending') {
                $pending[] = $events[$reference];
            } elseif ($state !== 'confirmed') {
                $reversed[] = $events[$reference];
            }
        }
        $websiteOnly = array_values(array_diff_key($events, $sales->states));
        $matched = $sales->totals['confirmed'] - count($missing);

        $findings = [];
        if ($missing) {
            $findings[] = self::issue('Confirmed sales without a website confirmation', $sales->provider, $missing,
                'Keep these sales. Check for phone bookings, consent restrictions and missed callbacks.');
        }
        if ($websiteOnly) {
            $findings[] = self::issue('Website confirmations without a provider record', $website['name'], $websiteOnly,
                'Check the booking date and reference at the provider before counting these sales.');
        }
        if ($pending) {
            $findings[] = self::issue('Website confirmations still pending at the provider', $website['name'], $pending,
                'Wait for a final status and check whether the website fires a confirmation too early.');
        }
        if ($reversed) {
            $findings[] = self::issue('Website confirmations later cancelled or fully refunded', $website['name'], $reversed,
                'These sales have been excluded. Check that downstream reports also reflect the reversals.');
        }
        if ($duplicates) {
            $findings[] = self::issue('Repeated website confirmations', $website['name'], $duplicates,
                'Only the first confirmation per reference was matched. Check repeated page views and callback retries.');
        }
        if (! $findings) {
            $findings[] = [
                'title' => $matched ? 'Each sale matched once' : 'No confirmed sales in either feed',
                'severity' => 'good',
                'detail' => 'The two sources agree on the confirmed sales count. Sales missing from both sources cannot be detected.',
                'recommendation' => '',
            ];
        }
        $findings[] = $sales->breakdown();

        return [
            'title' => 'Daily conversion reconciliation',
            'summary' => "{$date}. Compared {$sales->provider} with {$website['name']}. Provider confirmations count even without a website event. Referral clicks are excluded.",
            'metrics' => [
                ...$sales->metrics(),
                ['label' => 'Matched sales', 'value' => number_format($matched)],
                ['label' => 'Missing website confirmation', 'value' => number_format(count($missing))],
                ['label' => 'Unconfirmed on provider', 'value' => number_format(count($events) - $matched)],
                ['label' => 'Extra confirmations', 'value' => number_format(count($duplicates))],
                ['label' => 'Referral clicks', 'value' => number_format($referrals)],
            ],
            'findings' => $findings,
            'totals' => $sales->totals + [
                'matched' => $matched, 'missing_website' => count($missing), 'website_only' => count($websiteOnly),
                'website_pending' => count($pending), 'website_reversed' => count($reversed),
                'duplicates' => count($duplicates), 'referrals' => $referrals,
            ],
        ];
    }

    private static function issue(string $title, string $source, array $rows, string $recommendation): array
    {
        // Point staff back to the original snapshot without publishing transaction or event IDs.
        sort($rows);
        $count = count($rows);

        return [
            'title' => "{$title} ({$count})",
            'severity' => 'warning',
            'detail' => 'Check '.($count === 1 ? 'row ' : 'rows ').implode(', ', array_slice($rows, 0, 10))
                .($count > 10 ? ' and '.($count - 10).' more' : '')." in the {$source} daily feed.",
            'recommendation' => $recommendation,
        ];
    }
}
