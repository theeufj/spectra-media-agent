<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Analysis\ExportRows;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Analysis\WebsiteReconciliation;
use App\Services\AgentWork\ConnectedInputs;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\DirectAdAccess;
use App\Services\AgentWork\GoogleFunnel;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\ManagedAdRead;
use App\Services\AgentWork\Outcomes\Proposal;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/** Read only the approving agent's sources. Never return individual references, arbitrary labels or provider error bodies. */
final readonly class PerformanceFollowUp
{
    private const ACTIONS = ['conversion_manager' => 'reconcile', 'reporting_analyst' => 'report', 'paid_media_manager' => 'review'];

    public function __construct(private AgentTools $tools, private GoogleToolReader $google, private DirectAdAccess $direct, private ManagedAdRead $managed) {}

    public static function describe(string $role, string $key): ?string
    {
        return match ($role) {
            'conversion_manager' => match ($key) {
                'verify_key_event' => 'Recheck GA4 key events and the approved funnel against the report. No form submission or tag changes.',
                'missing_website_event', 'missing_website_confirmation' => 'Match provider records to website confirmations and isolate missing callbacks by row.',
                'website_only', 'unconfirmed_on_provider' => 'Separate unmatched website confirmations from provider records and flag unverified outcomes.',
                'duplicate_rows', 'extra_confirmations' => 'Group repeat confirmations by source and identify rows to exclude from duplicate counts.',
                default => null,
            },
            'reporting_analyst' => match ($key) {
                'traffic_without_lift', 'compare_traffic' => 'Compare GA4 sessions and key events by channel and device for the property and business landing page over two weeks.',
                'report_ad_coverage' => 'Recheck daily advertising totals and separate missing days from verified business results.',
                default => null,
            },
            'paid_media_manager' => match ($key) {
                'verify_delivery' => 'Check recent days with recorded spend or clicks for each approved account. No campaign or budget changes.',
                'budget_overrun' => 'Compare recorded spend with the approved daily target and identify peak dates. No campaign or budget changes.',
                'refresh_spend' => 'Check the assigned performance source for seven closed days and identify gaps before comparing spend.',
                'google_dates' => 'Recheck seven closed days of Google Ads totals and flag missing dates.',
                'microsoft_dates' => 'Recheck seven closed UTC days of Microsoft Advertising totals and flag missing dates.',
                default => null,
            },
            default => null,
        };
    }

    public function run(AgentHire $hire, AgentWorkItem $item, string $key, array $report): array
    {
        if (! self::describe($hire->role, $key) || self::ACTIONS[$hire->role] !== $item->action
            || $item->customer_id !== $hire->customer_id || $item->agent_hire_id !== $hire->id
            || $item->scope_version !== $hire->scope_version || $hire->status !== 'active') {
            throw new \InvalidArgumentException('This recommendation requires its original active assignment.');
        }
        $grants = [];
        if (! empty($hire->settings['invited'])) {
            $business = $hire->customer;
            if (! $business instanceof Customer || ! $this->tools->current($hire, $business, true)) {
                throw new WorkUnavailable('access_changed', 'The approved data sources changed. Review the latest report.');
            }
            $grants = $this->tools->forHire($hire, $business);
            if (array_map(fn ($grant) => $grant->id, $grants) != $hire->settings['tool_ids']) {
                throw new WorkUnavailable('access_changed', 'The assigned data sources have changed.');
            }
        }
        $metrics = array_map(Proposal::number(...), Proposal::metrics($report));

        return match ($key) {
            'verify_key_event', 'traffic_without_lift', 'compare_traffic' => $this->analytics($hire, $item, $key, $metrics, $grants['ga4'] ?? null),
            'verify_delivery', 'report_ad_coverage', 'budget_overrun', 'refresh_spend', 'google_dates', 'microsoft_dates' => $this->delivery($hire, $key, $metrics, $grants),
            default => $this->reconcile($hire, $item, $key, $grants['events'] ?? null),
        };
    }

    private function analytics(AgentHire $hire, AgentWorkItem $item, string $key, array $metrics, ?AgentToolGrant $grant): array
    {
        $evidence = [];
        if ($grant && $item->started_at && ($key === 'verify_key_event' || ($grant->credentials['insights'] ?? false) === true)) {
            $business = $hire->customer;
            if (! $business instanceof Customer) {
                throw new WorkUnavailable('access_changed', 'Check access to the business website.');
            }
            $check = app(WebsiteCheck::class)->inspect($business, $grant);
            if ($check && $check['status'] !== 'matched') {
                $warning = WebsiteCheck::warning('ga4', $check['status']);
                if ($check['status'] === 'mismatch') {
                    return $this->result($warning['detail'], [], $warning['recommendation'], true);
                }
                $evidence[] = $warning['detail'];
            }
        }
        if (isset($metrics['GA4 sessions'], $metrics['GA4 key events'])) {
            $evidence[] = "Original report recorded {$metrics['GA4 sessions']} sessions and {$metrics['GA4 key events']} key events.";
        }
        if (! $grant || ! $item->started_at) {
            return $this->result('The original Analytics period could not be rechecked.', $evidence, 'Check the assigned GA4 property and request a new report.', true);
        }

        // ToolReport uses the seven closed days before the run in the assignment timezone.
        $day = $item->getAttribute('started_at')->setTimezone($hire->timezone);
        $start = $day->subWeek()->toDateString();
        $end = $day->subDay()->toDateString();
        $evidence[] = "Rechecked {$start} to {$end}.";
        try {
            if ($key === 'verify_key_event') {
                $traffic = $this->google->ga4($grant, $start, $end);
                $evidence[] = "GA4 now returns {$traffic['sessions']} sessions and {$traffic['key_events']} key events.";
                $funnel = $grant->credentials['funnel'] ?? null;
                if (isset(GoogleFunnel::STEPS[$funnel]) && ($grant->credentials['insights'] ?? false) === true) {
                    $journey = $this->google->conversionReport($grant, $start, $end, $funnel);
                    $counts = Proposal::metrics($journey);
                    $steps = GoogleFunnel::STEPS[$funnel];
                    $final = $steps[array_key_last($steps)];
                    $evidence[] = $counts
                        ? 'Ordered funnel users by step — '.implode(', ', array_map(fn ($step) => $step.' '.$counts['GA4 active users at '.$step], $steps)).'.'
                        : 'GA4 did not return a complete funnel with entrants.';
                    if (($counts['GA4 active users at '.$final] ?? 0) > 0 && $traffic['key_events'] == 0) {
                        $evidence[] = "GA4 recorded users reaching {$final} but no key events. Check the event designation in this property.";
                    }
                } else {
                    $evidence[] = 'No approved ordered funnel was available.';
                }

                return $this->result('The aggregate check cannot confirm a single submission reached both GA4 and the business.',
                    $evidence, 'Trace one permitted test in Tag Assistant, GA4 DebugView and the inbox. Verify exactly one event after consent.', true);
            }

            if (($grant->credentials['insights'] ?? false) !== true) {
                return $this->result('The property is shared for totals only.', $evidence, 'Approve expanded Analytics insights to compare channels and devices.', true);
            }
            foreach (['Whole property', 'Configured landing page'] as $index => $label) {
                $rows = $this->google->trafficMix($grant, $start, $end, $index === 1);
                $current = array_filter($rows, fn ($row) => ($row['current']['sessions'] ?? 0) > 0);
                if (! $current) {
                    throw new WorkUnavailable('ga4_mix', 'No comparable session data.');
                }
                uasort($current, fn ($a, $b) => $b['current']['sessions'] <=> $a['current']['sessions']);
                foreach (array_slice($current, 0, 2, true) as $segment => $row) {
                    $week = $row['current'];
                    $prior = $row['previous'] ?? null;
                    $evidence[] = "{$label}, {$segment} — {$week['sessions']} sessions and {$week['events']} key events."
                        .($prior ? " Previous week had {$prior['sessions']} sessions and {$prior['events']} key events." : ' No previous row returned.');
                }
            }

            return $this->result('Ranked the busiest channel and device combinations by sessions. Landing page totals overlap the property totals.',
                $evidence, 'Trace the busiest segment through the conversion journey before attributing outcomes to a channel.');
        } catch (WorkUnavailable) {
            return $this->result('Some requested Analytics data was unavailable. Missing rows are inconclusive.', $evidence,
                'Check Analytics access, the reporting period, the configured website and applicable reporting thresholds.', true);
        }
    }

    private function reconcile(AgentHire $hire, AgentWorkItem $item, string $key, ?AgentToolGrant $grant): array
    {
        if ($hire->connected()) {
            $fresh = WebsiteReconciliation::build(app(ConnectedInputs::class)->read($hire, $item));
            $totals = $fresh['totals'];
            [$summary, $prefix, $next] = match ($key) {
                'missing_website_confirmation' => ["{$totals['missing_website']} confirmed sales had no matching website event.", 'Confirmed sales without', 'Keep the sales and check offline bookings and consent before changing callbacks.'],
                'unconfirmed_on_provider' => ["{$totals['website_only']} unmatched, {$totals['website_pending']} pending and {$totals['website_reversed']} reversed confirmations.", 'Website confirmations', 'Exclude unresolved and reversed confirmations from verified sales.'],
                'extra_confirmations' => ["{$totals['duplicates']} repeat confirmations were excluded from the match count.", 'Repeated website confirmations', 'Compare confirmation handler retries against the first successful event.'],
                default => throw new WorkUnavailable('source_changed', 'Review the current reconciliation.'),
            };
            $evidence = ["{$totals['matched']} confirmed sales matched. {$totals['referrals']} referral clicks were excluded."];
            foreach ($fresh['findings'] as $finding) {
                if (str_starts_with($finding['title'], $prefix) && preg_match('/^Check rows? ([0-9, ]+)/', $finding['detail'], $matches)) {
                    $evidence[] = $finding['title'].' — first affected rows '.trim($matches[1]).'.';
                }
            }

            return $this->result($summary, $evidence, $next);
        }

        $csv = ! empty($hire->settings['invited']) ? ($grant?->credentials['events_csv'] ?? null) : ($hire->settings['events_csv'] ?? null);
        if (! is_string($csv) || $csv === '') {
            return $this->result('No assigned event export was available.', [], 'Share anonymous provider and website references for the same dates.', true);
        }
        $references = ['provider' => [], 'website' => []];
        $extra = ['provider' => [], 'website' => []];
        foreach (ExportRows::read('events_csv', $csv, ['source', 'reference'], 5000) as $line => [$source, $reference]) {
            $source = strtolower($source);
            if (! isset($references[$source])) {
                throw new WorkUnavailable('invalid_source', 'Review the event export.');
            }
            if (isset($references[$source][$reference])) {
                $extra[$source][] = $line;
            } else {
                $references[$source][$reference] = $line;
            }
        }
        $provider = $references['provider'];
        $website = $references['website'];
        $matched = count(array_intersect_key($provider, $website));
        $evidence = ["Saved export only. {$matched} distinct references occur in both sources after excluding repeats."];
        $lines = static fn ($rows) => $rows ? ' First affected lines '.implode(', ', array_slice($rows, 0, 10)).'.' : '';
        if ($key === 'duplicate_rows') {
            foreach ($extra as $source => $rows) {
                $evidence[] = count($rows)." additional {$source} rows.".$lines($rows);
            }

            return $this->result('Separated repeated references by source and retained the first occurrence in each.', $evidence,
                'Check retries or confirmation page reloads before updating the original export.');
        }

        [$rows, $count, $source, $next] = match ($key) {
            'missing_website_event' => [array_diff_key($provider, $website), count($provider), 'provider', 'Check whether these rows came from offline bookings or missing callbacks.'],
            'website_only' => [array_diff_key($website, $provider), count($website), 'website', 'Check the provider for pending, reversed or late confirmations before counting these events.'],
            default => throw new WorkUnavailable('source_changed', 'Review the current reconciliation.'),
        };
        $evidence[] = 'Unmatched '.$source.' records.'.$lines($rows);

        return $this->result(count($rows)." of {$count} distinct {$source} references have no counterpart.", $evidence, $next);
    }

    private function spendSources(string $key, array $grants, bool $saved): array
    {
        $sources = array_intersect_key(['google_ads' => 'Google Ads', 'microsoft_ads' => 'Microsoft Advertising'], $grants);
        if (! $sources && $saved) {
            $sources = ['performance' => 'Saved daily export'];
        }

        // Match ToolReport's source selection. Never apply one target to two accounts or
        // substitute an upload for an inaccessible provider-specific investigation.
        return match ($key) {
            'google_dates' => array_intersect_key($sources, ['google_ads' => true]),
            'microsoft_dates' => array_intersect_key($sources, ['microsoft_ads' => true]),
            default => $sources,
        };
    }

    private function delivery(AgentHire $hire, string $key, array $metrics, array $grants): array
    {
        $evidence = [];
        $window = CarbonImmutable::today($hire->timezone)->subDay()->toDateString().':'.$hire->timezone;
        $saved = ! empty($hire->settings['invited']) ? ($grants['performance']->credentials['performance_csv'] ?? null) : ($hire->settings['performance_csv'] ?? null);
        $sources = $this->spendSources($key, $grants, is_string($saved) && filled($saved));
        $checkDates = in_array($key, ['refresh_spend', 'google_dates', 'microsoft_dates', 'budget_overrun'], true);
        if ($checkDates && count($sources) !== 1) {
            return $this->result('A single matching performance source is required.', [],
                'Check the original account and authorise a separate report for each currency and reporting period.', true);
        }
        $target = null;
        if ($key === 'budget_overrun') {
            $daily = ! empty($hire->settings['invited'])
                ? ($grants['budget']->credentials['daily_budget'] ?? null) : ($hire->settings['daily_budget'] ?? null);
            if ((! is_string($daily) && ! is_int($daily)) || ! preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', (string) $daily)
                || ($target = PerformanceWindow::cents((string) $daily)) < 1) {
                return $this->result('The approved daily target is missing or invalid.', [],
                    'Confirm a positive daily target in the account currency before comparing spend.', true);
            }
        }
        $incomplete = $unavailable = false;
        foreach ($sources as $tool => $name) {
            try {
                if ($tool === 'performance') {
                    $csv = $saved;
                } else {
                    $business = $hire->customer;
                    if (! $business instanceof Customer) {
                        throw new WorkUnavailable('access_changed', 'The business is no longer available.');
                    }
                    $grant = $grants[$tool];
                    $csv = isset($grant->credentials['direct'])
                        ? $this->direct->export($business, $hire, $grant, $window)
                        : $this->managed->export($business, $grant, $window);
                }
                // An empty export must never trigger PerformanceWindow's unrelated local snapshot fallback.
                if (! trim($csv)) {
                    throw new WorkUnavailable('unavailable', 'No usable ad totals.');
                }
                $context = clone $hire;
                $context->settings = ['performance_csv' => $csv, 'performance_source' => $tool];
                if ($checkDates && $tool === 'microsoft_ads') {
                    $context->timezone = 'UTC';
                }
                $days = PerformanceWindow::forHire($context);
                $active = count(array_filter($days->days, fn ($day) => $day['spend'] > 0 || $day['clicks'] > 0));
                $coverage = count($days->days);
                $incomplete = $incomplete || $days->warnings !== [];
                $evidence[] = "{$name}, {$days->period} — {$coverage} of 7 days reported, {$active} with spend or clicks."
                    .($days->warnings ? ' Partial or historical window.' : '');
                if ($checkDates) {
                    $today = CarbonImmutable::today($context->timezone);
                    $expected = array_map(fn ($i) => $today->subDays($i)->toDateString(), range(7, 1));
                    $missing = array_diff($expected, array_keys($days->days));
                    if ($missing) {
                        $incomplete = true;
                        $evidence[] = 'Missing closed dates in '.$context->timezone.' — '.implode(', ', $missing).'.';
                    } elseif (! $incomplete && $target !== null) {
                        return $this->overrun($days, $target, $evidence);
                    }
                }
            } catch (WorkUnavailable|ValidationException $e) {
                $incomplete = true;
                $code = $e instanceof WorkUnavailable ? $e->issueCode : null;
                $unavailable = $unavailable || ! in_array($code, [$tool.'_empty', 'microsoft_ads_empty_prior'], true);
                $evidence[] = $name.' — '.match ($code) {
                    $tool.'_empty' => 'No daily totals for the last 14 closed days. Spend remains unknown.',
                    'microsoft_ads_empty_prior' => 'An earlier window returned no daily totals. The latest dates are still processing.',
                    default => 'The report could not be verified. Check access and reporting dates.',
                };
            }
        }
        if (! $sources) {
            return $this->result('Ad delivery data is unavailable.', [], 'Connect an advertising account or share a daily performance export.', true);
        }
        if ($checkDates) {
            return $incomplete
                ? $this->result('Seven closed days could not be verified. Missing amounts were not counted as zero.', $evidence,
                    'Refresh the selected source and verify missing or unfinished dates before comparing spend.', true)
                : $this->result('All seven closed days have recorded totals.', $evidence, 'Compare these dates with the corresponding account statement.');
        }
        if ($key === 'report_ad_coverage') {
            foreach (['GA4 sessions', 'GA4 key events', 'HubSpot won deals', 'Confirmed sales'] as $label) {
                if (isset($metrics[$label])) {
                    $evidence[] = "Original report recorded {$metrics[$label]} for {$label}. No ad attribution was applied.";
                }
            }

            return $this->result('Separated advertising coverage by account from independent business results.', $evidence,
                $incomplete ? 'Leave missing days unreported until each provider confirms the dates.' : 'Compare verified days against the corresponding channel statement.', $unavailable);
        }

        return $this->result('Checked daily delivery signals. Campaign intent and eligibility require confirmation.', $evidence,
            'Confirm the intended campaign dates and account status. If delivery was expected, check eligibility, billing and impressions before changing bids.', true);
    }

    private function overrun(PerformanceWindow $window, int $target, array $evidence): array
    {
        $excess = [];
        $total = 0;
        foreach ($window->days as $date => $day) {
            $total += $day['spend'];
            if ($day['spend'] > $target) {
                $excess[$date] = $day['spend'] - $target;
            }
        }
        $plan = count($window->days) * $target;
        $evidence[] = 'Daily target '.PerformanceWindow::money($target).'. Recorded spend '.PerformanceWindow::money($total)
            .' against '.PerformanceWindow::money($plan).' planned in the source currency.';
        arsort($excess, SORT_NUMERIC);
        foreach ($excess as $date => $amount) {
            $evidence[] = $date.' — '.PerformanceWindow::money($target + $amount).' spent, '.PerformanceWindow::money($amount).' above the daily target.';
        }

        return $this->result($total > $plan
            ? 'Recorded spend exceeded the seven-day plan by '.PerformanceWindow::money($total - $plan).'.'
            : 'The latest seven closed days did not exceed the overall target.', $evidence,
            'Check campaign change history on the highest spending dates. The target is a comparison only. No budgets or campaigns changed.');
    }

    private function result(string $summary, array $evidence, string $next, bool $needsInput = false): array
    {
        return ['status' => $needsInput ? 'needs_input' : 'completed', 'summary' => $summary, 'evidence' => $evidence, 'next_step' => $next];
    }
}
