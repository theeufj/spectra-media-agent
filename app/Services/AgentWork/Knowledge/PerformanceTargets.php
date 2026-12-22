<?php

namespace App\Services\AgentWork\Knowledge;

use App\Services\AgentWork\Analysis\PerformanceWindow;

/** Explicit targets inform recommendations only. They never set a budget or redefine a conversion. */
final class PerformanceTargets
{
    private const METRICS = [
        'reporting_analyst' => ['Conversions', 'GA4 key events', 'HubSpot won deals'],
        'conversion_manager' => ['Missing website event', 'Duplicate rows', 'GA4 key events', 'HubSpot won deals'],
        'paid_media_manager' => ['Budget used'],
    ];

    private const LABELS = [
        'Conversions' => 'Weekly conversions target',
        'GA4 key events' => 'Weekly GA4 key events target',
        'HubSpot won deals' => 'Weekly HubSpot won deals target',
        'Missing website event' => 'Maximum missing website events',
        'Duplicate rows' => 'Maximum duplicate rows',
        'Budget used' => 'Maximum weekly budget used',
    ];

    /** @return list<array{title:string,detail:string,recommendation:string,indexes:list<int>}> */
    public function compare(string $role, array $report, #[\SensitiveParameter] array $results): array
    {
        $metrics = array_column($report['metrics'], 'value', 'label');
        if (count($metrics) !== count($report['metrics'])) {
            return []; // Ambiguous report labels.
        }
        $incomplete = array_intersect(array_column($report['findings'], 'title'), [
            'Incomplete week', 'Today is still in progress', 'Latest figures are historical',
        ]);
        $goals = $this->goals($results);
        $missed = $met = [];
        foreach (self::METRICS[$role] ?? [] as $metric) {
            $label = self::LABELS[$metric];
            $matches = $goals[strtolower($label)] ?? [];
            if (count($matches) !== 1 || ! isset($metrics[$metric])) {
                continue;
            }
            // GA4 and CRM have independent seven-day windows, even with an incomplete ads export.
            if ($incomplete && in_array($metric, ['Conversions', 'Budget used'], true)) {
                continue;
            }

            $target = array_key_first($matches);
            $indexes = array_keys($matches[$target]);
            $maximum = str_starts_with($label, 'Maximum');
            $name = $metric === 'Missing website event' ? 'Missing website events' : $metric;
            if ($metric === 'Budget used') {
                // The displayed percentage is rounded. A one-cent overspend can look like 100.0%.
                $spend = $this->cents($metrics['Recorded spend'] ?? '');
                $plan = $this->cents($metrics['Budget for recorded days'] ?? '');
                if ($spend === null || ! $plan) {
                    continue;
                }
                $passed = $spend * 100 <= $plan * $target;
                $detail = 'Recorded spend was '.PerformanceWindow::money($spend).' against a weekly plan of '
                    .PerformanceWindow::money($plan).". Your limit is {$target}% of that plan.";
            } else {
                $actual = $metrics[$metric];
                if (! preg_match('/^\d{1,12}(?:\.\d{1,8})?$/D', $actual)) {
                    continue;
                }
                $passed = $maximum ? $actual <= $target : $actual >= $target;
                $detail = $maximum ? "The export shows {$actual}. Your limit is {$target} per export."
                    : "The report shows {$actual} against a weekly target of {$target}.";
            }

            if ($passed) {
                $title = $name.($maximum ? ' within limit' : ' target reached');
                $recommendation = match ($metric) {
                    'Budget used' => 'Check daily peaks as well as weekly pacing before making budget decisions.',
                    'Missing website event', 'Duplicate rows' => 'Repeat the check after late confirmations settle.',
                    default => 'Compare the next full week before treating this as a sustained result.',
                };
                $met[] = compact('title', 'detail', 'recommendation', 'indexes');
            } else {
                $title = $name.($maximum ? ' above limit' : ' below target');
                $recommendation = match ($metric) {
                    'Conversions' => 'Check attribution delays and compare ad conversions with confirmed sales before changing spend.',
                    'GA4 key events' => 'Review key event definitions and consent coverage before diagnosing a drop in demand.',
                    'HubSpot won deals' => 'Check close dates and deal stages before attributing the shortfall to marketing.',
                    'Missing website event' => 'Separate offline bookings from missing website callbacks before changing tracking.',
                    'Duplicate rows' => 'Review repeated confirmations and retries before counting these references.',
                    'Budget used' => 'Check campaign pacing and recent budget changes before approving more spend.',
                };
                $missed[] = compact('title', 'detail', 'recommendation', 'indexes');
            }
        }

        return array_slice([...$missed, ...$met], 0, 2);
    }

    /**
     * Accept only complete notes of standalone declarations, such as "Weekly conversions target: 20".
     * Never take a threshold from a clipped passage or discard extra conditions in a note.
     */
    private function goals(#[\SensitiveParameter] array $results): array
    {
        $goals = $qualified = [];
        $labels = array_map('strtolower', self::LABELS);
        foreach ($results as $index => $source) {
            if ($source['category'] !== 'targets' || $source['method'] !== 'direct') {
                continue;
            }
            $note = strtolower($source['excerpt']);
            $lines = $this->declarations($note, $labels);
            if ($lines === null) {
                // Conditional targets in other notes make even a clean declaration ambiguous.
                foreach ($labels as $label) {
                    if (str_contains($note, $label)) {
                        $qualified[$label] = true;
                    }
                }

                continue;
            }
            foreach ($lines as [$label, $target]) {
                $goals[$label][$target][$index] = true;
            }
        }

        return array_diff_key($goals, $qualified);
    }

    private function declarations(#[\SensitiveParameter] string $note, array $labels): ?array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $note) as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (! preg_match('/^([a-z0-9 ]+):\h*(0|[1-9]\d{0,8})(%?)\.?$/D', trim($line), $parts)
                || ! in_array($parts[1], $labels, true)) {
                return null;
            }
            [, $label, $value, $unit] = $parts;
            $percent = $label === $labels['Budget used'];
            if ($unit !== ($percent ? '%' : '') || ($percent && $value > 100)) {
                return null;
            }
            $lines[] = [$label, (int) $value];
        }

        return $lines;
    }

    private function cents(string $value): ?int
    {
        $amount = str_replace(',', '', $value);
        if (! preg_match('/^\d{1,10}\.\d{2}$/D', $amount)) {
            return null;
        }
        $cents = PerformanceWindow::cents($amount);

        return PerformanceWindow::money($cents) === $value ? $cents : null;
    }
}
