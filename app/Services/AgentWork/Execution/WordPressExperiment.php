<?php

namespace App\Services\AgentWork\Execution;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleFunnel;
use App\Services\AgentWork\Outcomes\ActionPlan;
use App\Services\AgentWork\Outcomes\PerformanceInvestigations;
use App\Services\AgentWork\Outcomes\Proposal;
use Carbon\CarbonImmutable;

/** Owner-only read of already measured, consented Conversion Manager aggregates. */
final readonly class WordPressExperiment
{
    public function __construct(private AgentTools $tools) {}

    public function compare(Customer $business, MarketingExecution $action): array
    {
        if (MarketingExecution::forCustomer($business)->where('marketing_destination_id', $action->marketing_destination_id)
            ->where('id', '>', $action->id)->whereIn('status', ['running', 'unconfirmed', 'succeeded'])->exists()) {
            return ['status' => 'superseded', 'message' => 'A later change may have altered this page. Check the page history before drawing conclusions.'];
        }

        $hire = $this->tools->invitedHires($business)->where('status', 'active')->where('role', 'conversion_manager')->first();
        $grant = $hire && $this->tools->current($hire, $business, true)
            ? ($this->tools->forHire($hire, $business, 'ga4')['ga4'] ?? null) : null;
        $funnel = $hire && $grant && GoogleFunnel::canReadOnboarding($hire, $grant)
            ? 'onboarding' : (($grant?->credentials['insights'] ?? false) === true ? ($grant->credentials['funnel'] ?? null) : null);
        if (! $hire || ! $grant || ! $funnel || ! isset(GoogleFunnel::STEPS[$funnel]) || ! $action->finished_at) {
            return ['status' => 'unavailable', 'message' => 'Enable a GA4 funnel for an active Conversion Manager before testing a page change.'];
        }
        $launch = $action->finished_at->setTimezone($hire->timezone)->startOfDay();
        $steps = GoogleFunnel::STEPS[$funnel];
        $before = $this->reading($business, $hire, $launch, $steps, true);
        if (! $before) {
            return ['status' => 'unavailable', 'message' => 'No comparable seven-day baseline. Run Conversion Manager with a matched, unsampled GA4 funnel before the next change.'];
        }
        $first = $launch->addDays(8);
        $last = $first->addDays(6);
        $after = $this->reading($business, $hire, $launch, $steps, false);
        $result = ['funnel' => implode(' → ', $steps), 'before' => $before, 'after' => $after];
        if (! $after) {
            return $result + ($last->endOfDay()->isPast()
                ? ['status' => 'unavailable', 'message' => 'No comparable follow-up report was recorded in the two weeks after publication.']
                : ['status' => 'pending', 'message' => "Run Conversion Manager from {$first->toDateString()} to {$last->toDateString()} ({$hire->timezone}) for a full week after publication. Only complete, matched and unsampled GA4 reports qualify."]);
        }

        $delta = round($after['rate'] - $before['rate'], 2);
        $advice = match (true) {
            min($before['entrants'], $after['entrants']) < GoogleFunnel::MIN_ONBOARDING_USERS => 'Too few entrants for a decision. Collect more data before repeating this test.',
            $delta < 0 => 'Check the link and traffic mix. If the decline persists, review removal of the section.',
            $delta > 0 => 'Confirm the improvement against actual enquiries or sales before expanding the change.',
            default => 'No measurable movement. Try a different link or offer in a separate test.',
        };

        return $result + ['status' => 'measured', 'delta' => $delta, 'message' => "Change in completion rate is {$delta} percentage points. {$advice}"];
    }

    /** Choose the closest full week on each side, allowing weekly schedules and excluding the launch day. */
    private function reading(Customer $business, AgentHire $hire, CarbonImmutable $launch, array $steps, bool $before): ?array
    {
        $first = $before ? $launch->subDays(6) : $launch->addDays(8);
        $reports = $hire->workItems()->forCustomer($business)->where('scope_version', $hire->scope_version)
            ->where('action', 'reconcile')->where('target', $business->website)->where('status', 'completed')
            ->whereBetween('started_at', [$first->utc(), $first->addDays(6)->endOfDay()->utc()])
            ->whereNotNull('finished_at')->where('finished_at', '<=', now())
            ->with(['events' => fn ($query) => $query->where('customer_id', $business->id)->where('event', 'completed')->latest('id')])
            ->orderBy('started_at', $before ? 'desc' : 'asc')->limit(20)->get();
        foreach ($reports as $item) {
            $window = $item->input_coverage['ga4'] ?? [];
            $day = $item->getAttribute('started_at')->setTimezone($hire->timezone);
            $report = $item->events->first()?->evidence;
            if (! $report || $item->needs_refresh || ($item->revision && ! $item->is_current)
                || ($window['website_status'] ?? null) !== 'matched' || ($window['complete'] ?? false) !== true
                || ($window['start'] ?? null) !== $day->subWeek()->toDateString() || ($window['end'] ?? null) !== $day->subDay()->toDateString()
                || ActionPlan::hasMissingImports($report) || in_array('GA4 sampling', array_column($report['findings'] ?? [], 'title'), true)) {
                continue;
            }
            $counts = PerformanceInvestigations::funnelCounts(Proposal::metrics($report));
            if (array_keys($counts) !== $steps || reset($counts) <= 0) {
                continue;
            }
            $entrants = (int) reset($counts);
            $completed = (int) end($counts);

            return ['start' => $window['start'], 'end' => $window['end'], 'entrants' => $entrants,
                'completed' => $completed, 'rate' => round(100 * $completed / $entrants, 2)];
        }

        return null;
    }
}
