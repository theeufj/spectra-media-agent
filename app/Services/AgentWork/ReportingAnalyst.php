<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Analysis\PerformanceReport;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use Carbon\CarbonImmutable;

final class ReportingAnalyst implements RunnableAgent
{
    public function actions(): array
    {
        return ['report'];
    }

    public function settings(array $input): array
    {
        if (($input['input_mode'] ?? null) === 'connected') {
            return ConnectedInputs::settings($input, 'reporting');
        }

        return PerformanceWindow::settings($input);
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        if ($hire->connected()) {
            return PerformanceReport::build(app(ConnectedInputs::class)->read($hire, $item));
        }

        $window = PerformanceWindow::forHire($hire);
        $spend = array_sum(array_column($window->days, 'spend'));
        $clicks = array_sum(array_column($window->days, 'clicks'));
        $conversions = array_sum(array_column($window->days, 'conversions'));
        $findings = $window->warnings;
        $findings[] = $this->compare($window);

        if ($spend > 0 && $conversions == 0) {
            $findings[] = [
                'severity' => 'warning',
                'title' => 'Spend without recorded conversions',
                'detail' => 'A cost per conversion cannot be calculated for this period.',
                'recommendation' => 'Check the conversion window and compare the export with confirmed bookings or sales before judging performance.',
            ];
        }

        return [
            'title' => 'Weekly performance report',
            'summary' => "{$window->period}. {$window->source} Conversions are reported outcomes and may overlap across platforms.",
            'metrics' => [
                ['label' => 'Spend', 'value' => PerformanceWindow::money($spend)],
                ['label' => 'Clicks', 'value' => number_format($clicks)],
                ['label' => 'Conversions', 'value' => (string) round($conversions, 2)],
                ['label' => 'Cost per conversion', 'value' => PerformanceWindow::costPerConversion($window->days)],
            ],
            'findings' => $findings,
        ];
    }

    private function compare(PerformanceWindow $window): array
    {
        $before = $after = [];
        foreach ($window->days as $date => $day) {
            $previous = CarbonImmutable::parse($date)->subWeek()->toDateString();
            if (isset($window->prior[$previous])) {
                $before[] = $window->prior[$previous];
                $after[] = $day;
            }
        }
        if (! $before) {
            return [
                'severity' => 'info',
                'title' => 'No comparable weekdays',
                'detail' => 'None of the supplied dates has a matching day one week earlier.',
                'recommendation' => 'Include 14 consecutive daily totals to compare two full weeks.',
            ];
        }

        $spend = array_sum(array_column($after, 'spend'));
        $oldSpend = array_sum(array_column($before, 'spend'));
        $clicks = array_sum(array_column($after, 'clicks'));
        $oldClicks = array_sum(array_column($before, 'clicks'));
        $conversions = round(array_sum(array_column($after, 'conversions')), 2);
        $oldConversions = round(array_sum(array_column($before, 'conversions')), 2);
        $decline = $conversions < $oldConversions || ($spend > $oldSpend && $conversions === $oldConversions);

        return [
            'severity' => $decline ? 'warning' : 'info',
            'title' => 'Week over week on '.count($after).' of 7 matched weekdays',
            'detail' => 'Spend moved from '.PerformanceWindow::money($oldSpend).' to '.PerformanceWindow::money($spend)
                .", clicks from {$oldClicks} to {$clicks} and conversions from {$oldConversions} to {$conversions}.",
            'recommendation' => $decline
                ? ($clicks < $oldClicks ? 'Check which campaigns lost clicks and whether budgets or delivery changed.'
                    : 'Check the landing page, tracking and sales quality before adding more spend.')
                : 'Compare these outcomes with confirmed sales and check for delayed attribution before changing budgets.',
        ];
    }
}
