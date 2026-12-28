<?php

namespace App\Services\AgentWork\Outcomes;

use App\Services\AgentWork\GoogleFunnel;

/** Only fixed labels and aggregate observations can enter a follow-up. */
final class PerformanceInvestigations
{
    private const AD_ACCOUNTS = ['Google Ads', 'Microsoft Advertising'];

    /** @return list<Proposal> */
    public function investigate(string $role, array $report, ?array $previous): array
    {
        $raw = Proposal::metrics($report);
        $now = array_map(Proposal::number(...), $raw);
        $last = array_map(Proposal::number(...), Proposal::metrics($previous ?? []));
        $titles = array_column($report['findings'] ?? [], 'title');
        $inactive = array_filter(self::AD_ACCOUNTS, fn ($name) => ($raw[$name.' activity'] ?? null) === 'No recorded activity');

        return match ($role) {
            'conversion_manager' => $this->conversions($now, $last, $titles, $raw),
            'reporting_analyst' => $this->reporting($now, $last, $titles, $inactive),
            'ad_creative_producer' => $this->creative($now, $last, $inactive),
            default => [],
        };
    }

    private function conversions(array $now, array $last, array $titles, array $raw): array
    {
        $actions = [];
        $onboarding = ($raw['GA4 funnel'] ?? null) === 'onboarding';
        $sessions = $now['GA4 sessions'] ?? 0;
        if (! $onboarding && $sessions > 0 && ($now['GA4 key events'] ?? null) === 0.0) {
            $evidence = "GA4 recorded {$sessions} sessions and zero key events.";
            if (isset($now['GTM tags'])) {
                $evidence .= " The live container lists {$now['GTM tags']} tags. Delivery is unverified.";
            }
            if (isset($now['HubSpot won deals'])) {
                $evidence .= " HubSpot separately recorded {$now['HubSpot won deals']} won deals.";
            }
            if (($last['GA4 key events'] ?? 0) > 0) {
                $evidence .= " The last report recorded {$last['GA4 key events']} key events.";
            }
            $actions[] = new Proposal(
                key: 'verify_key_event', title: 'Trace a conversion from submission to GA4',
                evidence: $evidence,
                action: 'Confirm the GA4 property and key event definition. Follow one test submission through consent, Tag Assistant and GA4 DebugView. Check the business received it and the event fired once.',
                impact: 'Distinguish a tracking gap from a possible loss of enquiries before changing the page.',
                confidence: 'high', priority: 1, metric: 'GA4 key events', direction: 'up',
            );
        }

        $counts = self::funnelCounts($raw);
        $drop = self::funnelDrop($counts);
        $friction = self::friction($now);
        if ($onboarding) {
            $actions[] = self::onboarding($counts, $drop, in_array('GA4 sampling', $titles, true));
        } elseif ($drop) {
            [$from, $to, $entrants, $loss] = $drop;
            $sampled = in_array('GA4 sampling', $titles, true);
            $actions[] = new Proposal(
                key: 'funnel_'.$to, title: "Check the step from {$from} to {$to}",
                evidence: ($sampled ? 'GA4 sampled this funnel. ' : '')."{$loss} of {$entrants} active users did not reach the next recorded step.".($friction ? ' '.$friction['evidence'] : ''),
                action: "Verify {$to} fires after {$from} in DebugView. ".($friction ? 'Review Clarity recordings for that step by device. ' : '').'Reproduce the journey on mobile and desktop, then test one change and compare completion.',
                impact: 'Focus on the largest observed loss. Missing events and consent can also explain a drop.',
                confidence: $sampled ? 'low' : 'medium', priority: 2, metric: 'GA4 funnel completion', direction: 'up', effort: 'high',
            );
        } elseif (in_array('GA4 funnel unavailable', $titles, true)) {
            $actions[] = new Proposal(
                key: 'restore_funnel', title: 'Verify the GA4 funnel sequence',
                evidence: 'GA4 did not provide a usable sequence of steps.',
                action: 'Check access and reporting thresholds, then replay the journey in DebugView and verify the configured events fire in order.',
                impact: 'Establish where measurement stops before inferring a drop-off.', confidence: 'high', priority: 2,
            );
        } elseif (($now['GA4 key events'] ?? 0) > 0 && in_array('More sessions without more GA4 key events', $titles, true)) {
            $actions[] = new Proposal(
                key: 'check_journey', title: 'Check where the additional traffic went',
                evidence: "GA4 recorded {$sessions} sessions and {$now['GA4 key events']} key events. Sessions rose week over week without more key events.",
                action: 'Compare journeys by landing page and device in the two weeks. Verify the event sequence and compare the share of entrants completing each step.',
                impact: 'Separate a change in traffic mix from friction in the journey. A user can trigger multiple key events.',
                confidence: 'medium', priority: 2,
            );
        }

        if (! $drop && $friction) {
            $actions[] = new Proposal(
                key: 'clarity_'.str_replace(' ', '_', $friction['name']), title: 'Locate friction on the conversion path',
                evidence: $friction['evidence'],
                action: 'Filter Clarity recordings to the affected behaviour and compare devices. Reproduce the issue before changing a control, then check the same session percentage.',
                impact: 'Find a repeatable problem before assigning it a cost in lost leads.',
                confidence: 'medium', priority: 2, metric: $friction['metric'], direction: 'down',
            );
        }

        foreach ([
            ['Missing website event', 'Missing website confirmation', 'Trace missing website confirmations', 'Separate offline bookings from web orders. Check callbacks and consent against confirmed records.'],
            ['Website only', 'Unconfirmed on provider', 'Check unconfirmed website events', 'Reconcile the same time window and remove pending or reversed sales from confirmed totals.'],
            ['Duplicate rows', 'Extra confirmations', 'Investigate repeated confirmations', 'Check retries and confirmation-page reloads. Verify one count per confirmed reference.'],
        ] as [$export, $feed, $title, $action]) {
            $label = isset($now[$feed]) ? $feed : $export;
            if (($now[$label] ?? 0) > 0) {
                $actions[] = new Proposal(
                    key: str_replace(' ', '_', strtolower($label)), title: $title,
                    evidence: "The reconciliation counted {$now[$label]} under “{$label}”.",
                    action: $action.' Compare a fresh reconciliation after corrections.',
                    impact: 'Make reported outcomes easier to reconcile with actual business records.',
                    confidence: 'high', priority: 2, metric: $label, direction: 'down',
                );
            }
        }

        return $actions;
    }

