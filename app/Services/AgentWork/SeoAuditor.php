<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Pages\LastReport;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\Pages\SeoIndexability;
use App\Services\Learn\HubSearchMonitor;
use App\Services\SEO\SeoAuditService;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class SeoAuditor implements RunnableAgent
{
    private const PAGE_CHECKS = [
        'indexing_restriction' => 'Indexing restriction found',
        'page_title' => 'Page title',
        'search_description' => 'Search description',
        'canonical' => 'Canonical URL',
        'mobile_viewport' => 'Mobile viewport',
        'main_heading' => 'Main heading',
        'heading_order' => 'Heading order',
        'image_descriptions' => 'Image descriptions',
        'internal_navigation' => 'Internal navigation',
        'https' => 'HTTPS',
        'page_depth' => 'Page depth',
        'topic_clarity' => 'Topic clarity',
        'social_preview' => 'Social preview',
        'structured_data' => 'Structured data',
    ];

    public function actions(): array
    {
        return ['audit', 'recheck'];
    }

    public function settings(array $input): array
    {
        if (! empty($input['monitor'])) {
            return MonitorSettings::validate($input, 'seo_auditor');
        }

        return Validator::make($input, ['url' => PublicPage::rules()])->validate();
    }

    public function target(array $settings): string
    {
        return $settings['url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        $this->business($hire);
        $page = PublicPage::fetch($hire->settings['url']);
        $assessment = $this->inspectPage($hire, $page);
        $findings = $assessment['issues'];
        $score = $assessment['score'].'/100';
        $previous = LastReport::before($hire, $item);
        $last = collect($previous['metrics'] ?? [])->firstWhere('label', 'Page score');
        $summary = $last ? "The page score was {$last['value']} on the previous check and is now {$score}." : "This page scored {$score} on the source checks.";
        if ($last) {
            // Stored reports also contain connection and knowledge findings. Only
            // page checks performed in this audit can establish a change here.
            $checked = array_intersect_key(self::PAGE_CHECKS, array_flip($assessment['checks']));
            $prior = array_intersect(array_column($previous['findings'] ?? [], 'title'), $checked);
            $current = array_intersect(array_column($findings, 'title'), $checked);
            $removed = array_diff($prior, $current);
            $added = array_diff($current, $prior);
            if ($removed) {
                $summary .= ' These checks no longer raise concerns about '.strtolower(implode(', ', $removed)).'.';
            }
            if ($added) {
                $summary .= ' Review the new findings on '.strtolower(implode(', ', $added)).'.';
            }
        }
        $summary .= ' Google indexing remains unverified. The score covers the supplied HTML only.';

        $report = [
            'title' => $item->action === 'recheck' ? 'SEO recheck' : 'SEO audit',
            'summary' => $summary,
            'metrics' => [
                ['label' => 'Page score', 'value' => $score],
                ['label' => 'Critical findings', 'value' => (string) count(array_filter($findings, fn ($f) => $f['severity'] === 'critical'))],
                ['label' => 'H1 headings', 'value' => (string) $assessment['headings']],
                ['label' => 'Images missing alt', 'value' => (string) $assessment['missing_alt']],
            ],
            'findings' => array_map(static fn ($finding) => array_diff_key($finding, ['code' => true]), $findings),
        ];

        return empty($hire->settings['invited']) ? $report
            : app(ReportKnowledge::class)->apply($hire, $report, ['own' => $assessment['headings_text'] ?? []]);
    }

    /** Include only a dated summary in the assigned SEO Auditor's usual work report. */
    public function withHubPerformance(AgentHire $hire, array $report): array
    {
        $snapshot = app(HubSearchMonitor::class)->latest($hire);
        if (! $snapshot || ! $snapshot['total']) {
            return $report;
        }
        $rows = collect($snapshot['rows']);
        $indexed = $rows->where('indexing', 'indexed')->count();
        $excluded = $rows->where('indexing', 'excluded')->count();
        $lost = $rows->where('previous.indexing', 'indexed')->where('indexing', 'excluded')->count();
        $missing = $rows->count() - $indexed - $excluded;
        $positions = $rows->whereNotNull('position');
        $weight = $positions->sum('impressions');
        $metrics = ['Indexed articles' => $indexed + $excluded > 0 ? $indexed.' of '.$rows->count() : null, 'Unconfirmed articles' => $missing,
            'Average position' => $weight ? round($positions->sum(fn ($row) => $row['impressions'] * $row['position']) / $weight, 2) : null];
        foreach (['impressions' => 'Impressions', 'clicks' => 'Google clicks', 'sessions' => 'Organic landing sessions'] as $key => $label) {
            $measured = $rows->whereNotNull($key);
            $metrics[$label] = $measured->isEmpty() ? null : $measured->sum($key);
        }
        foreach ($metrics as $label => $value) {
            $report['metrics'][] = ['label' => 'Knowledge Hub · '.$label, 'value' => $value === null ? 'No data' : (string) $value];
        }
        $date = substr($snapshot['checked_at'], 0, 10);
        $report['summary'] .= " Knowledge Hub indexing checked on {$date} UTC. Search Console and GA4 article figures cover {$snapshot['start']} to {$snapshot['end']} and include reported pages only.";
        $incomplete = $snapshot['status'] !== 'complete' || $missing;
        if ($incomplete || $excluded) {
            $report['findings'][] = ['title' => 'Knowledge Hub index coverage', 'severity' => 'warning',
                'detail' => ($indexed + $excluded > 0 ? "{$excluded} articles outside the index, {$missing} unconfirmed." : "Indexing remains unconfirmed for all {$missing} articles.")
                    .($lost ? " Google previously indexed {$lost} of the excluded articles last week." : ''),
                'recommendation' => $incomplete
                    ? 'Review incomplete checks in the Knowledge Hub before comparing performance.'
                    : 'Check the inspection reasons in the Knowledge Hub. Prioritise pages that lost indexing. Allow recently submitted pages time for discovery.'];
        }

        return $report;
    }

    private function business(AgentHire $hire): Customer
    {
        $customer = $hire->customer;
        if (! $customer instanceof Customer) {
            throw new WorkUnavailable('missing_business', 'This business is no longer available for an audit.');
        }

        return $customer;
    }

    /** Only codes in checks have been verified well enough to close a previous issue. */
    public function inspectPage(AgentHire $hire, PublicPage $page): array
    {
        $customer = $this->business($hire);
        $monitored = ! empty($hire->settings['monitor']);
        $source = $this->sourceChecks(new SeoAuditService($customer), $page, $monitored, ! empty($hire->settings['invited']));
        $signals = SeoIndexability::google($customer, $page->url, $monitored && ($hire->settings['search_console'] ?? false));

        return [
            ...$source,
            'issues' => array_merge($source['issues'], $signals['issues']),
            'checks' => array_merge(array_keys(self::PAGE_CHECKS), $signals['checks']),
            'indexing' => $signals['indexing'],
            'clicks' => $signals['clicks'],
            'impressions' => $signals['impressions'],
        ];
    }

    /** Check an unpublished document locally, without a website fetch, customer or Google connection. */
    public function reviewDraft(PublicPage $page): array
    {
        return $this->sourceChecks(app(SeoAuditService::class), $page, true, false);
    }

    private function sourceChecks(SeoAuditService $engine, PublicPage $page, bool $monitored, bool $invited): array
    {
        $document = $page->readableDocument();
        $url = $page->url;
        $audit = $engine->assessPage($page->html, $url, [
            'is_https' => str_starts_with(strtolower($url), 'https://'),
        ]);

        $details = $audit['details'];
        $findings = [];
        if (SeoIndexability::restricted($page, $document)) {
            $findings[] = [
                'code' => 'indexing_restriction',
                'title' => self::PAGE_CHECKS['indexing_restriction'], 'severity' => 'critical',
                'detail' => 'A response header or robots meta tag asks crawlers to exclude this page.',
                'recommendation' => 'If this page should appear in search, remove the exclusion and check the published page again.',
            ];
        }
        // A title inside a graphic cannot satisfy the document title check.
        $titleCount = $monitored ? $document->filter('head > title')->count() : 1;
        if ($titleCount !== 1) {
            $findings[] = [
                'code' => 'page_title', 'title' => self::PAGE_CHECKS['page_title'], 'severity' => $titleCount ? 'warning' : 'critical',
                'detail' => $titleCount ? 'The page head contains more than one title.' : 'Missing page title tag',
                'recommendation' => 'Add one distinctive title to the page head describing the service and business.',
            ];
        }
        foreach (['critical', 'warning', 'info'] as $severity) {
            foreach ($audit['issues'] as $issue) {
                if ($issue['severity'] !== $severity) {
                    continue;
                }
                $finding = $this->finding($issue, $details, $monitored);
                if (($monitored && $finding['code'] === 'canonical') || ($titleCount !== 1 && $finding['code'] === 'page_title')) {
                    continue;
                }
                $findings[] = $finding;
            }
        }
        if (! $details['schema']['has_schema']) {
            $findings[] = [
                'code' => 'structured_data', 'title' => self::PAGE_CHECKS['structured_data'], 'severity' => 'info',
                'detail' => 'No JSON-LD type was found in the page source.',
                'recommendation' => 'Where applicable, add structured data matching the visible business, service or product details.',
            ];
        }

        if ($monitored && ($canonical = SeoIndexability::canonicalIssue($page, $document))) {
            $findings[] = $canonical;
        }

        return [
            'score' => (int) $audit['score'],
            ...($invited && ! $monitored ? ['headings_text' => [
                Str::limit($document->filter('head title')->first()->text(''), 250),
                Str::limit($document->filter('h1')->first()->text(''), 250),
            ]] : []),
            'headings' => $details['headings']['h1_count'],
            'missing_alt' => $details['images']['missing_alt_count'],
            'issues' => $findings,
        ];
    }

    private function finding(array $issue, array $details, bool $monitored): array
    {
        $meta = $details['meta'];
        $message = $issue['message'];
        [$code, $recommendation] = match ($issue['category']) {
            'meta' => match (true) {
                str_contains($message, 'canonical') => ['canonical', 'Declare the preferred public URL in one canonical link in the page head.'],
                str_contains($message, 'description') => ['search_description', 'Write a concise description of the offer and how to take the next step.'],
                default => ['page_title', 'Write a distinctive page title that names the service and business in roughly 30–60 characters.'],
            },
            'mobile' => ['mobile_viewport', 'Include a viewport declaration with width=device-width and initial-scale=1.'],
            'headings' => str_contains($message, 'hierarchy')
                ? ['heading_order', 'Use H2 for sections under the main heading, then H3 for subsections.']
                : ['main_heading', 'Use one clear H1 that describes what visitors can do here.'],
            'images' => ['image_descriptions', 'Describe informative images and use an empty alt attribute for decorative images.'],
            'links' => ['internal_navigation', 'Link to relevant services or the next step using descriptive anchor text.'],
            'security' => ['https', 'Serve this page over HTTPS and update links to use the secure address.'],
            'content' => str_contains($message, 'Thin content')
                ? ['page_depth', 'Check that the page answers practical questions about the offer, eligibility and next steps.']
                : ['topic_clarity', 'Name the main service naturally in the title, heading and opening text.'],
            default => ['social_preview', 'Add accurate Open Graph title, description and image tags for link previews.'],
        };
        $title = self::PAGE_CHECKS[$code];
        $detail = match ($code) {
            'page_title' => ! $monitored && $meta['title'] ? $message.'. Current title is “'.Str::limit($meta['title'], 100).'”.' : $message,
            'page_depth' => "The source contains {$details['content']['word_count']} words of three or more letters.",
            default => $message,
        };

        return compact('code', 'title', 'detail', 'recommendation') + ['severity' => $issue['severity']];
    }
}
