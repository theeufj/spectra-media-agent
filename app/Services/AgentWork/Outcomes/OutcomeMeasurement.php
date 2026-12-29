<?php

namespace App\Services\AgentWork\Outcomes;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\GoogleFunnel;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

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
        $reading = $label === null || $this->partial || Proposal::number($value) === null || ! $this->reliable($label, $row['key']) ? null : (string) $value;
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
            str_starts_with($label, 'Clarity ') => 'clarity',
            $this->item->period_start !== null => 'period',
            in_array($label, ['Open issues', 'Repeated IDs', 'Critical findings', 'Images missing alt'], true) => 'inspection',
            str_starts_with($label, 'GA4 '), str_starts_with($label, 'HubSpot ') => 'week',
            str_ends_with($label, ' attributed conversions') => 'account',
            // Uploaded exports and draft counts cannot independently establish results.
            default => null,
        };
    }

    /** Apply the same quality checks to the baseline and the later observation. */
    private function reliable(string $label, string $key): bool
    {
        if (str_starts_with($label, 'Clarity ')) {
            return ($this->item->input_coverage['clarity']['complete'] ?? true) === true;
        }
        if ($label === 'GA4 funnel completion') {
            return ! in_array('GA4 sampling', $this->titles, true) && $this->sameFunnel($key);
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

    /** A retained commitment must still refer to a measured step in this funnel. */
    private function sameFunnel(string $key): bool
    {
        $onboarding = ($this->metrics['GA4 funnel'] ?? null) === 'onboarding';
        $counts = PerformanceInvestigations::funnelCounts($this->metrics);
        $before = null;
        foreach ($counts as $step => $users) {
            if ($before !== null && $key === 'funnel_'.$step) {
                return $onboarding ? $before >= GoogleFunnel::MIN_ONBOARDING_USERS && $counts['report_viewed'] > 0 : $before > 0;
            }
            $before = $users;
        }

        return false;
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
            // A shared snapshot's rolling window ends at collection, even if a
            // later run uses it after the change has been live for three days.
            $threshold = $done->utc()->addHours(72);
            $coverage = $this->item->input_coverage['clarity'] ?? [];
            if (! array_key_exists('collected_at', $coverage)) {
                // Legacy reports used a 30-minute cache without a collection time.
                return $started->gte($threshold->addMinutes(30));
            }
            $finished = $this->item->getAttribute('finished_at');
            $stamp = $coverage['collected_at'];
            $collected = is_string($stamp) ? DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $stamp) : false;

            return $collected && ! DateTimeImmutable::getLastErrors() && $collected->getOffset() === 0
                && $threshold->lte($collected) && (! $finished || $finished->gte($collected));
        }

        return $started->setTimezone($this->hire->timezone)->subWeek()->toDateString() > $done->toDateString();
    }
}