    private static function onboarding(array $counts, ?array $drop, bool $sampled): Proposal
    {
        $sampling = $sampled ? 'GA4 sampled this funnel. ' : '';
        if ($drop) {
            [, $to, $entrants, $loss] = $drop;
            $small = $entrants < GoogleFunnel::MIN_ONBOARDING_USERS;
            $rate = number_format(100 * $loss / $entrants, 1);

            return new Proposal(
                key: 'funnel_'.$to, title: 'Check the gap between '.GoogleFunnel::onboardingTransition($to),
                evidence: $sampling."GA4 did not record the next step for {$loss} of {$entrants} active users ({$rate}%)."
                    .($small ? ' This step has very few observations.' : ''),
                action: GoogleFunnel::checkFor($to),
                impact: 'Check the largest observed gap before changing onboarding. Consent or timing can explain missing events. User counts cannot establish how many businesses stopped.',
                confidence: $sampled || $small || ! $counts['report_viewed'] ? 'low' : 'medium',
                priority: 2, metric: 'GA4 funnel completion', direction: 'up',
            );
        }

        $users = $counts['invitation_accepted'] ?? 0;
        if ($users > 0) {
            return new Proposal(
                key: 'monitor_onboarding', title: 'Check onboarding again with more journeys',
                evidence: $sampling.($users === 1.0
                    ? 'GA4 recorded one active user accepting an invitation and completing all four steps.'
                    : "GA4 recorded all four steps for all {$users} active users who accepted an invitation."),
                action: 'Check for test activity and review the next complete week before changing onboarding.',
                impact: 'Avoid drawing conclusions about businesses from a limited set of consenting users.',
                confidence: $sampled || $users < GoogleFunnel::MIN_ONBOARDING_USERS ? 'low' : 'medium', priority: 3, effort: 'low',
            );
        }

        return new Proposal(
            key: 'verify_onboarding', title: 'Verify onboarding measurement',
            evidence: 'GA4 did not return a usable onboarding sequence. A drop-off cannot be estimated.',
            action: 'Verify analytics consent and check the four events in order in GA4 DebugView. Allow time for processing and check reporting dates and privacy thresholds.',
            impact: 'Distinguish missing tracking from a delay in completing onboarding.',
            confidence: 'low', priority: 2,
        );
    }

