<?php

namespace App\Services\AgentWork\Marketing;

use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Outcomes\Proposal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/** Combine current observations, never raw customer notes or provider prose. */
final class InvestigationBrief
{
    private const PRIORITY_FIELDS = [
        'title', 'action', 'evidence', 'impact', 'confidence', 'priority', 'effort',
        'status', 'due_at', 'outcome', 'focused', 'follow_up',
    ];

    public function compose(string $goal, array $reports, array $tasks, bool $showReadings = false): array
    {
        $current = $groups = $missing = $warnings = [];
        $roles = InvestigationGoals::roles($goal);
        foreach ($tasks as $task) {
            $role = $task['role'];
            if (! in_array($role, $roles, true)) {
                continue;
            }
            $report = $reports[$role] ?? null;
            foreach ($task['website_warnings'] ?? [] as $tool => $status) {
                $warnings[$tool][$status][] = $role;
            }
            if ($task['status'] !== 'completed' || ! $report) {
                $missing[] = $role;

                continue;
            }

            $current[$role] = $report;
            $report['website_warnings'] = $task['website_warnings'] ?? [];
            $groups[$this->window($role, $report)][$role] = $report;
        }

        $findings = [];
        foreach ($warnings as $tool => $byStatus) {
            foreach ($byStatus as $status => $affected) {
                $warning = WebsiteCheck::warning($tool, $status);
                $findings[] = $this->finding($warning['title'], $warning['detail'].' '.$warning['recommendation'], $affected);
            }
        }
        foreach ($groups as $group) {
            if (count($group) > 1) {
                array_push($findings, ...$this->compare($goal, $group));
            }
        }
        if (count($groups) > 1) {
            $findings[] = $this->finding('Check the scope of each report',
                'Pages, reporting periods or observation dates differ. Compare only matching checks before drawing conclusions.', array_keys($current));
        }
        if ($missing) {
            $findings[] = $this->finding('Evidence is still missing',
                'Review the outstanding assignments. An unavailable result cannot establish zero activity.', $missing);
        }

        $priorities = $this->priorities($current, $showReadings);
        $count = count($current);
        $summary = $count.' of '.($count + count($missing)).' specialist reports available.'.match (true) {
            ! $count => ' There is no current evidence to assess yet.',
            $count === 1 => ' A second report is needed to compare evidence.',
            count($groups) === 1 && ! $findings => ' No joint finding emerged from these checks.',
            default => '',
        };
        if ($warnings) {
            $summary .= ' Check the connected websites before comparing results.';
        } elseif ($priorities) {
            $summary .= ' Start with “'.$priorities[0]['title'].'”.';
        }

        return ['summary' => $summary, 'findings' => $findings, 'priorities' => $priorities];
    }

    /** A rival comparison targets "business URL vs rival URL". Compare only the business page. */
    private function window(string $role, array $report): string
    {
        $target = $report['target'] ?? '';
        if ($role === 'competitor_analyst') {
            $target = explode(' vs ', $target, 2)[0];
        }
        $zone = $report['timezone'] ?? null;
        $started = $report['started_at'] ?? $report['finished_at'] ?? null;
        if (! $zone || ! $target || ! $started || isset($report['period_start']) !== isset($report['period_end'])) {
            return $role;
        }

        // ToolReport reads the seven closed days preceding the local run date.
        // Fixed periods stay distinct from rolling reads, even on the same day.
        $period = isset($report['period_start'], $report['period_end'])
            ? [$report['period_start'], $report['period_end']]
            : [CarbonImmutable::parse($started)->setTimezone($zone)->toDateString()];

        return json_encode([$target, $zone, $period], JSON_THROW_ON_ERROR);
    }

