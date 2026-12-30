<?php

namespace App\Services\Commercial;

final class ServiceCatalogue
{
    /** Keys match the published service FAQs so an approved answer has one home. */
    public const SERVICES = [
        'mcp-and-ai-integration' => [
            'name' => 'AI integration & MCP',
            'heading' => 'Ask your AI assistant about your marketing',
            'summary' => 'Connect ChatGPT, Claude or another compatible assistant to selected marketing reports. Get answers your team can check against the original figures.',
            'example' => 'Which campaigns brought us qualified enquiries last month, and how many turned into bookings?',
            'steps' => [
                ['Choose a question', 'We trace the figures back to your ad accounts and sales records, including any gaps that stop us matching the two.'],
                ['Connect your assistant', 'You choose the agent reports your assistant can read through Model Context Protocol (MCP) and keep control of any additional permissions.'],
                ['Check the answer', 'We compare a result with a report you trust and show your team how to check the dates, follow up and revoke access.'],
            ],
            'deliverables' => [
                'A tested connection to your chosen assistant',
                'A record of the reports and permissions you shared',
                'Example questions with results your team can verify',
            ],
            'inputs' => 'Show us a sample report and your preferred AI app so we can scope any custom MCP server or connector separately.',
            'agents' => ['marketing_manager', 'reporting_analyst', 'crm_lifecycle_manager'],
            'related' => ['analytics-and-tracking', 'in-house-marketing'],
        ],
        'paid-advertising' => [
            'name' => 'Paid advertising',
            'heading' => 'See which ads earn their budget',
            'summary' => 'Review Google Ads and Microsoft Ads spend against your targets, check lead quality and decide which campaign change to test first.',
            'example' => 'Our cost per lead fell last month. Why are we paying more for each confirmed job?',
            'steps' => [
                ['Check the spend', 'The Paid Media Manager compares daily spend with your target and flags days when costs or results changed sharply.'],
                ['Follow the leads', 'Where records match, we compare the cost of an enquiry with the cost of a booking or sale and show which results remain unattributed.'],
                ['Agree on one test', 'We propose an ad or budget adjustment with a stopping rule and seek separate approval before changing any eligible Google Ads campaign.'],
            ],
            'deliverables' => [
                'A daily spend review against your budget',
                'A breakdown of lead quality and gaps in the sales data',
                'A proposed campaign test with a budget and a success measure',
            ],
            'inputs' => 'Bring read-only ad reports, your daily budget and a few anonymised examples of enquiries that turned into sales.',
            'agents' => ['paid_media_manager', 'conversion_manager', 'ad_creative_producer'],
            'related' => ['analytics-and-tracking', 'in-house-marketing'],
        ],
        'in-house-marketing' => [
            'name' => 'In-house marketing',
            'heading' => 'Bring marketing in-house, one task at a time',
            'summary' => 'Trial one recurring marketing task alongside your current process. Measure the time saved, check the quality and plan a handover your team can manage.',
            'example' => 'Can our team take over weekly reporting while our agency keeps managing campaigns?',
            'steps' => [
                ['Measure the work', 'Pick a task and record how long it takes today, including chasing figures, checking drafts and correcting errors.'],
                ['Run a trial', 'Your team and the agents work from the same brief so you can compare the results, the review time and the decisions each report supports.'],
                ['Hand it over', 'We give your team a guide to running the task independently and scope any move to your own infrastructure as a separate project.'],
            ],
            'deliverables' => [
                'A comparison of time, quality and cost for one task',
                'A handover guide covering access, approvals and support',
                'A recommendation on which work to take over next',
            ],
            'inputs' => 'Bring a recent example of the work and invite the person who checks it each week.',
            'agents' => ['marketing_manager', 'reporting_analyst', 'crm_lifecycle_manager'],
            'related' => ['mcp-and-ai-integration', 'paid-advertising'],
        ],
        'analytics-and-tracking' => [
            'name' => 'Analytics & tracking',
            'heading' => 'Find out why your lead counts disagree',
            'summary' => 'Trace a real enquiry from your website to your sales records. Check Google Analytics and Tag Manager for missed events, duplicate tags and reporting gaps.',
            'example' => 'Google Analytics counted 40 form submissions, but sales received 24 enquiries. Where did the other 16 go?',
            'steps' => [
                ['Define a conversion', 'We check how each system counts an enquiry, which dates it uses and whether repeat submissions count twice.'],
                ['Follow a test enquiry', 'We check when tags fire, how the visitor’s consent choices affect tracking and whether the enquiry reaches your sales system.'],
                ['Isolate the cause', 'We compare recorded events with confirmed outcomes and separate tracking faults from genuine drop-offs in the form.'],
            ],
            'deliverables' => [
                'A map of the events from first visit to confirmed enquiry',
                'A prioritised list of tracking issues with supporting evidence',
                'A repeatable test for each recommended fix',
            ],
            'inputs' => 'Bring a form or booking link, read-only analytics and tag reports, and an anonymised sample of confirmed results.',
            'agents' => ['tag_manager', 'conversion_manager', 'reporting_analyst'],
            'related' => ['paid-advertising', 'seo-and-ai-search'],
        ],
        'seo-and-ai-search' => [
            'name' => 'SEO & AI search',
            'heading' => 'Help buyers find your best answers',
            'summary' => 'Investigate lost search traffic, check the pages buyers land on and improve the answers they find in search results and through AI assistants.',
            'example' => 'Our rankings look steady, so why are fewer people finding our service page and requesting a quote?',
            'steps' => [
                ['Locate the drop', 'We compare search impressions, clicks, visits and enquiries for the same dates and check which referrals from AI assistants we can identify.'],
                ['Review the page', 'The SEO Auditor checks for technical barriers while we compare your answer with the questions buyers ask and the alternatives they see.'],
                ['Test an improvement', 'We draft a clearer answer for your approval and agree how to measure the effect on visits and enquiries after publication.'],
            ],
            'deliverables' => [
                'A search performance review for your priority pages',
                'Technical fixes ranked by their likely impact on discovery',
                'A revised answer and a plan to measure its results',
            ],
            'inputs' => 'Bring a priority page, a common customer question and access to the matching Google Search Console and Analytics reports.',
            'agents' => ['seo_auditor', 'competitor_analyst', 'content_marketing_manager'],
            'related' => ['analytics-and-tracking', 'maps-and-business-profiles'],
        ],
        'agentic-commerce' => [
            'name' => 'AI shopping readiness',
            'heading' => 'Get your store ready for AI shopping',
            'summary' => 'Check whether shopping assistants can read the right price, stock and delivery terms. Scope what your store needs to support an AI checkout.',
            'example' => 'If a shopper asks for a size 10 delivered by Friday, will the assistant offer a pair we can actually supply?',
            'steps' => [
                ['Check a tricky product', 'We compare a popular item and a harder variant across your product page, catalogue feed and checkout for differences in price or stock.'],
                ['Assess checkout options', 'We check whether your store, market and payment setup support the channel you want, including the Universal Commerce Protocol (UCP) where relevant.'],
                ['Plan an order test', 'We map how a sale and a later refund would appear in your order system so you can measure revenue from that channel.'],
            ],
            'deliverables' => [
                'A product data audit with example discrepancies',
                'A shortlist of eligible channels and technical requirements',
                'A proposed checkout pilot covering orders, refunds and reporting',
            ],
            'inputs' => 'Share a sample product feed, your store platform and target markets so we can scope any checkout integration separately.',
            'agents' => ['seo_auditor', 'conversion_manager', 'reporting_analyst'],
            'related' => ['seo-and-ai-search', 'analytics-and-tracking'],
        ],
        'maps-and-business-profiles' => [
            'name' => 'Maps & business profiles',
            'heading' => 'Keep your local listings accurate',
            'summary' => 'Check your business listings for conflicting opening hours, addresses and booking links. Find out which location updates you can automate.',
            'example' => 'When one branch closes early on a public holiday, how can we make sure customers see the right hours?',
            'steps' => [
                ['Confirm the details', 'We agree on one reliable list of locations, including trading hours, services, contact details and the person responsible for each branch.'],
                ['Check what customers see', 'We compare selected public listings with your website and follow the booking links to check they lead to the right branch.'],
                ['Plan the updates', 'We check who controls each profile, identify changes that need owner approval and scope any custom syncing across Google, Bing and Apple.'],
            ],
            'deliverables' => [
                'A branch-by-branch record of conflicting details',
                'An update checklist for trading hours, links and local announcements',
                'A feasibility assessment for automating directory updates',
            ],
            'inputs' => 'Bring an approved branch list, links to your public profiles and a recent example of a change that was difficult to keep consistent.',
            'agents' => ['social_media_manager', 'content_marketing_manager'],
            'related' => ['seo-and-ai-search', 'in-house-marketing'],
        ],
    ];
}
