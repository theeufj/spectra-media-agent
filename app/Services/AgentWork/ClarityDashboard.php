<?php

namespace App\Services\AgentWork;

/** Project-wide dashboard totals only. Never copy page, referrer or user data into work history. */
final class ClarityDashboard
{
    private const FRICTION = [
        'DeadClickCount' => ['dead clicks', 'Check unresponsive controls',
            'Open the click heatmap on the busiest landing page. Test the most-clicked inactive elements on mobile and desktop. Make them responsive or remove the visual cue to click.'],
        'RageClickCount' => ['rage clicks', 'Check repeated clicks',
            'Review recordings filtered to rage clicks in Clarity. Test the affected control on a slow connection and try an immediate loading or confirmation state.'],
        'QuickbackClick' => ['quick backs', 'Check whether the destination matches the promise',
            'Review quick-back recordings in Clarity. Compare the first screen with the link or ad that brought visitors there. Test clearer offer wording and a visible next step.'],
        'ExcessiveScroll' => ['excessive scrolling', 'Check whether visitors can find the next step',
            'Inspect scroll heatmaps on key pages by device. Test bringing the relevant price, eligibility details or next step closer to the offer.'],
        'ScriptErrorCount' => ['script errors', 'Check scripts on the conversion path',
            'Review Clarity recordings with script errors and reproduce the affected step in the same browser. Verify that submission and confirmation both work.'],
        'ErrorClickCount' => ['error clicks', 'Check errors after clicks',
            'Review error-click recordings in Clarity. Reproduce the action on the affected device and check for a JavaScript error before changing the page.'],
    ];

    public readonly int $sessions;

    private array $rows = [];

    private array $devices = [];

    public function __construct(#[\SensitiveParameter] array $dashboard)
    {
        foreach ($dashboard as $block) {
            $name = $block['metricName'] ?? null;
            $rows = $block['information'] ?? null;
            if (! is_string($name) || ! is_array($rows) || ! array_is_list($rows)) {
                continue;
            }
            $name = str_replace(' ', '', $name);
            if ($name === 'Device') {
                foreach ($rows as $device) {
                    $label = match ($device['name'] ?? null) {
                        'PC' => 'desktop', 'Mobile' => 'mobile', 'Tablet' => 'tablet',
                        default => null,
                    };
                    if ($label !== null) {
                        $this->devices[$label] = self::count($device['sessionsCount'] ?? null);
                    }
                }
            }
            // Only a single, ungrouped value can represent a project total.
            if ((isset(self::FRICTION[$name]) || in_array($name, ['Traffic', 'ScrollDepth', 'EngagementTime'], true))
                && count($rows) === 1 && is_array($rows[0])) {
                $this->rows[$name] = $rows[0];
            }
        }

        $total = self::count($this->rows['Traffic']['totalSessionCount'] ?? null);
        if ($total === null) {
            throw new WorkUnavailable('clarity', 'Clarity did not return a usable session total. Check the project token and export quota.');
        }
        $this->sessions = $total;
    }

    /** @return array{metrics:list<array{label:string,value:string}>,findings:list<array{severity:string,title:string,detail:string,recommendation:string}>} */
    public function report(): array
    {
        $metrics = [];
        $add = static function (string $label, ?float $value, string $unit = '') use (&$metrics): void {
            if ($value !== null) {
                $metrics[] = ['label' => "Clarity {$label} (72h)", 'value' => self::display($value).$unit];
            }
        };
        $traffic = $this->rows['Traffic'];
        $add('sessions', $this->sessions);
        $add('bot sessions', self::count($traffic['totalBotSessionCount'] ?? null));
        $add('distinct users', self::count($traffic['distinctUserCount'] ?? $traffic['distantUserCount'] ?? null));
        $add('pages per session', self::number($traffic['pagesPerSessionPercentage'] ?? $traffic['PagesPerSessionPercentage'] ?? null));
        $depth = self::number($this->rows['ScrollDepth']['averageScrollDepth'] ?? null, 100);
        $add('average scroll depth', $depth, '%');
        $add('active time', self::number($this->rows['EngagementTime']['activeTime'] ?? null), ' s');
        $add('total time', self::number($this->rows['EngagementTime']['totalTime'] ?? null), ' s');

        foreach ($this->devices as $label => $count) {
            $add($label.' sessions', $count);
        }

        $signals = [];
        foreach (self::FRICTION as $name => [$label, $title, $recommendation]) {
            $row = $this->rows[$name] ?? [];
            // sessionsCount is the denominator. subTotal counts events, not people.
            $events = self::count($row['subTotal'] ?? null);
            $rate = self::number($row['sessionsWithMetricPercentage'] ?? null, 100);
            $add($label, $events);
            $add('sessions with '.$label, $rate, '%');
            if ($this->sessions === 0 || ! ($events > 0 || $rate > 0)) {
                continue;
            }

            $detail = $rate > 0
                ? 'Clarity recorded '.$label.' in '.self::display($rate).'% of sessions over 72 hours.'
                : 'Clarity recorded '.$label." over 72 hours ({$events} events).";
            $signals[] = ['rank' => [$rate ?? -1, $events ?? 0], 'finding' => ['severity' => 'warning', ...compact('title', 'detail', 'recommendation')]];
        }
        usort($signals, fn ($a, $b) => $b['rank'] <=> $a['rank']);
        $findings = array_column(array_slice($signals, 0, 2), 'finding');
        $findings[] = [
            'severity' => 'info', 'title' => 'Check where sessions end',
            'detail' => ($depth !== null ? 'Average scroll depth was '.self::display($depth).'%. ' : '')
                .'Clarity’s 72-hour totals can overlap. They cannot identify a funnel exit or establish why a conversion changed.',
            'recommendation' => 'Use an ordered analytics funnel to locate losses. In Clarity, inspect heatmaps and recordings on that step by device. Test one change and compare the same step’s completion rate.',
        ];

        return compact('metrics', 'findings');
    }

    private static function display(float $value): string
    {
        return $value > 0 && $value < 0.01 ? 'less than 0.01' : (string) round($value, 2);
    }

    private static function count(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d{1,15}$/D', $value)) {
            return (int) $value;
        }

        return is_int($value) && $value >= 0 && $value < 1e15 ? $value : null;
    }

    private static function number(mixed $value, float $maximum = 1e15): ?float
    {
        return is_numeric($value) && $value >= 0 && $value <= $maximum ? (float) $value : null;
    }
}