    /** @return array<string, float> Complete closed sequence, in event order, for actions and later outcome checks. */
    public static function funnelCounts(array $metrics): array
    {
        if (Proposal::number($metrics['GA4 funnel completion'] ?? null) === null) {
            return [];
        }
        $onboarding = ($metrics['GA4 funnel'] ?? null) === 'onboarding';
        foreach (GoogleFunnel::STEPS as $name => $steps) {
            if (($name === 'onboarding') !== $onboarding) {
                continue;
            }
            $counts = [];
            foreach ($steps as $step) {
                $users = Proposal::number($metrics["GA4 active users at {$step}"] ?? null);
                if ($users === null || ($counts && $users > end($counts))) {
                    continue 2;
                }
                $counts[$step] = $users;
            }

            return $counts;
        }

        return [];
    }

    private static function funnelDrop(array $counts): ?array
    {
        $index = GoogleFunnel::largestDrop($counts);
        if ($index === null) {
            return null;
        }
        $events = array_keys($counts);
        $from = $events[$index - 1];
        $to = $events[$index];

        return [$from, $to, $counts[$from], $counts[$from] - $counts[$to]];
    }

    private static function friction(array $now): ?array
    {
        if (empty($now['Clarity sessions (72h)'])) {
            return null;
        }

        $largest = 0;
        $signal = null;
        foreach (['dead clicks', 'rage clicks', 'quick backs', 'excessive scrolling', 'script errors', 'error clicks'] as $name) {
            $metric = "Clarity sessions with {$name} (72h)";
            $rate = $now[$metric] ?? null;
            if ($rate > $largest && $rate <= 100) {
                $largest = $rate;
                $evidence = "Clarity saw {$name} in {$rate}% of sessions site-wide over 72 hours. The effect on conversions is unknown.";
                $signal = compact('name', 'metric', 'evidence');
            }
        }

        return $signal;
    }

