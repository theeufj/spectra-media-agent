<?php

namespace App\Services\AgentWork\Outcomes;

/** A queue for review, never evidence that contact, publication or a sale occurred. */
final class TeamInvestigations
{
    /** Keep totals from this feed separate from any standalone platform totals. */
    public static function attribution(string $role, array $metrics, array $titles): ?Proposal
    {
        if (in_array('Missing source days', $titles, true)) {
            return null;
        }
        if ($role === 'conversion_manager' && in_array('Check enquiries without a confirmed order', $titles, true)) {
            return new Proposal('trace_enquiries', 'Trace enquiries without a linked order',
                $metrics['Orders linked to enquiries'].' orders were linked to '.$metrics['Enquiries'].' enquiries in the reporting window.',
                'Check the anonymous references in the website and sales feeds. Allow for later purchases before classifying unmatched enquiries.',
                'Separate follow-up gaps from delayed sales and incomplete tagging.', 'medium', 2);
        }
        if ($role === 'reporting_analyst' && array_intersect($titles, ['Orders without an acquisition source', 'Ad spend without a source', 'Tagged sales without matching spend'])) {
            return new Proposal('check_source_tags', 'Check source and campaign labels',
                'At least one sales or cost line could not be matched to paid activity.',
                'Compare anonymous references, source names and campaign codes. Keep organic sales separate and check that both feeds cover the same dates.',
                'Avoid assigning organic or unmatched sales to an ad campaign.', 'high', 1, effort: 'low');
        }
        if ($role === 'paid_media_manager' && isset($metrics['Matched ROAS'])) {
            $known = $metrics['Matched ROAS'] !== 'Unknown';

            return new Proposal('check_net_return', 'Compare net sales with advertising costs',
                $known ? 'The matched return was '.$metrics['Matched ROAS'].' after refunds against '.$metrics['Ad spend'].' in feed costs.'
                    : 'The selected feeds could not establish a matched return.',
                $known ? 'Compare the matched return with the margin needed to cover spend. Check refund timing and unmatched sales before changing the budget.'
                    : 'Check for positive spend and matching campaign tags on orders and website enquiries before drawing any budget conclusions.',
                'Base spending decisions on confirmed outcomes and account for refunds.', $known ? 'medium' : 'high', 2);
        }

        return null;
    }

    /** @return list<Proposal> */
    public static function investigate(string $role, array $metrics): array
    {
        if ($role === 'social_media_manager') {
            $available = (int) ($metrics['Channels with open days'] ?? 0);

            return [new Proposal('review_calendar', 'Review the next week’s social calendar',
                "{$available} channels have an open day in Content Studio.",
                $available ? 'Check the suggested dates against other calendars. Review one draft per channel with the content owner.'
                    : 'Hold the drafts until there is room in the calendar. Check for overlapping messages.',
                'Prevent duplicate posts and keep a review step before scheduling.', 'high', 2, effort: 'low')];
        }

        if ($role === 'content_marketing_manager') {
            $contact = ($metrics['Contact path detected'] ?? null) === 'Yes';

            return [new Proposal('review_article', 'Review the article brief and its next step',
                $contact ? 'A contact path was detected on the page.' : 'The page check did not detect a contact path.',
                'Check claims against the approved offer, verify the destination and review the title and excerpt in a private preview.',
                'Give readers a clear next step that matches the offer.', 'medium', 2)];
        }

        $actions = [];
        foreach (['Unassigned open deals' => ['assign_owners', 'Assign owners to open deals',
            'Review the unassigned queue and remove duplicates before allocating follow-up.'],
            'Deals without a next activity' => ['plan_follow_up', 'Review open deals with no next activity',
                'Start with the oldest enquiries. Check the last conversation and consent before agreeing on a next step.']] as $label => [$key, $title, $action]) {
            if (($metrics[$label] ?? 0) > 0) {
                $actions[] = new Proposal($key, $title, $label.' · '.$metrics[$label], $action,
                    'Reduce the risk of leaving an enquiry unattended.', 'high', 1, $label, 'down', 'low');
            }
        }

        return $actions ?: [new Proposal('check_pipeline', 'Check enquiry coverage',
            isset($metrics['Open deals']) ? 'Open deals have owners and recorded next activities.' : 'The report uses anonymous daily feeds.',
            'Compare the enquiry register with the completed sales period. Check missing references before judging follow-up quality.',
            'Distinguish lost enquiries from incomplete reporting.', 'medium', 2)];
    }
}
