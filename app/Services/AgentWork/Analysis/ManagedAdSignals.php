<?php

namespace App\Services\AgentWork\Analysis;

use App\Models\AgentHire;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Report one authorised account at a time. Attributed conversions and currencies may overlap or differ. */
final class ManagedAdSignals
{
    public static function forHire(AgentHire $hire, string $tool, #[\SensitiveParameter] string $csv): array
    {
        $provider = match ($tool) {
            'google_ads' => 'Google Ads',
            'microsoft_ads' => 'Microsoft Advertising',
            default => throw new WorkUnavailable('unsupported_ads', 'This managed advertising source is unavailable.'),
        };
        // Never let a failed live read fall back to saved campaign snapshots.
        if (! trim($csv)) {
            throw new WorkUnavailable('empty_ads', "{$provider} returned no daily totals. Check delivery and retry.");
        }

        $context = clone $hire;
        $context->settings = ['performance_csv' => $csv, 'performance_source' => $tool];
        try {
            $window = PerformanceWindow::forHire($context);
        } catch (ValidationException) {
            throw new WorkUnavailable('invalid_ads', "{$provider} returned inconsistent daily totals. Refresh the account report.");
        }

        $current = self::totals($window->days);
        $metrics = [
            ['label' => "{$provider} period", 'value' => $window->period],
            ['label' => "{$provider} spend", 'value' => $current['spend']],
            ['label' => "{$provider} clicks", 'value' => (string) $current['clicks']],
            ['label' => "{$provider} attributed conversions", 'value' => (string) $current['conversions']],
            ['label' => "{$provider} CPA", 'value' => $current['cpa']],
        ];
        $findings = $window->warnings;
        foreach ($findings as $i => $warning) {
            $findings[$i]['title'] = $provider.' · '.$warning['title'];
        }

        $prior = null;
        $detail = "{$window->period}. {$window->source} Platforms can attribute the same sale to different ads.";
        if (count($window->days) === 7 && count($window->prior) === 7
            && array_key_last($window->days) < CarbonImmutable::today($hire->timezone ?: 'UTC')->toDateString()) {
            $prior = self::totals($window->prior);
            $dates = array_key_first($window->prior).' to '.array_key_last($window->prior);
            $detail .= " Compared with {$dates}, spend moved from {$prior['spend']} to {$current['spend']},"
                ." clicks from {$prior['clicks']} to {$current['clicks']}, attributed conversions from {$prior['conversions']} to {$current['conversions']}."
                ." Prior CPA was {$prior['cpa']}.";
        } else {
            $detail .= ' A comparison requires two complete weeks of daily figures.';
        }

        [$severity, $issue, $recommendation] = self::diagnosis($current, $prior);
        $title = $provider.' · '.$issue;
        $findings[] = compact('severity', 'title', 'detail', 'recommendation');

        return compact('metrics', 'findings');
    }

    private static function totals(array $days): array
    {
        $cents = array_sum(array_column($days, 'spend'));

        return [
            'cents' => $cents,
            'spend' => PerformanceWindow::money($cents),
            'clicks' => array_sum(array_column($days, 'clicks')),
            'conversions' => round(array_sum(array_column($days, 'conversions')), 2),
            'cpa' => PerformanceWindow::costPerConversion($days),
        ];
    }

    private static function diagnosis(array $current, ?array $prior): array
    {
        $noLift = $prior && $current['conversions'] <= $prior['conversions'];

        return match (true) {
            $noLift && $current['clicks'] > $prior['clicks'] => [
                'warning', 'More clicks without more conversions',
                'Verify the primary conversion fires and allow for delayed attribution. Compare the landing pages and search terms that gained clicks with confirmed leads or sales.',
            ],
            $current['conversions'] == 0 && ($current['cents'] || $current['clicks']) => [
                'warning', 'Activity without recorded conversions',
                'Test the conversion tag and consent flow. Check attribution delays and compare confirmed leads or orders before judging performance.',
            ],
            $noLift && $current['cents'] > $prior['cents'] => [
                'warning', 'Higher spend without more conversions',
                'Check which campaigns had higher click costs. Compare their search terms and landing page completion rates before changing bids.',
            ],
            $prior && $current['conversions'] < $prior['conversions'] => [
                'warning', 'Fewer attributed conversions',
                $current['clicks'] < $prior['clicks']
                    ? 'Check which campaigns lost clicks and review delivery changes alongside the tracking history.'
                    : 'Test the landing page and conversion event. Compare attribution delays and confirmed sales across both weeks.',
            ],
            default => [
                'info', 'Account performance',
                'Reconcile attributed conversions with confirmed bookings or sales. Keep platform totals separate to avoid counting the same outcome twice.',
            ],
        };
    }
}
