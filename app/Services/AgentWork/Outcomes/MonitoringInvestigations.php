<?php

namespace App\Services\AgentWork\Outcomes;

/** Investigate only the observed checks. Never copy page text, account IDs or provider errors into follow-ups. */
final class MonitoringInvestigations
{
    /** @return list<Proposal> */
    public function investigate(string $role, array $report, ?array $previous): array
    {
        $metrics = Proposal::metrics($report);
        $before = Proposal::metrics($previous ?? []);
        $checks = array_column($report['findings'] ?? [], 'severity', 'title');

        if (isset($metrics['Open issues']) && in_array($role, ['seo_auditor', 'tag_manager'], true)) {
            return $this->monitor($role, $metrics, $checks);
        }

        return match ($role) {
            'seo_auditor' => $this->seo($metrics, $before, $checks),
            'tag_manager' => $this->tags($metrics, $before, $checks),
            'paid_media_manager' => [...$this->paid($metrics, $checks), ...$this->campaignReview($checks)],
            'competitor_analyst' => $this->competitor($metrics, $checks),
            default => [],
        };
    }

    private function monitor(string $role, array $metrics, array $checks): array
    {
        $open = Proposal::number($metrics['Open issues']);
        $reopened = Proposal::number($metrics['Reopened'] ?? null);
        if ($open > 0) {
            // Monitor titles include URL paths. Match only the fixed issue label and discard the path.
            $critical = array_keys($checks, 'critical', true);
            if ($role === 'tag_manager' && preg_grep('/ · Event request attempted after consent denial · /', $critical)) {
                return [new Proposal(
                    key: 'consent_denied', title: 'Retest tracking with consent denied',
                    evidence: 'The monitor has an open finding for an attempted request after consent denial. The isolated browser blocks delivery.',
                    action: 'Review consent defaults and trigger requirements. Recheck denied consent alongside an allowed test that sends exactly once.',
                    impact: 'Catch tracking attempts that conflict with the visitor’s consent choice.',
                    confidence: 'high', priority: 1,
                )];
            }

            return [new Proposal(
                key: 'monitor_issues', title: 'Retest the highest priority issue',
                evidence: "The open issue count is {$open}.".($reopened > 0 ? " {$reopened} reopened after a previous fix." : ''),
                action: 'Review the affected templates and recent changes. After an approved fix, repeat the same checks on the affected pages.',
                impact: 'Confirm the fix covers all affected pages and survives the next release.',
                confidence: 'medium', priority: $critical || $reopened > 0 ? 1 : 2, metric: 'Open issues', direction: 'down',
            )];
        }

        if ($role === 'tag_manager' && ($metrics['Journey tests'] ?? null) === 'Unverified') {
            return [$this->verifyEvent('The monitor has no verified runtime journey.')];
        }

        return [];
    }

