<?php

namespace App\Services\AgentWork;

use Carbon\CarbonImmutable;

/** GA4 counts active users who reach each step in order. No visitor-level data is requested. */
final readonly class GoogleFunnel
{
    public const STEPS = [
        'lead' => ['session_start', 'form_start', 'form_submit'],
        'shop' => ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'],
        'signup' => ['session_start', 'sign_up'],
    ];

    private const CHECKS = [
        'form_start' => 'Check whether the form is visible on the landing page. Test a clearer link that takes visitors straight to it.',
        'form_submit' => 'Submit the form on mobile. Check validation errors, required fields and the confirmation page against received leads.',
        'add_to_cart' => 'Test the add-to-cart button and variant selection on a product page. Check whether delivery costs are clear before adding an item.',
        'begin_checkout' => 'Try the cart on mobile and check for surprise fees, forced sign-in or an unclear checkout button.',
        'purchase' => 'Test payment and order confirmation on mobile. Reconcile recorded purchases with actual orders before changing checkout.',
        'sign_up' => 'Complete registration on mobile and check authentication redirects. Compare recorded sign-ups with created accounts.',
    ];

    private array $steps;

    private array $ranges;

    public function __construct(string $funnel, string $start, string $end)
    {
        $this->steps = self::STEPS[$funnel];
        $this->ranges = self::periods($start, $end);
    }

    public static function periods(string $start, string $end): array
    {
        $from = CarbonImmutable::parse($start, 'UTC');
        $days = 1 + (int) $from->diffInDays(CarbonImmutable::parse($end, 'UTC'));

        return [
            ['name' => 'current', 'startDate' => $start, 'endDate' => $end],
            ['name' => 'previous', 'startDate' => $from->subDays($days)->toDateString(), 'endDate' => $from->subDay()->toDateString()],
        ];
    }

    public function request(): array
    {
        return [
            'dateRanges' => $this->ranges,
            'funnel' => [
                'isOpenFunnel' => false,
                'steps' => array_map(static fn ($event) => [
                    'name' => $event,
                    'filterExpression' => ['funnelEventFilter' => ['eventName' => $event]],
                ], $this->steps),
            ],
        ];
    }

    public function report(array $response): array
    {
        $table = $response['funnelTable'] ?? [];
        $counts = is_array($table) ? $this->counts($table) : [];
        $current = $counts['current'] ?? [];
        $prior = $counts['previous'] ?? [];
        $steps = implode(' → ', $this->steps);
        $period = $this->ranges[0]['startDate'].' to '.$this->ranges[0]['endDate'];
        $metrics = $findings = [];
        if (! $current || ! $current[0]) {
            $findings[] = ['severity' => 'warning', 'title' => 'GA4 funnel unavailable',
                'detail' => "GA4 did not return a complete, consistent sequence with entrants for {$period} ({$steps}). No drop-off was inferred.",
                'recommendation' => 'Check that these events fire in order in GA4 DebugView, confirm consent settings and review reporting thresholds.'];

            return compact('metrics', 'findings');
        }

        if (! empty($table['metadata']['samplingMetadatas'])) {
            $findings[] = ['severity' => 'info', 'title' => 'GA4 sampling',
                'detail' => 'GA4 flagged sampling for this funnel. Treat the counts and comparisons as estimates.',
                'recommendation' => 'Confirm material changes in GA4 before changing the customer journey.'];
        }

        $largest = 0;
        $step = null;
        foreach ($this->steps as $i => $event) {
            $metrics[] = ['label' => "GA4 active users at {$event}", 'value' => (string) $current[$i]];
            if ($i && $largest < $current[$i - 1] - $current[$i]) {
                $largest = $current[$i - 1] - $current[$i];
                $step = $i;
            }
        }
        $last = count($current) - 1;
        $rate = self::percent($current[$last], $current[0]);
        $metrics[] = ['label' => 'GA4 funnel completion', 'value' => $rate];
        $detail = "{$period}. {$steps}. {$current[$last]} of {$current[0]} active users reached the final step ({$rate}). Steps can span sessions.";
        $action = 'Check the event sequence against actual outcomes. The funnel alone cannot establish why users stopped.';
        if ($prior && $prior[0]) {
            $previous = $this->ranges[1]['startDate'].' to '.$this->ranges[1]['endDate'];
            $before = self::percent($prior[$last], $prior[0]);
            $detail .= " {$previous}. {$prior[$last]} of {$prior[0]} reached it ({$before}).";
            if ($current[0] > $prior[0] && $current[$last] <= $prior[$last]) {
                $action = 'More users entered without an increase in completions. Compare the traffic mix and step completion rates before increasing spend.';
            } elseif ($current[0] < $prior[0] && $current[$last] <= $prior[$last]) {
                $action = 'Fewer users entered. Check traffic sources alongside completion rates before changing the page.';
            }
        } else {
            $detail .= ' No comparable prior period was available.';
        }
        $findings[] = ['severity' => 'info', 'title' => 'GA4 ordered funnel', 'detail' => $detail, 'recommendation' => $action];
        if ($step !== null) {
            $from = $current[$step - 1];
            $next = $this->steps[$step];
            $loss = self::percent($largest, $from);
            $detail = "{$largest} of {$from} active users ({$loss}) did not reach {$next} in the measured sequence.";
            if ($prior && $prior[$step - 1]) {
                $detail .= ' Prior drop-off at this step was '.self::percent($prior[$step - 1] - $prior[$step], $prior[$step - 1]).'.';
            }
            $findings[] = ['severity' => 'warning', 'title' => 'Largest GA4 drop by users · '.$this->steps[$step - 1].' → '.$next,
                'detail' => $detail,
                'recommendation' => "Verify {$next} tracking in GA4 DebugView first. ".self::CHECKS[$next]];
        }
        if ($current[$last] === 0) {
            $firstZero = $this->steps[array_search(0, $current, true)];
            $findings[] = ['severity' => 'warning', 'title' => "No recorded users at {$firstZero}",
                'detail' => 'A zero can indicate missing instrumentation or consent gaps. It does not establish that users abandoned this step.',
                'recommendation' => "Complete a test journey and confirm GA4 receives {$firstZero} after the preceding event."];
        }

        return compact('metrics', 'findings') + ['loss' => $step !== null ? $this->steps[$step - 1].' → '.$this->steps[$step] : null];
    }

    private static function percent(int $part, int $whole): string
    {
        return number_format(100 * $part / $whole, 1).'%';
    }

    /** Match by the API's headers, named ranges and numbered steps, never by row order. */
    private function counts(array $table): array
    {
        if (! is_array($table['dimensionHeaders'] ?? null) || ! is_array($table['metricHeaders'] ?? null)
            || ! is_array($table['rows'] ?? null) || ! empty($table['metadata']['subjectToThresholding'])) {
            return [];
        }
        $dimensions = array_column($table['dimensionHeaders'], 'name');
        $step = array_search('funnelStepName', $dimensions, true);
        $range = array_search('dateRange', $dimensions, true);
        $metrics = array_column($table['metricHeaders'], 'name');
        $users = array_search('activeUsers', $metrics, true);
        if (count($table['dimensionHeaders']) !== 2 || count($table['metricHeaders']) !== count($metrics)
            || $step === false || $range === false || $users === false) {
            return [];
        }

        $expected = [];
        foreach ($this->steps as $index => $event) {
            $expected[($index + 1).'. '.$event] = $index;
        }
        $counts = ['current' => [], 'previous' => []];
        foreach ($table['rows'] as $row) {
            $period = $row['dimensionValues'][$range]['value'] ?? null;
            $name = $row['dimensionValues'][$step]['value'] ?? null;
            $count = $row['metricValues'][$users]['value'] ?? null;
            if (! is_string($period) || ! isset($counts[$period]) || ! is_string($name) || ! isset($expected[$name])
                || isset($counts[$period][$expected[$name]]) || ! is_string($count) || ! preg_match('/^\d{1,15}$/D', $count)) {
                return [];
            }
            $counts[$period][$expected[$name]] = (int) $count;
        }
        foreach ($counts as $period => $values) {
            ksort($values);
            // A later step cannot have more users in a closed funnel.
            $ordered = array_values($values);
            foreach ($ordered as $i => $users) {
                if ($i && $users > $ordered[$i - 1]) {
                    $ordered = [];
                    break;
                }
            }
            $counts[$period] = count($ordered) === count($expected) ? $ordered : [];
        }

        return $counts;
    }
}