    private function compare(string $goal, array $reports): array
    {
        $values = array_map(Proposal::metrics(...), $reports);
        $checks = array_map(static fn ($r) => array_column($r['findings'] ?? [], 'severity', 'title'), $reports);
        $traffic = [];
        foreach ($values as $role => $metrics) {
            $sessions = $this->count($metrics['GA4 sessions'] ?? null);
            $events = $this->count($metrics['GA4 key events'] ?? null);
            if ($sessions !== null && $events !== null) {
                $traffic[$role] = [$sessions, $events];
            }
        }
        $reference = reset($traffic);
        $conflict = array_any($traffic, static fn ($pair) => $pair !== $reference);
        // Trends within the same GA4 property are still informative. Only attribute
        // those readings to a specific website when the configuration agrees.
        $siteTraffic = ! array_any($reports, static fn ($r) => isset($r['website_warnings']['ga4']));
        $siteSearch = ! array_any($reports, static fn ($r) => isset($r['website_warnings']['search_console']));
        $analytics = $conflict || ! $siteTraffic ? [] : $traffic;
        $tracking = $conflict
            ? $this->finding('Reconcile the GA4 reports',
                'Session or key event totals differ. Verify the property, filters and refresh time before treating a change as a trend.', array_keys($traffic))
            : $this->measurement($traffic, $values, $checks, $siteTraffic);
        $ads = $this->advertising($analytics, $values, $checks);
        $message = $this->positioning($values, $checks);
        $search = $siteSearch ? $this->visibility($analytics, $values, $checks) : null;

        $followUp = $editorial = null;
        $unplanned = $this->count($values['crm_lifecycle_manager']['Deals without a next activity'] ?? null);
        $enquiries = $this->count($values['conversion_manager']['Enquiries'] ?? null);
        if ($unplanned > 0 && $enquiries > 0) {
            $followUp = $this->finding('Check follow-up before increasing lead volume',
                "The website recorded {$enquiries} enquiries in this window. HubSpot currently has {$unplanned} open deals without a next activity. These groups may differ. Check the handoff and deal owners before attributing a loss to advertising.",
                ['conversion_manager', 'crm_lifecycle_manager']);
        }
        if (($values['content_marketing_manager']['Contact path detected'] ?? null) === 'No'
            && $this->count($values['social_media_manager']['Channels with open days'] ?? null) > 0) {
            $editorial = $this->finding('Verify the destination before filling calendar gaps',
                'The site check did not detect a contact path. Test the destination and decide how to measure enquiries before scheduling a draft.',
                ['social_media_manager', 'content_marketing_manager']);
        }

        return array_values(array_filter(match ($goal) {
            'creative' => [$editorial, $message, $tracking, $ads],
            'visibility' => [$search, $message, $tracking],
            'acquisition' => [$ads, $tracking, $followUp, $search],
            default => [$tracking, $followUp, $ads, $editorial, $message, $search],
        }));
    }

    private function count(mixed $value): ?float
    {
        if (is_string($value) && (str_contains($value, '%') || str_contains($value, '/'))) {
            return null;
        }

        return Proposal::number($value);
    }