    private function seo(array $metrics, array $before, array $checks): array
    {
        $proposals = [];
        $critical = Proposal::number($metrics['Critical findings'] ?? null);
        $restricted = isset($checks['Indexing restriction found']);
        if ($restricted || $critical > 0) {
            $proposals[] = new Proposal(
                key: $restricted ? 'indexing_restriction' : 'critical_seo', title: $restricted ? 'Confirm the indexing restriction is intentional' : 'Review critical page findings',
                evidence: $restricted ? 'The page asks crawlers to exclude it from search.' : "The critical finding count is {$critical}.",
                action: $restricted
                    ? 'Confirm whether the page is public. Keep private pages excluded. For a public page, check robots directives and verify the intended URL in Search Console.'
                    : 'Reproduce each critical check in the published HTML and retest after the owner approves any template changes.',
                impact: 'Protect intended search visibility without exposing private pages.',
                confidence: 'high', priority: 1, metric: 'Critical findings', direction: 'down',
            );
        }
        $missing = Proposal::number($metrics['Images missing alt'] ?? null);
        if ($missing > 0) {
            $prior = Proposal::number($before['Images missing alt'] ?? null);
            $proposals[] = new Proposal(
                key: 'image_descriptions', title: 'Review missing image descriptions',
                evidence: "The missing alt text count is {$missing}.".($prior !== null ? " The previous count was {$prior}." : ''),
                action: 'Describe informative images, mark decorative ones with empty alt text and rerun the page audit.',
                impact: 'Make the information in images accessible to visitors using screen readers.',
                confidence: 'high', priority: 2, metric: 'Images missing alt', direction: 'down',
            );
        }
        $impressions = Proposal::number($metrics['Search impressions'] ?? null);
        $noClicks = $impressions > 0 && Proposal::number($metrics['Search clicks'] ?? null) === 0.0;
        $metadata = isset($checks['Page title']) || isset($checks['Search description']);
        if (! $restricted && ($noClicks || $metadata)) {
            $proposals[] = new Proposal(
                key: 'search_snippet', title: 'Check the search result against visitor intent',
                evidence: ($metadata ? 'The page title or search description needs review. ' : '')
                    .($noClicks ? "Search Console recorded {$impressions} impressions and no clicks across the selected property." : 'The HTML check cannot confirm Google indexing.'),
                action: 'Filter Search Console to this URL and its leading queries. Check position and indexing before testing a more specific title or description.',
                impact: 'Identify whether customers can find this page and recognise its offer.',
                confidence: 'medium', priority: 2,
            );
        }

        return $proposals;
    }

    private function tags(array $metrics, array $before, array $checks): array
    {
        $proposals = [];
        $repeat = Proposal::number($metrics['Repeated IDs'] ?? null);
        if ($repeat > 0) {
            $proposals[] = new Proposal(
                key: 'duplicate_tags', title: 'Investigate repeated tag installations',
                evidence: "The repeated tag ID count is {$repeat}. Duplicate events remain unconfirmed.",
                action: 'Compare the template, plugins and consent loader. Trace a single test event to its destination before removing any script.',
                impact: 'Reduce the risk of double counting conversions.',
                confidence: 'medium', priority: 1, metric: 'Repeated IDs', direction: 'down',
            );
        }

        $missing = isset($checks['Tag script not found']) || Proposal::number($metrics['Tag IDs'] ?? null) === 0.0;
        if ($missing || isset($checks['Fallback without a matching script'])) {
            $tags = Proposal::number($metrics['GTM tags'] ?? null);
            $prior = Proposal::number($before['Tag IDs'] ?? null);
            $proposals[] = new Proposal(
                key: 'check_installation', title: 'Verify the expected tag loads after consent',
                evidence: 'The source check could not identify a matching script.'.($prior > 0 ? " The previous tag ID count was {$prior}." : '')
                    .($tags !== null ? " The published container lists {$tags} tags. That does not prove it loads." : ''),
                action: 'Check the consent loader and preview the page in Tag Assistant before installing anything. Test both consent choices and confirm one allowed event arrives.',
                impact: 'Distinguish delayed loading from a missing installation and avoid adding a duplicate.',
                confidence: 'medium', priority: 1,
            );
        } elseif (! $proposals && isset($checks['Tag script found'])) {
            $traffic = Proposal::number($metrics['GA4 sessions'] ?? null);
            $gap = $traffic > 0 && Proposal::number($metrics['GA4 key events'] ?? null) === 0.0;
            $proposals[] = $this->verifyEvent($gap
                ? "The script was present but GA4 recorded no key events in {$traffic} sessions."
                : 'The script appeared in HTML. Its event delivery and consent behaviour remain unverified.');
        }

        return $proposals;
    }

    private function verifyEvent(string $evidence): Proposal
    {
        return new Proposal(
            key: 'verify_event', title: 'Trace a test event through consent and delivery', evidence: $evidence,
            action: 'Preview both consent choices in Tag Assistant. With permission, trace one test conversion to the intended destination and check it arrives exactly once.',
            impact: 'Confirm the reporting setup measures the intended action.',
            confidence: 'medium', priority: 2,
        );
    }

