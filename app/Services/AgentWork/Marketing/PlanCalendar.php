<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\MarketingPlan;
use Carbon\CarbonImmutable;

/** Calendar dates belong to the business. Advance in local weeks, never 168 elapsed hours. */
final class PlanCalendar
{
    public function next(MarketingPlan $plan, CarbonImmutable $from): CarbonImmutable
    {
        $local = $from->setTimezone($plan->timezone);
        $slot = $local->startOfDay()->addDays(($plan->settings['weekday'] + 7 - $local->dayOfWeekIso) % 7);
        // A spring-forward slot normalises to the following hour just for that week.
        while ($slot->setTime($plan->settings['hour'], 0)->lte($from)
            || ($plan->last_slot && $slot->toDateString() <= $plan->last_slot)) {
            $slot = $slot->addWeek();
        }

        return $slot->setTime($plan->settings['hour'], 0)->utc();
    }

    /** On recovery, run the latest outstanding week once. Older windows cannot be reconstructed from rolling feeds. */
    public function slot(MarketingPlan $plan): CarbonImmutable
    {
        $next = $plan->next_at ?? $this->next($plan, CarbonImmutable::now());
        if ($next->isFuture()) {
            return $next->setTimezone($plan->timezone);
        }

        return $this->next($plan, CarbonImmutable::now())->setTimezone($plan->timezone)->subWeek()->setTime($plan->settings['hour'], 0);
    }

    public function calendar(MarketingPlan $plan, array $roles, ?array $signal): array
    {
        $first = $this->slot($plan);
        $until = $first->addMonthsNoOverflow($plan->settings['period'] === 'quarterly' ? 3 : 1);
        $weeks = [];
        for ($day = $first; $day->lt($until); $day = $day->addWeek()) {
            $weeks[] = $this->round($plan, $roles, $day, $first, $weeks ? null : $signal);
        }

        return $weeks;
    }

    private function round(MarketingPlan $plan, array $roles, CarbonImmutable $day, CarbonImmutable $first, ?array $signal): array
    {
        $settings = $plan->settings;
        $period = $settings['period'] === 'quarterly' ? $day->startOfQuarter() : $day->startOfMonth();
        $anchor = $plan->first_slot ? CarbonImmutable::parse($plan->first_slot, $plan->timezone) : $first;
        $week = (int) floor($period->max($anchor)->startOfDay()->diffInDays($day->startOfDay()) / 7);
        $upcoming = collect($settings['promotions'])->filter(fn ($p) => $p['date'] >= $day->toDateString()
            && $p['date'] < $day->addWeek()->toDateString())->sortBy('date');
        $leads = [
            'conversion' => ['conversion_manager', 'tag_manager', 'crm_lifecycle_manager'],
            'acquisition' => ['reporting_analyst', 'paid_media_manager'],
            'visibility' => ['seo_auditor', 'competitor_analyst', 'content_marketing_manager'],
            'creative' => ['ad_creative_producer', 'social_media_manager'],
        ];
        $rotation = array_keys(array_filter($leads, fn ($team) => array_intersect($roles, $team) !== []));
        // The objective can reorder existing teams. It cannot add an agent, permission or action.
        $preferred = (new InvestigationQuestion)->goal($settings['objective']);
        if (in_array($preferred, $rotation, true)) {
            $rotation = array_values(array_unique([$preferred, ...$rotation]));
        }
        $goal = $settings['goal'];
        if ($week === 0) {
            $goal = 'overview';
            $focus = 'Check the whole team and agree priorities for this period.';
            if ($signal) {
                $focus .= ' Recheck a declining result. '.$signal['reason'];
            }
        } elseif ($signal) {
            $goal = $signal['goal'];
            $focus = 'Recheck a declining result. '.$signal['reason'];
        } elseif ($upcoming->isNotEmpty()) {
            $goal = in_array('creative', $rotation, true) ? 'creative' : 'overview';
            $focus = 'Check campaign readiness before the promotion.';
        } else {
            if ($goal === 'overview' && $rotation) {
                $goal = $rotation[($week - 1) % count($rotation)];
            }
            $focus = match ($goal) {
                'conversion' => 'Trace drop-off from a visit to a confirmed enquiry.',
                'acquisition' => 'Compare acquisition costs and confirmed results across the available channels.',
                'visibility' => 'Check search demand and competitor offers for gaps.',
                'creative' => 'Prepare a message test using the approved creative brief.',
                default => 'Check progress against the objective.',
            };
        }
        $participants = array_values(array_intersect(InvestigationGoals::roles($goal), $roles));
        if ($goal !== 'overview' && count($participants) < count(InvestigationGoals::roles($goal)) && ! $signal) {
            $focus = implode(' ', array_map(InvestigationGoals::task(...), $participants));
        }
        if ($upcoming->isNotEmpty()) {
            $focus .= ' '.$upcoming->map(fn ($p) => $p['date'].' · '.$p['title'])->implode(' / ');
        }
        if ($settings['offer'] ?? null) {
            $focus .= ' Focus on '.$settings['offer'].'.';
        }

        return ['date' => $day->toDateString(), 'goal' => $goal, 'label' => InvestigationGoals::label($goal),
            'focus' => $focus, 'roles' => $participants];
    }
}