    private function measurement(array $traffic, array $values, array $checks, bool $siteTraffic): ?array
    {
        $conversion = $values['conversion_manager'] ?? [];
        $tags = $values['tag_manager'] ?? [];
        $repeat = $this->count($tags['Repeated IDs'] ?? null);
        $duplicates = $this->count($conversion['Duplicate rows'] ?? $conversion['Extra confirmations'] ?? null);
        if ($repeat > 0 && $duplicates > 0) {
            return $this->finding('Trace one confirmation end to end',
                'The tag inspection found repeated IDs and the reconciliation found extra confirmations. Check reloads and provider retries before removing a tag. These signals may have separate causes.',
                ['tag_manager', 'conversion_manager']);
        }

        if (! $traffic) {
            return null;
        }
        [$sessions, $events] = reset($traffic);
        $completion = Proposal::number($conversion['GA4 funnel completion'] ?? null);
        // An accepted invitation starts this journey. Site traffic and won deals are not its denominator.
        $missingTag = isset($checks['tag_manager']['Tag script not found']) || $this->count($tags['Tag IDs'] ?? null) === 0.0;
        if (($conversion['GA4 funnel'] ?? null) === 'onboarding') {
            if ($siteTraffic && $missingTag && $sessions && $events === 0.0 && $completion === null
                && isset($traffic['conversion_manager'], $checks['conversion_manager']['GA4 funnel unavailable'])) {
                return $this->finding('Verify onboarding measurement with consent',
                    "GA4 recorded {$sessions} sessions and no key events. The page check found no tag, which can be expected before consent. Trace an opted-in journey from invitation acceptance to report view before estimating a drop-off.",
                    ['conversion_manager', 'tag_manager']);
            }

            return null;
        }
        if ($events > 0 && isset($traffic['reporting_analyst'], $checks['reporting_analyst']['More sessions without more GA4 key events'])
            && $completion !== null && $completion < 100) {
            $sample = isset($checks['conversion_manager']['GA4 sampling']) ? 'This funnel was sampled. ' : '';

            return $this->finding('Check the journey taken by the extra traffic',
                "Sessions increased without a rise in key events. {$sample}The ordered funnel shows {$completion}% completion. Compare step completion by source and device. Validate events before changing the page.",
                ['reporting_analyst', 'conversion_manager']);
        }
        if (! $siteTraffic || ! $sessions || $events !== 0.0) {
            return null;
        }

        $roles = array_keys($traffic);
        $detail = "GA4 recorded {$sessions} sessions and no key events.";
        if ($missingTag) {
            $detail .= ' The page source shows no matching tag. Consent or delayed loading may explain this.';
            $roles[] = 'tag_manager';
        }
        foreach ($values as $role => $metrics) {
            if ($this->count($metrics['HubSpot won deals'] ?? null) > 0) {
                $detail .= ' HubSpot recorded won deals. Check their close dates and acquisition source separately.';
                $roles[] = $role;
                break;
            }
        }
        // Copies of one GA4 reading do not corroborate one another.
        if (count($roles) === count($traffic) || count(array_unique($roles)) < 2) {
            return null;
        }

        return $this->finding('Verify conversion tracking before changing spend',
            $detail.' Trace a permitted test submission to GA4 and the business inbox before inferring lost sales.', $roles);
    }

    private function advertising(array $traffic, array $values, array $checks): ?array
    {
        $paid = $values['paid_media_manager'] ?? null;
        if (! $paid) {
            return null;
        }
        $unavailable = [];
        $roles = ['paid_media_manager'];
        $warnings = ['Incomplete week', 'Today is still in progress', 'Latest figures are historical'];
        $issues = array_keys($checks['paid_media_manager'] + ($checks['reporting_analyst'] ?? []));
        $partial = (bool) array_intersect($issues, $warnings);
        $attributed = isset($paid['Conversions']);
        foreach (['Google Ads', 'Microsoft Advertising'] as $provider) {
            $inactive = $activity = $periods = [];
            foreach ($values as $role => $metrics) {
                if (($metrics[$provider.' activity'] ?? null) === 'No recorded activity') {
                    $inactive[] = $role;
                } elseif (isset($metrics[$provider.' attributed conversions'])) {
                    $activity[] = $role;
                    if (isset($metrics[$provider.' period'])) {
                        $periods[$role] = $metrics[$provider.' period'];
                    }
                }
            }
            if (($activity && $inactive) || count(array_unique($periods)) > 1) {
                return $this->finding('Reconcile the '.$provider.' account',
                    'Reports disagree on the availability or dates of daily totals. Check account selection and reporting windows before drawing conclusions about delivery.',
                    [...$inactive, ...$activity]);
            }
            if (in_array('paid_media_manager', $inactive, true)) {
                $unavailable[] = $provider;
                array_push($roles, ...$inactive);
            }
            $attributed = $attributed || in_array('paid_media_manager', $activity, true);
            if (array_any($warnings, static fn ($warning) => in_array($provider.' · '.$warning, $issues, true))) {
                $partial = true;
            }
        }
        if ($partial && isset($values['reporting_analyst'])) {
            return $this->finding('Reconcile reporting dates before comparing channels',
                'At least one paid report has an incomplete or historical period. Confirm seven closed days for that account and keep other channels separate.',
                ['paid_media_manager', 'reporting_analyst']);
        }
        if ($unavailable && $traffic) {
            $roles = [...$roles, ...array_keys($traffic)];
            if (count(array_unique($roles)) > 1) {
                return $this->finding('Check delivery before assigning credit',
                    implode(' and ', $unavailable).' returned no daily totals. Verify the selected accounts and delivery dates. Do not attribute analytics traffic to those channels without source evidence.',
                    $roles);
            }
        }

        if (isset($values['reporting_analyst']) && $attributed) {
            return $this->finding('Check where conversion credit overlaps',
                'Align account, attribution window and reporting dates before comparing conversions with the weekly report. Count each confirmed sale once.', ['paid_media_manager', 'reporting_analyst']);
        }

        return null;
    }

