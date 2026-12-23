<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Analysis\PerformanceWindow;

final class PaidMediaManager implements RunnableAgent
{
    public function actions(): array
    {
        return ['review'];
    }

    public function settings(array $input): array
    {
        return PerformanceWindow::settings($input, budget: true);
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        $window = PerformanceWindow::forHire($hire);
        if (! isset($hire->settings['daily_budget']) && isset($hire->settings['performance_source'])) {
            $report = (new ReportingAnalyst)->run($hire, $item);
            $report['title'] = 'Paid media performance review';
            $report['summary'] .= ' Add a daily target for budget pacing. No spending limits were changed.';

            return $report;
        }
        $daily = PerformanceWindow::cents($hire->settings['daily_budget']);
        $plan = count($window->days) * $daily;
        $spend = array_sum(array_column($window->days, 'spend'));
        $pace = number_format(100 * $spend / $plan, 1).'%';
        $over = [];
        $withoutConversions = 0;
        $withoutClicks = 0;
        foreach ($window->days as $date => $day) {
            if ($day['spend'] > $daily) {
                $over[$date] = $day['spend'];
            }
            if ($day['conversions'] == 0) {
                $withoutConversions += $day['spend'];
            }
            if ($day['clicks'] === 0) {
                $withoutClicks += $day['spend'];
            }
        }

        $findings = $window->warnings;
        $difference = PerformanceWindow::money(abs($spend - $plan));
        $findings[] = [
            'severity' => $spend > $plan || $spend === 0 ? 'warning' : 'info',
            'title' => match (true) {
                $spend === 0 => 'No spend recorded',
                $spend > $plan => "{$difference} above plan",
                $spend < $plan => "{$difference} below plan",
                default => 'Spend matches the plan',
            },
            'detail' => 'Compared '.count($window->days).' recorded days with a daily portfolio budget of '.PerformanceWindow::money($daily).'.',
            'recommendation' => match (true) {
                $spend === 0 => 'Check campaign status, eligibility and billing, then confirm delivery in the platform.',
                $spend > $plan => 'Check live spending limits and any recent budget changes before approving more spend.',
                $spend < $plan => 'Check delivery restrictions, search demand and qualified results before raising bids.',
                default => 'Verify lead quality before continuing at the same budget.',
            },
        ];

        if ($over) {
            $peak = max($over);
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Daily budget exceeded on '.count($over).' recorded days',
                'detail' => 'The highest spend was '.PerformanceWindow::money($peak).' on '.array_search($peak, $over, true).'.',
                'recommendation' => 'Review the campaigns that contributed to the peak. A daily target can differ from a platform billing limit.',
            ];
        }
        if ($withoutClicks > 0 || $withoutConversions > 0) {
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Check delivery and measurement',
                'detail' => PerformanceWindow::money($withoutClicks).' was spent on days without clicks and '
                    .PerformanceWindow::money($withoutConversions).' on days without recorded conversions. These amounts can overlap.',
                'recommendation' => 'Check tracking, click quality and the conversion window before treating this spend as ineffective.',
            ];
        }

        return [
            'title' => 'Paid media budget review',
            'summary' => "{$window->period}. {$window->source} The comparison uses the supplied budget. No campaigns or spending limits were changed.",
            'metrics' => [
                ['label' => 'Recorded spend', 'value' => PerformanceWindow::money($spend)],
                ['label' => 'Budget for recorded days', 'value' => PerformanceWindow::money($plan)],
                ['label' => 'Budget used', 'value' => $pace],
                ['label' => 'Cost per conversion', 'value' => PerformanceWindow::costPerConversion($window->days)],
            ],
            'findings' => $findings,
        ];
    }
}
