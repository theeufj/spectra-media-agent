<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use Carbon\CarbonImmutable;

/** GA4 counts active users who reach each step in order. No visitor-level data is requested. */
final readonly class GoogleFunnel
{
    /** A small-sample caution for recommendations, not a statistical significance test. */
    public const MIN_ONBOARDING_USERS = 10;

    public const STEPS = [
        'lead' => ['session_start', 'form_start', 'form_submit'],
        'shop' => ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'],
        'signup' => ['session_start', 'sign_up'],
        'onboarding' => ['invitation_accepted', 'business_setup_complete', 'source_connected', 'report_viewed'],
    ];

    private const CHECKS = [
        'form_start' => 'Check whether the form is visible on the landing page. Test a clearer link that takes visitors straight to it.',
        'form_submit' => 'Submit the form on mobile. Check validation errors, required fields and the confirmation page against received leads.',
        'add_to_cart' => 'Test the add-to-cart button and variant selection on a product page. Check whether delivery costs are clear before adding an item.',
        'begin_checkout' => 'Try the cart on mobile and check for surprise fees, forced sign-in or an unclear checkout button.',
        'purchase' => 'Test payment and order confirmation on mobile. Reconcile recorded purchases with actual orders before changing checkout.',
        'sign_up' => 'Complete registration on mobile and check authentication redirects. Compare recorded sign-ups with created accounts.',
        'business_setup_complete' => 'Replay the invitation to website confirmation. Check the Google sign-in return, URL validation and errors saving the business. Test prefilling the website.',
        'source_connected' => 'Check whether the owner can select a source, approve read access and save a matching property. Review cancelled sign-ins and empty account lists before changing the setup instructions.',
        'report_viewed' => 'Check whether the first report finished and whether the owner can find and open it. Test a direct link to the completed report in the workspace.',
    ];

    private array $steps;

    private array $ranges;

    public function __construct(private string $funnel, string $start, string $end)
    {
        $this->steps = self::STEPS[$funnel];
        $this->ranges = self::periods($start, $end);
    }

    /** Unlike expanded access, this permission belongs to just one assignment. */
    public static function canReadOnboarding(AgentHire $hire, AgentToolGrant $grant): bool
    {
        return $grant->tool === 'ga4' && $hire->role === 'conversion_manager'
            && $hire->customer_id === $grant->customer_id && in_array($hire->id, $grant->hire_ids, true)
            && filled($hire->uuid) && ($grant->credentials['onboarding_funnel_for'] ?? null) === $hire->uuid;
    }

    public static function checkFor(string $next): string
    {
        return "Verify {$next} tracking in GA4 DebugView first. ".self::CHECKS[$next];
    }

    public static function onboardingTransition(string $next): string
    {
        return match ($next) {
            'business_setup_complete' => 'accepting an invitation and completing business setup',
            'source_connected' => 'completing business setup and connecting a data source',
            'report_viewed' => 'connecting a data source and opening a report',
            default => throw new \InvalidArgumentException('Unknown onboarding step.'),
        };
    }

    /** Index of the first step with the largest absolute loss, shared by reports and recommendations. */
    public static function largestDrop(array $counts): ?int
    {
        $largest = 0;
        $step = null;
        $counts = array_values($counts);
        foreach ($counts as $index => $users) {
            if ($index && $largest < $counts[$index - 1] - $users) {
                $largest = $counts[$index - 1] - $users;
                $step = $index;
            }
        }

        return $step;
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
        $onboarding = $this->funnel === 'onboarding';
        if (! $current || ! $current[0]) {
            $empty = $onboarding && $current;
            $findings[] = ['severity' => 'warning', 'title' => 'GA4 funnel unavailable',
                'detail' => $empty
                    ? "No active users entered the recorded onboarding sequence during {$period}. Completion and drop-off rates are undefined."
                    : "GA4 did not return a complete, consistent sequence with entrants for {$period} ({$steps}). No drop-off was inferred.",
                'recommendation' => $onboarding
                    ? 'Confirm analytics consent and the four events in order. Check GA4 processing and privacy thresholds. Retry once the reporting window includes a completed onboarding day.'
                    : 'Check that these events fire in order in GA4 DebugView, confirm consent settings and review reporting thresholds.'];

            return compact('metrics', 'findings');
        }

        $sampled = ! empty($table['metadata']['samplingMetadatas']);
        if ($sampled) {
            $findings[] = ['severity' => 'info', 'title' => 'GA4 sampling',
                'detail' => 'GA4 flagged sampling for this funnel. Treat the counts and comparisons as estimates.',
                'recommendation' => 'Confirm material changes in GA4 before changing the customer journey.'];
        }

        $step = self::largestDrop($current);
        foreach ($this->steps as $i => $event) {
            $metrics[] = ['label' => "GA4 active users at {$event}", 'value' => (string) $current[$i]];
            if ($onboarding && $i) {
                $base = $current[$i - 1];
                $lost = $base - $current[$i];
                $metrics[] = ['label' => "Drop before {$event}", 'value' => $base ? $lost.' ('.self::percent($lost, $base).')' : 'No entrants'];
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
        if ($onboarding) {
            $summary = "GA4 recorded all four onboarding steps from invitation acceptance to report view for {$current[$last]} of {$current[0]} consenting users ({$rate}).";
            if ($step !== null) {
                $summary .= ' The largest gap was between '.self::onboardingTransition($this->steps[$step]).'.';
            }
            if ($sampled) {
                $summary .= ' GA4 sampled these counts.';
            }
            $detail .= ' GA4 counts consenting active users. A business can have several users. Only steps recorded in order within the window count. Later completions and consent gaps can look like losses.';
            if ($current[$step !== null ? $step - 1 : 0] < self::MIN_ONBOARDING_USERS) {
                $summary .= ' The sample is small.';
                $detail .= ' Small sample. Verify individual steps before treating this as a pattern.';
            }
            $action = $step !== null ? 'Check for delayed completions and test activity before changing onboarding.'
                : 'No measured loss. Monitor the next completed week and check invitation acceptance separately from invitations sent.';
        }
        $findings[] = ['severity' => 'info', 'title' => $onboarding ? 'GA4 onboarding funnel' : 'GA4 ordered funnel', 'detail' => $detail, 'recommendation' => $action];
        if ($step !== null) {
            $from = $current[$step - 1];
            $largest = $from - $current[$step];
            $next = $this->steps[$step];
            $loss = self::percent($largest, $from);
            $detail = "{$largest} of {$from} active users ({$loss}) did not reach {$next} in the measured sequence.";
            if ($prior && $prior[$step - 1]) {
                $detail .= ' Prior drop-off at this step was '.self::percent($prior[$step - 1] - $prior[$step], $prior[$step - 1]).'.';
            }
            $findings[] = ['severity' => 'warning', 'title' => 'Largest GA4 drop by users · '.$this->steps[$step - 1].' → '.$next,
                'detail' => $detail,
                'recommendation' => self::checkFor($next)];
        }
        if ($current[$last] === 0) {
            $firstZero = $this->steps[array_search(0, $current, true)];
            $findings[] = ['severity' => 'warning', 'title' => "No recorded users at {$firstZero}",
                'detail' => 'A zero can indicate missing instrumentation or consent gaps. It does not establish that users abandoned this step.',
                'recommendation' => "Complete a test journey and confirm GA4 receives {$firstZero} after the preceding event."];
        }

        return compact('metrics', 'findings') + (isset($summary) ? ['summary' => $summary] : [])
            + ['loss' => $step !== null ? $this->steps[$step - 1].' → '.$this->steps[$step] : null];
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
            // GA4 can interleave a combined total with each step's named date ranges.
            if ($period === 'RESERVED_TOTAL') {
                continue;
            }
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