    private function positioning(array $values, array $checks): ?array
    {
        $comparison = $values['competitor_analyst'] ?? [];
        $gaps = array_keys($checks['competitor_analyst'] ?? [], 'warning', true);
        $missing = array_intersect(['Headline', 'Offer wording', 'Call to action', 'Search description'], $gaps);
        $changed = $this->count($comparison['Changed signals'] ?? null) > 0;
        if (! $missing && ! $changed) {
            return null;
        }

        $detail = $missing ? 'The comparison found a gap in the page source. Check the rendered page before changing the offer.'
            : 'The competitor sample changed. Confirm the offer terms before responding.';
        if ($this->count($values['ad_creative_producer']['Headlines'] ?? null) >= 2) {
            return $this->finding('Test a verified version of the offer',
                $detail.' Check the draft against the approved terms. Test one headline at a time with the audience and page held constant.',
                ['competitor_analyst', 'ad_creative_producer']);
        }
        if (isset($checks['seo_auditor']['Page title']) || isset($checks['seo_auditor']['Search description'])) {
            return $this->finding('Align the search snippet and landing page',
                $detail.' Verify that the page title and description match the offer a visitor actually sees.', ['competitor_analyst', 'seo_auditor']);
        }

        return null;
    }

    private function visibility(array $traffic, array $values, array $checks): ?array
    {
        if (! isset($values['seo_auditor']) || ! $traffic) {
            return null;
        }
        $seo = $values['seo_auditor'];
        $roles = ['seo_auditor', ...array_keys($traffic)];
        if (count(array_unique($roles)) < 2) {
            return null;
        }
        if (isset($checks['seo_auditor']['Indexing restriction found'])) {
            return $this->finding('Check indexing intent before investing in traffic',
                'A page asks crawlers to exclude it. GA4 covers other paths and traffic sources too. Verify this URL in Search Console before changing an intentional restriction.', $roles);
        }
        if ($this->count($seo['Search impressions'] ?? null) > 0 && $this->count($seo['Search clicks'] ?? null) === 0.0) {
            return $this->finding('Separate organic discovery from site traffic',
                'Search Console shows impressions without clicks. Filter to the audited URL and compare with organic landing sessions in GA4 before revising the search snippet.', $roles);
        }

        return null;
    }

    private function finding(string $title, string $detail, array $roles): array
    {
        return ['title' => $title, 'detail' => $detail, 'roles' => array_values(array_unique($roles))];
    }

    /** Only the owner decision path needs internal step keys. Keep the shared brief allowlist unchanged. */
    public function ownerPriority(array $reports): ?array
    {
        return collect($this->priorities($reports, false, true))->firstWhere('status', 'proposed');
    }

    private function priorities(array $reports, bool $showReadings, bool $withKey = false): array
    {
        $rows = [];
        $fields = $showReadings ? [...self::PRIORITY_FIELDS, 'metric', 'baseline', 'current'] : self::PRIORITY_FIELDS;
        if ($withKey) {
            $fields[] = 'key';
        }
        foreach ($reports as $role => $report) {
            foreach ($report['actions'] ?? [] as $action) {
                if (in_array($action['status'], ['proposed', 'approved', 'implemented'], true)) {
                    $rows[] = ['role' => $role] + Arr::only($action, $fields);
                }
            }
        }
        $rank = static fn ($row) => [
            ! $row['focused'], ($row['outcome'] ?? null) !== 'worsened', $row['priority'],
            ! in_array($row['role'], ['tag_manager', 'conversion_manager'], true), $row['due_at'],
        ];
        usort($rows, static fn ($a, $b) => $rank($a) <=> $rank($b));

        return $rows;
    }
}
