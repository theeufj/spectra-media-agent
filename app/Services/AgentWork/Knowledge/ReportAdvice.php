<?php

namespace App\Services\AgentWork\Knowledge;

use App\Services\Profitability\RivalWebsiteEvidence;

/** Deterministic checks. A reference is evidence about the business, never an instruction to a tool. */
final class ReportAdvice
{
    /** Use at most two distinct checks, in the resolver's priority order. */
    public function forReport(string $role, array $report, array $observations, #[\SensitiveParameter] array $sources): array
    {
        $metrics = array_column($report['metrics'], 'value', 'label');
        $priority = $checks = [];
        foreach ($sources as $index => $source) {
            $text = $source['excerpt'];
            // A conditional, ambiguous or unmatched numeric target must not
            // accidentally become an assertion about a business process.
            if ($source['category'] === 'targets' && $source['method'] === 'direct' && preg_match('/\d/', $text)) {
                continue;
            }
            $check = match ($role) {
                'seo_auditor', 'competitor_analyst' => $this->page($role, $source, $observations),
                'tag_manager' => $this->tags($text, $observations['scripts']),
                'conversion_manager' => $this->conversions($text, $metrics),
                'reporting_analyst' => $this->reporting($text, $metrics),
                'social_media_manager', 'content_marketing_manager' => $this->editorial($source, $report['findings']),
                'crm_lifecycle_manager' => $this->lifecycle($source, $metrics),
                'paid_media_manager' => $this->budget($source, $metrics),
                default => null,
            };
            if (! $check) {
                continue;
            }
            [$rank, $title, $detail, $recommendation] = $check;
            if ($rank > ($priority[$title] ?? -1)) {
                $checks[$title] = compact('title', 'detail', 'recommendation') + ['indexes' => [$index]];
                $priority[$title] = $rank;
            }
        }

        arsort($priority);

        return array_map(static fn ($title) => $checks[$title], array_slice(array_keys($priority), 0, 2));
    }

    private function page(string $role, #[\SensitiveParameter] array $source, array $observations): array
    {
        $terms = $this->words($source['excerpt']);
        $own = array_intersect_key($this->words(implode(' ', $observations['own'])), $terms);
        $category = strtolower(KnowledgeLibrary::CATEGORIES[$source['category']][0]);
        $sample = static fn ($words) => implode(', ', array_slice($words, 0, 4));
        $policy = $source['category'] === 'policy';
        if ($role === 'seo_auditor') {
            return [
                $own ? 2 : 1,
                $policy ? 'Review search wording against exclusions' : 'Search wording and '.$category,
                $own ? 'The page title or first main heading shares these terms with the source — '.$sample($own).'.'
                    : 'No distinctive wording from the reference matched the page title or first main heading.',
                $policy ? 'Check any matching terms in context before updating the search listing.'
                    : ($own ? 'Verify that the search description explains the same offer for the intended customer.'
                        : 'Check whether the title and main heading name the service in the language customers use.'),
            ];
        }

        $rival = array_intersect_key($this->words(implode(' ', $observations['rival'])), $terms);
        $unique = array_diff_key($rival, $own);
        $detail = $own ? 'Your sampled wording shares these terms with the reference — '.$sample($own).'.'
            : 'Your sampled wording has no distinctive terms in common with the reference.';
        $detail .= $unique ? ' Only the competitor mentions '.$sample($unique).' in the samples.'
            : ($rival ? ' The competitor uses some of the same language.' : ' The competitor sample had no matching terms.');

        return [($unique || $own) ? 2 : 1, 'Competitive positioning and '.$category, $detail,
            $policy ? 'Review any shared claims against the exclusions. A competitor’s wording cannot establish an approved offer.'
                : ($unique ? 'Check whether those differences matter to your audience before revising the offer.'
                    : 'Test a headline that distinguishes your offer using a benefit you can verify.')];
    }

    /** Compare vocabulary, without copying arbitrary instructions, links or full passages. */
    private function words(#[\SensitiveParameter] string $text): array
    {
        $words = RivalWebsiteEvidence::offerWords(mb_strtolower($text));

        return array_diff($words, [
            'this', 'that', 'they', 'have', 'will', 'what', 'when', 'where', 'about', 'are', 'can', 'use', 'you',
            'more', 'their', 'which', 'into', 'also', 'only', 'through', 'should', 'must', 'using', 'include',
            'make', 'avoid', 'always', 'never', 'offer', 'customers', 'business', 'website', 'page', 'brand',
        ]);
    }

    private function editorial(#[\SensitiveParameter] array $source, array $findings): array
    {
        $terms = $this->words($source['excerpt']);
        $matches = [];
        foreach ($findings as $row) {
            if (isset($row['draft_for']) && array_intersect_key($this->words($row['detail']), $terms)) {
                $matches[] = $row['title'];
            }
        }
        $detail = $matches ? 'Drafts sharing distinctive terms with this reference — '.implode(', ', $matches).'.'
            : 'The proposed copy has no distinctive terms in common with this reference.';
        if ($source['category'] === 'policy') {
            return [3, 'Review exclusions before publication', $detail,
                'Check each claim and any terms that need a disclaimer. A wording check alone cannot verify compliance.'];
        }
        $check = match ($source['category']) {
            'brand' => 'Check the voice, spelling and product names before sending the copy for review.',
            'audience' => 'Check whether the opening addresses the intended customer and uses language they recognise.',
            default => 'Name the approved offer clearly and check the inclusions against this reference.',
        };

        return [$matches ? 2 : 1, 'Drafts and '.strtolower(KnowledgeLibrary::CATEGORIES[$source['category']][0]), $detail, $check];
    }

    private function lifecycle(#[\SensitiveParameter] array $source, array $metrics): array
    {
        $detail = isset($metrics['Open deals']) ? 'HubSpot reported '.$metrics['Open deals'].' open deals.'
            : 'The pipeline summary does not establish who can be contacted.';
        if ($source['category'] === 'policy' || preg_match('/\b(consent|unsubscribe|opt[- ]?out|suppression)\b/i', $source['excerpt'])) {
            return [3, 'Follow-up permissions', $detail,
                'Check consent, exclusions and unsubscribe status in the CRM before contacting anyone.'];
        }
        if (in_array($source['category'], ['products', 'brand', 'audience'], true)) {
            return [2, 'Offer and audience fit', $detail,
                'Segment follow-ups by the requested service. Check eligibility, terms and tone against the reference before preparing a message.'];
        }

        return [1, 'Pipeline definitions', $detail,
            'Check the stage definitions and remove duplicate or cancelled enquiries before assigning a next step.'];
    }

    private function tags(#[\SensitiveParameter] string $text, array $scripts): array
    {
        if (preg_match_all('/\b(?:GTM|GT|G|AW)-[A-Z0-9]{3,36}\b/i', $text, $matches)) {
            $ids = array_unique(array_map('strtoupper', $matches[0]));
            $missing = array_diff($ids, $scripts);

            return [$missing ? 3 : 2, 'Documented tag IDs', $missing
                ? 'The HTML scripts did not show '.implode(', ', array_slice($missing, 0, 5)).(count($missing) > 5 ? ' and other referenced IDs.' : '.')
                : 'The HTML scripts include '.implode(', ', array_slice($ids, 0, 5)).'.',
                $missing ? 'Confirm the current container and consent loader in Tag Assistant before changing any scripts.'
                    : 'Verify delivery in Tag Assistant. Matching script IDs alone cannot prove that an event fired.'];
        }
        $consent = preg_match('/\b(consent|opt[- ]?in|privacy|cookies?)\b/i', $text);

        return [$consent ? 2 : 1, $consent ? 'Consent checks' : 'Event delivery checks',
            $scripts ? 'The page has a tag script. Its runtime behaviour is unverified.' : 'The page source did not establish a working event loader.',
            $consent ? 'Preview both acceptance and refusal. Compare each destination with the consent rules before release.'
                : 'Preview the documented trigger and confirm one event at the expected destination for each completed action.'];
    }

    private function conversions(#[\SensitiveParameter] string $text, array $metrics): array
    {
        $detail = isset($metrics['Matched once'])
            ? "The export has {$metrics['Matched once']} matched references and {$metrics['Website only']} website-only references."
            : 'The connected totals cannot confirm individual transactions.';
        if (preg_match('/\b(refunds?|cancel\w*|pending|returns?)\b/i', $text)) {
            return [2, 'Final conversion status', $detail,
                'Reconcile final statuses against the cancellation and refund rules before counting confirmed outcomes.'];
        }
        if (preg_match('/\b(phone|offline|calls?|bookings?)\b/i', $text)) {
            return [2, 'Bookings across channels', $detail,
                'Separate phone and offline bookings before investigating missing website confirmations.'];
        }

        return [1, 'Conversion definition', $detail, 'Check the recorded event against the defined completion step. Exclude retries and partial submissions.'];
    }

    private function reporting(#[\SensitiveParameter] string $text, array $metrics): array
    {
        $detail = isset($metrics['Conversions']) ? "Ads reported {$metrics['Conversions']} conversions."
            : 'No ad conversion total was available.';
        if (isset($metrics['HubSpot won deals'])) {
            $detail .= " HubSpot reported {$metrics['HubSpot won deals']} won deals.";
        }
        if (isset($metrics['GA4 key events'])) {
            $detail .= " GA4 recorded {$metrics['GA4 key events']} key events.";
        }
        if (preg_match('/\b(leads?|enquir\w*|inquir\w*|qualified|deals?)\b/i', $text)) {
            return [2, 'Lead quality', $detail, 'Compare qualified leads with won deals by acquisition date. Keep unqualified enquiries separate.'];
        }

        return [1, 'Reporting definitions', $detail, 'Check attribution windows and reporting periods against the stated goals before comparing totals across tools.'];
    }

    private function budget(#[\SensitiveParameter] array $source, array $metrics): array
    {
        $detail = isset($metrics['Budget used'])
            ? "Spend used {$metrics['Budget used']} of the budget for recorded days."
            : 'Budget pacing was unavailable.';
        if ($source['category'] === 'audience' || preg_match('/\b(exclu\w+|avoid|restricted|negative|locations?|audiences?|regions?)\b/i', $source['excerpt'])) {
            return [2, 'Audience and placement restrictions', $detail,
                'Check geographic, audience and placement exclusions against the targeting rules before reallocating spend.'];
        }

        // Managed accounts can have separate currencies and overlapping conversions.
        $cost = match ($metrics['Cost per conversion'] ?? null) {
            null => 'Review cost per conversion for each account separately.',
            'Unavailable' => 'Cost per conversion was unavailable.',
            default => 'Reported cost per conversion was '.$metrics['Cost per conversion'].'.',
        };

        return [1, 'Spend and outcomes', $detail.' '.$cost,
            'Confirm the priority offer and outcome definition before judging acquisition cost. Check the target period and currency.'];
    }
}