    private function reporting(array $now, array $last, array $titles, array $inactive): array
    {
        $actions = [];
        if ($inactive) {
            $actions[] = new Proposal(
                key: 'report_ad_coverage', title: 'Separate missing ad totals from business performance',
                evidence: implode(' and ', $inactive).' returned no recorded activity.',
                action: 'Confirm the reporting accounts and dates. Label absent channels separately and reconcile any other channel with its own statement before sharing totals.',
                impact: 'Avoid presenting missing account totals as zero spend or attributing other traffic to those accounts.',
                confidence: 'high', priority: 2, effort: 'low',
            );
        }

        $sessions = $now['GA4 sessions'] ?? null;
        $events = $now['GA4 key events'] ?? null;
        $won = $now['HubSpot won deals'] ?? null;
        if ($sessions !== null && $events !== null) {
            $flat = in_array('More sessions without more GA4 key events', $titles, true);
            $gap = $sessions > 0 && ($events === 0.0 || $flat);
            $evidence = "GA4 recorded {$sessions} sessions and {$events} key events.";
            if ($flat) {
                $evidence .= ' Sessions rose week over week without a rise in key events.';
            } elseif (isset($last['GA4 sessions'], $last['GA4 key events'])) {
                $evidence .= " The last report showed {$last['GA4 sessions']} sessions and {$last['GA4 key events']} key events.";
            }
            $actions[] = new Proposal(
                key: $gap ? 'traffic_without_lift' : 'compare_traffic', title: $gap ? 'Explain the gap between traffic and outcomes' : 'Check which channels produced outcomes',
                evidence: $evidence.($won !== null ? " HubSpot separately recorded {$won} won deals." : ''),
                action: 'Compare source, device and landing page against the previous full week. Verify event definitions and reconcile confirmed outcomes by close date before crediting a channel.',
                impact: 'Tell the owner whether traffic mix, measurement or confirmed demand warrants a closer look.',
                confidence: 'medium', priority: $gap ? 1 : 3, metric: 'GA4 key events', direction: 'up',
            );
        }

        if ($won !== null && ($sessions === null || $events === null)) {
            $actions[] = new Proposal(
                key: 'check_won_deals', title: 'Confirm which deals closed in the reporting period',
                evidence: "HubSpot recorded {$won} won deals.",
                action: 'Check the close dates and deal stages against the sales ledger before comparing the total with the previous full week.',
                impact: 'Keep delayed closes separate from new enquiries.', confidence: 'high', priority: 2,
                metric: 'HubSpot won deals', direction: 'up',
            );
        }

        if (isset($now['Confirmed sales'])) {
            $sales = $now['Confirmed sales'];
            $prior = $last['Confirmed sales'] ?? null;
            $actions[] = new Proposal(
                key: 'sales_reconciliation', title: 'Verify confirmed sales and reversals',
                evidence: "The provider confirmed {$sales} sales.".($prior !== null ? " The previous report showed {$prior}." : ''),
                action: 'Check period lengths, late confirmations, refunds and cancellations. Keep platform attribution separate from confirmed sales in the owner update.',
                impact: 'Identify corrections before explaining a change in demand.',
                confidence: 'high', priority: $prior !== null && $sales < $prior ? 1 : 2, metric: 'Confirmed sales', direction: 'up',
            );
        }

        $warnings = ['Incomplete week', 'Today is still in progress', 'Latest figures are historical'];
        $incomplete = array_filter(self::AD_ACCOUNTS, static fn ($name) => array_any(
            $warnings, static fn ($warning) => in_array($name.' · '.$warning, $titles, true)
        ));
        $incompleteReport = array_intersect($titles, $warnings);
        if ($incompleteReport || $incomplete) {
            $actions[] = new Proposal(
                key: 'refresh_ad_period', title: 'Complete the ad reporting period',
                evidence: ($incomplete ? implode(' and ', $incomplete).' figures' : 'The account figures').' do not cover the latest seven complete days.',
                action: 'Refresh the daily totals in the business time zone. Include zero rows only for confirmed days without delivery.',
                impact: 'Prevent partial or historical results from distorting weekly comparisons.', confidence: 'high', priority: 1, effort: 'low',
            );

            if ($incompleteReport) {
                return $actions;
            }
        }

        $figures = [];
        if (isset($now['Conversions'])) {
            $figures[] = "The performance report recorded {$now['Conversions']} conversions";
        }
        foreach (array_diff(self::AD_ACCOUNTS, $incomplete) as $name) {
            $count = $now[$name.' attributed conversions'] ?? null;
            if ($count !== null) {
                $figures[] = "{$name} recorded {$count} conversions";
            }
        }
        if ($figures) {
            $actions[] = new Proposal(
                key: 'attribute_outcomes', title: 'Reconcile ad claims with confirmed outcomes',
                evidence: implode('. ', $figures).'.',
                action: 'Align dates and attribution windows. Match confirmed sales or leads to each account and flag overlapping claims before reporting a total.',
                impact: 'Avoid counting the same outcome twice.', confidence: 'medium', priority: 2,
            );
        }

        return $actions;
    }

    private function creative(array $now, array $last, array $inactive): array
    {
        if (($now['Headlines'] ?? 0) < 2 || empty($now['Descriptions'])) {
            return [];
        }
        $evidence = "This draft contains {$now['Headlines']} headlines and {$now['Descriptions']} descriptions.";
        if ($inactive) {
            $evidence .= ' '.implode(' and ', $inactive).' returned no recorded activity.';
        }
        $test = ($now['Clarity sessions with quick backs (72h)'] ?? 0) > 0
            ? 'Clarity recorded quick backs site-wide. Test a headline that mirrors the landing page promise.'
            : 'Test a benefit-led headline against one that names the next action.';
        $review = isset($last['Headlines']) ? 'Compare with the previous draft and recheck any changed promises. ' : '';

        return [
            new Proposal(
                key: 'review_draft', title: 'Verify the offer before approving copy',
                evidence: $evidence,
                action: $review.'Check claims, prices and conditions against the approved brief and destination page. Confirm the call to action works on mobile and record the approved version.',
                impact: 'Prevent unsupported promises and mismatched landing pages.', confidence: 'high', priority: 1, effort: 'low',
            ),
            new Proposal(
                key: 'test_headlines', title: 'Plan a controlled headline test',
                evidence: 'The draft has multiple options. Account totals cannot identify a winning headline.',
                action: $test.' After separate launch approval, hold the audience, offer and page constant. Compare confirmed outcomes per click by variant over the same dates.',
                impact: 'Choose the next draft using verified results. Record an inconclusive result if the sample is too small.',
                confidence: 'medium', priority: 3, effort: 'high',
            ),
        ];
    }
}
