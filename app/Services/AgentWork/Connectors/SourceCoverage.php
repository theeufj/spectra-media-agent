<?php

namespace App\Services\AgentWork\Connectors;

use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\AgentToolGrant;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use Carbon\CarbonImmutable;

/** Only dates, counts and fixed labels. Never copy provider rows or credentials to the portal. */
final class SourceCoverage
{
    public static function snapshot(string $tool, CarbonImmutable $today): array
    {
        $day = $today->toDateString();
        $window = ['start' => $today->subWeek()->toDateString(), 'end' => $today->subDay()->toDateString()];

        return match ($tool) {
            'gtm' => ['label' => 'Published container version', 'snapshot' => true],
            'clarity' => ['label' => 'Rolling 72 hours at collection, may be cached', 'snapshot' => true],
            'ga4', 'search_console', 'hubspot' => $window + ['label' => 'Aggregate reporting window'],
            default => ['label' => 'Snapshot on '.$day, 'snapshot' => true],
        };
    }

    /** Compare actual returned dates with the expected seven closed dates, even on a cache hit. */
    public static function advertising(string $tool, CarbonImmutable $today, ?string $csv, bool $prior = false): array
    {
        $basis = match ($tool) {
            'microsoft_ads' => 'UTC',
            'performance' => 'uploaded dates',
            default => 'ad account dates',
        };
        $end = $today->subDay();
        $dates = $csv === null ? [] : PerformanceWindow::dates($csv);
        $missing = [];
        for ($i = 7; $i > 0; $i--) {
            $day = $today->subDays($i)->toDateString();
            if (($csv !== null && ! in_array($day, $dates, true)) || ($prior && $i === 1)) {
                $missing[] = $day;
            }
        }
        $label = $csv === null ? "No activity reported ($basis)" : "Daily totals ($basis)";
        // PerformanceWindow ends on the last row supplied, even when that is an open or earlier day.
        $actualEnd = $dates ? CarbonImmutable::parse(end($dates), $today->timezone) : ($prior ? $end->subDay() : $end);
        if ($dates) {
            $label .= ' · Latest row '.$actualEnd->toDateString();
        }

        return [
            'label' => $label, 'start' => $actualEnd->subDays(6)->toDateString(), 'end' => $actualEnd->toDateString(),
            'missing' => $missing, 'openDay' => $actualEnd->gte($today), 'expectedEnd' => $end->toDateString(),
        ];
    }

    /** Names are for the owner and their operator only. Never persist them in the coverage snapshot. */
    public static function selection(AgentToolGrant $grant): array
    {
        $rows = AgentSource::forCustomer($grant->customer_id)->whereIn('uuid', $grant->credentials['source_uuids'] ?? [])
            ->whereNull('revoked_at')->orderBy('id')->get(['name', 'currency']);

        return ['label' => $rows->pluck('name')->join(', '), 'currency' => $rows->pluck('currency')->unique()->count() === 1
            ? $rows->first()->currency : null];
    }

    /** Multiple revisions of the same feed day count once, never as additional days. */
    public static function feeds(AgentToolGrant $grant, CarbonImmutable $today): array
    {
        $uuids = $grant->credentials['source_uuids'] ?? [];
        $start = $today->subWeek()->toDateString();
        $end = $today->subDay()->toDateString();
        $sources = AgentSource::forCustomer($grant->customer_id)->whereIn('uuid', $uuids)->whereNull('revoked_at')
            ->orderBy('id')->get(['id', 'currency']);
        $counts = AgentSourceDay::forCustomer($grant->customer_id)->whereIn('agent_source_id', $sources->modelKeys())
            ->whereBetween('day', [$start, $end])->selectRaw('day, count(distinct agent_source_id) as supplied')
            ->groupBy('day')->toBase()->pluck('supplied', 'day');
        $missing = [];
        for ($i = 7; $i > 0; $i--) {
            $day = $today->subDays($i)->toDateString();
            if (! $uuids || $counts->get($day, 0) < count($uuids)) {
                $missing[] = $day;
            }
        }

        return ['label' => 'All selected feeds', 'start' => $start, 'end' => $end, 'missing' => $missing,
            'currency' => $sources->pluck('currency')->unique()->count() === 1 ? $sources->first()->currency : null];
    }
}