    /** Ranks change each week. Approve the diagnostic check, never a change to a ranked campaign. */
    private function campaignReview(array $checks): array
    {
        $ranks = [];
        foreach (range(1, 5) as $rank) {
            if (($checks["Google Ads · Spend rank $rank · No attributed conversions"] ?? null) === 'warning') {
                $ranks[] = $rank;
            }
        }
        if (! $ranks) {
            return [];
        }

        return [new Proposal(
            key: 'google_campaign_check', title: 'Check Google campaign attribution',
            evidence: 'Google Ads spend ranks '.implode(', ', $ranks).' received clicks without attributed conversions over seven completed days.',
            action: 'Match the dated figures in this report against Google Ads. Test the conversion action and landing page and check reporting delays. Record the result before requesting a change to spend.',
            impact: 'Find measurement gaps hidden by conversions on other campaigns.',
            confidence: 'medium', priority: 2,
        )];
    }

    private function paid(array $metrics, array $checks): array
    {
        $proposals = [];
        $unreliable = ['Latest figures are historical', 'Incomplete week', 'Today is still in progress'];
        if (array_intersect($unreliable, array_keys($checks))) {
            return [new Proposal(
                key: 'refresh_spend', title: 'Verify delivery dates before comparing spend',
                evidence: 'The advertising figures are historical or cover an incomplete week.',
                action: 'Refresh the selected account for the last seven closed days and confirm any zero delivery days with the platform.',
                impact: 'Avoid changing budget based on partial or older figures.',
                confidence: 'high', priority: 1, effort: 'low',
            )];
        }
        $inactive = [];
        foreach (['google' => 'Google Ads', 'microsoft' => 'Microsoft Advertising'] as $key => $provider) {
            if (($metrics[$provider.' activity'] ?? null) === 'No recorded activity') {
                $inactive[] = "{$provider} returned no daily totals.";

                continue;
            }
            if (array_any($unreliable, static fn ($warning) => isset($checks[$provider.' · '.$warning]))) {
                $proposals[] = new Proposal(
                    key: $key.'_dates', title: "Check the {$provider} reporting window",
                    evidence: "{$provider} returned a partial or historical week.",
                    action: 'Refresh this account for seven closed days. Confirm any missing dates before comparing delivery.',
                    impact: 'Avoid changing bids based on missing days.',
                    confidence: 'high', priority: 1, effort: 'low',
                );

                continue;
            }
            if (($metrics[$provider.' spend'] ?? null) === '0.00') {
                $inactive[] = "{$provider} recorded no spend.";

                continue;
            }
            $diagnosis = match (true) {
                isset($checks[$provider.' · Activity without recorded conversions']) => 'recorded activity without attributed conversions',
                isset($checks[$provider.' · More clicks without more conversions']) => 'reported more clicks without an increase in attributed conversions',
                isset($checks[$provider.' · Higher spend without more conversions']) => 'reported more spend without an increase in attributed conversions',
                isset($checks[$provider.' · Fewer attributed conversions']) => 'reported fewer attributed conversions',
                default => null,
            };
            if ($diagnosis) {
                $proposals[] = new Proposal(
                    key: $key.'_attribution', title: "Investigate {$provider} conversion performance",
                    evidence: "{$provider} {$diagnosis}.",
                    action: 'Compare this account’s campaign and search term changes with confirmed sales. Test its conversion action and check attribution delays before changing bids.',
                    impact: 'Separate delivery problems from tracking gaps without adding overlapping platform totals.',
                    confidence: 'medium', priority: 2, metric: $provider.' attributed conversions', direction: 'up',
                );
            }
        }
        if ($inactive || isset($checks['No spend recorded']) || ($metrics['Spend'] ?? null) === '0.00') {
            $proposals[] = new Proposal(
                key: 'verify_delivery', title: 'Confirm whether ads should be delivering',
                evidence: $inactive ? implode(' ', $inactive) : 'The recorded days show no spend.',
                action: 'Verify the account and dates. If delivery was expected, inspect campaign status, eligibility, billing and start dates. Confirm impressions before reviewing bids.',
                impact: 'Distinguish a planned pause from an unexpected delivery problem.',
                confidence: 'medium', priority: 1,
            );
        }

        // Use the exact comparison from PaidMediaManager. Even an overrun can round to 100.0%.
        if (preg_grep('/^[\d,]+\.\d{2} above plan$/D', array_keys($checks))) {
            $proposals[] = new Proposal(
                key: 'budget_overrun', title: 'Review spending above the agreed plan',
                evidence: 'Recorded spend exceeded the budget for the supplied days.',
                action: 'Match the peak days to campaign changes and approved limits. Confirm the reporting period and obtain approval before any budget change.',
                impact: 'Catch unintended spend while preserving campaigns that deliver qualified leads.',
                confidence: 'high', priority: 1,
            );
        }
        if (isset($checks['Spend without recorded conversions'])) {
            $proposals[] = new Proposal(
                key: 'paid_conversions', title: 'Verify the primary conversion action',
                evidence: 'The account recorded spend but no conversions for the selected period.',
                action: 'Check the account’s primary conversion settings and attribution window. Test the event and compare with confirmed sales before changing bids.',
                impact: 'Check whether tracking explains the gap before reallocating spend.',
                confidence: 'medium', priority: 1, metric: 'Conversions', direction: 'up',
            );
        } elseif (isset($checks['Check delivery and measurement'])) {
            $proposals[] = new Proposal(
                key: 'spend_quality', title: 'Reconcile spend with qualified outcomes',
                evidence: 'Some spend fell on days without recorded clicks or conversions.',
                action: 'Inspect the affected days by campaign and landing page. Compare conversion tracking and attribution delays with confirmed leads before adjusting spend.',
                impact: 'Avoid scaling low quality traffic or cutting campaigns with delayed results.',
                confidence: 'medium', priority: 2,
            );
        }

        return $proposals;
    }

