<?php

namespace App\Services\AgentWork\Outcomes;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use Carbon\CarbonImmutable;

/** Evaluate the same measure only when its entire window followed the recorded change. */
final readonly class OutcomeMeasurement
{
    private array $titles;

    public function __construct(
        private AgentHire $hire,
        private AgentWorkItem $item,
        private array $metrics,
        array $report,
        private bool $partial,
    ) {
        $this->titles = array_column($report['findings'] ?? [], 'title');
    }

    public function update(array &$row): void
    {
        $label = $row['metric'];
        $value = $this->metrics[$label ?? ''] ?? null;
        $reading = $label === null || $this->partial || Proposal::number($value) === null || ! $this->reliable($label) ? null : (string) $value;
        $row['latest_reading'] = $reading;
        $window = $this->window($label);
        $row['manual'] = $window === null;
        if (in_array($row['status'], ['proposed', 'approved'], true)) {
            $row['current'] = $reading;

            return;
        }
        if ($row['status'] !== 'implemented') {
            return;
        }

        $row['current'] = null;
        $row['outcome'] = 'awaiting_data';
        $baseline = Proposal::number($row['baseline']);
        $row['manual'] = $row['manual'] || $baseline === null;
        if ($row['manual'] || $reading === null || ! $row['direction']
            || str_ends_with($reading, '%') !== str_ends_with($row['baseline'], '%')
            || ! $this->comparable($row, $window)) {
            return;
        }
        $row['current'] = $reading;
        $movement = (Proposal::number($reading) <=> $baseline) * ($row['direction'] === 'up' ? 1 : -1);
        $row['outcome'] = match ($movement) {
            1 => 'improved', -1 => 'worsened', default => 'unchanged',
        };
    }

    private function window(?string $label): ?string
    {
        return match (true) {
            ! $label => null,
            $this->item->period_start !== null => 'period',
            in_array($label, ['Open issues', 'Repeated IDs', 'Critical findings', 'Images missing alt'], true) => 'inspection',
            str_starts_with($label, 'Clarity ') => 'clarity',
            str_starts_with($label, 'GA4 '), str_starts_with($label, 'HubSpot ') => 'week',
            str_ends_with($label, ' attributed conversions') => 'account',
            // Uploaded exports and draft counts cannot independently establish results.
            default => null,
        };
    }

    /** Apply the same quality checks to the baseline and the later observation. */
    private function reliable(string $label): bool
    {
        if ($label === 'GA4 funnel completion') {
            return ! in_array('GA4 sampling', $this->titles, true);
        }
        if ($label === 'Open issues') {
            return preg_match('/^(\d+) of (\d+)$/D', $this->metrics['Pages assessed'] ?? '', $pages)
                && $pages[1] === $pages[2] && $pages[1] !== '0';
        }
        if (str_ends_with($label, ' attributed conversions')) {
            $provider = str_replace(' attributed conversions', '', $label);
            foreach (['Incomplete week', 'Today is still in progress', 'Latest figures are historical'] as $warning) {
                if (in_array($provider.' · '.$warning, $this->titles, true)) {
                    return false;
                }
            }
            $day = $this->item->getAttribute('started_at')?->setTimezone($this->hire->timezone);

            return $day && ($this->metrics[$provider.' period'] ?? null) === $day->subWeek()->toDateString().' to '.$day->subDay()->toDateString();
        }

        return true;
    }

    private function comparable(array $row, string $window): bool
    {
        $started = $this->item->getAttribute('started_at');
        $done = CarbonImmutable::parse($row['implemented_at'])->setTimezone($this->hire->timezone);
        if (! $started || $started->lte($done)) {
            return false;
        }

        if ($window === 'inspection') {
            return true;
        }
        if ($window === 'period') {
            return $this->item->period_start > $done->toDateString();
        }
        if ($window === 'clarity') {
            // Allow for the existing 30-minute shared export cache.
            return $started->gte($done->addHours(72)->addMinutes(30));
        }

        return $started->setTimezone($this->hire->timezone)->subWeek()->toDateString() > $done->toDateString();
    }
}
