<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Validation\ValidationException;

/** Dates are the business's calendar dates. Only queue instants are UTC. */
final readonly class WorkPeriod
{
    private function __construct(
        public string $start,
        public string $end,
        public ?string $comparisonStart,
    ) {}

    public static function nextRun(AgentHire $hire, ?CarbonImmutable $from = null): CarbonImmutable
    {
        if ($hire->monitored() && $hire->recurrence === 'daily') {
            $next = ($from ?? CarbonImmutable::now())->setTimezone($hire->timezone)->addDay();
            while (! $next->isFuture()) {
                $next = $next->addDay();
            }

            return $next->utc();
        }
        if (! $hire->connected()) {
            return $hire->nextWeek($from);
        }

        $local = ($from ?? CarbonImmutable::now())->setTimezone($hire->timezone);
        $at = self::start($local, $hire->settings['period'])->setTime(8, 0);
        if ($at->lessThanOrEqualTo($local)) {
            $at = match ($hire->settings['period']) {
                'daily' => $at->addDay(),
                'weekly' => $at->addWeek(),
                'monthly' => $at->addMonth(),
                default => throw new \LogicException('Unknown agent period.'),
            };
        }

        return $at->utc();
    }

    public static function closed(AgentHire $hire, ?string $requested = null): self
    {
        $type = $hire->settings['period'];
        $today = CarbonImmutable::today($hire->timezone);
        $last = self::start($today, $type)->subDay();
        $end = $requested === null ? $last : CarbonImmutable::parse($requested, $hire->timezone);
        if ($end->greaterThan($last) || $end->year < 1 || ! self::start($end->addDay(), $type)->isSameDay($end->addDay())) {
            $day = match ($type) {
                'weekly' => 'Sunday',
                'monthly' => 'month end',
                'daily' => 'day',
                default => throw new \LogicException('Unknown agent period.'),
            };
            throw ValidationException::withMessages(['period_end' => "Choose a closed {$day} on or before {$last->toDateString()}."]);
        }

        $start = self::start($end, $type);

        return new self($start->toDateString(), $end->toDateString(),
            $type === 'daily' ? null : self::start($start->subDay(), $type)->toDateString());
    }

    private static function start(CarbonImmutable $date, string $period): CarbonImmutable
    {
        return match ($period) {
            'daily' => $date->startOfDay(),
            'weekly' => $date->startOfWeek(CarbonInterface::MONDAY),
            'monthly' => $date->startOfMonth(),
            default => throw new \LogicException('Unknown agent period.'),
        };
    }

    public function attributes(): array
    {
        return ['period_start' => $this->start, 'period_end' => $this->end, 'comparison_start' => $this->comparisonStart];
    }
}