    private function competitor(array $metrics, array $checks): array
    {
        $changes = Proposal::number($metrics['Changed signals'] ?? null);
        $gaps = [];
        foreach (['Headline', 'Offer wording', 'Call to action', 'Search description'] as $signal) {
            if (($checks[$signal] ?? null) === 'warning') {
                $gaps[] = strtolower($signal);
            }
        }

        if ($changes > 0 || $gaps) {
            $evidence = [];
            if ($changes > 0) {
                $evidence[] = "The competitor check found changes in {$changes} of 4 sampled signals.";
            }
            if ($gaps) {
                $evidence[] = 'Your page source lacked matching text for '.implode(', ', $gaps).'.';
            }

            return [new Proposal(
                key: 'positioning_review', title: 'Verify the positioning difference before testing a response',
                evidence: implode(' ', $evidence),
                action: 'Check both rendered pages and confirm any offer terms. Test one original message against the current version with the same audience.',
                impact: 'Compare qualified enquiries before adopting a new message.',
                confidence: 'medium', priority: $changes > 0 ? 2 : 3,
            )];
        }

        if (($metrics['Changed signals'] ?? null) === 'First check') {
            return [new Proposal(
                key: 'competitor_baseline', title: 'Validate the competitor baseline',
                evidence: 'This is the first sample for this comparison. It cannot establish a change.',
                action: 'Confirm both pages serve the same customer need and check the rendered offer terms before using this baseline.',
                impact: 'Focus future alerts on competitors and offers that could influence buying decisions.',
                confidence: 'medium', priority: 3, effort: 'low',
            )];
        }

        return [];
    }
}
