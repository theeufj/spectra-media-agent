<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\CompetitorAnalyst;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\Pages\SeoIndexability;
use App\Services\AgentWork\TagManager;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Crawling\WebsiteRenderer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Only visit approved pages. Findings and page text never supply a target or a browser action. */
final readonly class PageFollowUp
{
    private const ACTIONS = ['tag_manager' => 'inspect', 'seo_auditor' => 'audit', 'competitor_analyst' => 'compare'];

    private const TASKS = [
        'tag_manager' => [
            'check_installation' => 'Compare the page source and isolated browser with the connected container. Check consent if a test journey is configured.',
            'verify_event' => 'Check the tag loader and run the configured synthetic event test with delivery blocked.',
            'consent_denied' => 'Retest denied consent against a positive control in an isolated browser. All measurement requests are intercepted.',
            'duplicate_tags' => 'Look for duplicate tag scripts and test repeat events if a test journey is configured.',
        ],
        'seo_auditor' => [
            'search_snippet' => 'Check public markup, read page totals from the connected Search Console property if available and draft a search snippet.',
            'indexing_restriction' => 'Recheck the page’s indexing directives and canonical link without changing them.',
        ],
        'competitor_analyst' => [
            'positioning_review' => 'Compare the two approved pages in isolation and check which messaging gaps still appear.',
            'competitor_baseline' => 'Recheck both approved pages and establish which offer and enquiry signals can be compared.',
        ],
    ];

    public function __construct(
        private WebsiteRenderer $renderer,
        private TagManager $tags,
        private AgentTools $tools,
        private GoogleToolReader $google,
        private CompetitorAnalyst $competitor,
    ) {}

    public static function keys(string $role): array
    {
        return array_keys(self::TASKS[$role] ?? []);
    }

    public static function describe(string $role, string $key): ?string
    {
        return self::TASKS[$role][$key] ?? null;
    }

    public function run(AgentHire $hire, AgentWorkItem $item, string $key, array $report, array $automation = []): array
    {
        $url = $hire->settings['url'] ?? '';
        $rival = $hire->role === 'competitor_analyst' ? ($hire->settings['competitor_url'] ?? '') : null;
        if (! self::describe($hire->role, $key) || self::ACTIONS[$hire->role] !== $item->action
            || $item->customer_id !== $hire->customer_id || $item->agent_hire_id !== $hire->id
            || $item->scope_version !== $hire->scope_version || $hire->status !== 'active'
            || $item->target !== ($rival === null ? $url : $url.' vs '.$rival)) {
            throw new WorkUnavailable('access_changed', 'Review the current assignment before starting this check.');
        }

        try {
            // Reuse monitoring exclusions for private paths, account actions and query strings.
            foreach (array_unique([$url, $rival ?? $url]) as $target) {
                MonitorSettings::validate(['monitor' => true, 'url' => $target], 'seo_auditor');
            }

            return match ($hire->role) {
                'tag_manager' => $this->tracking($hire, $url),
                'seo_auditor' => $this->search($hire, $item, $url, $key, $automation),
                'competitor_analyst' => $this->compare($url, $rival, $report),
                default => throw new \LogicException('Unsupported page role.'),
            };
        } catch (ValidationException|WorkUnavailable) {
            return $this->result(false, 'Could not verify the approved pages or tool access.', [],
                'Check the assigned public URLs and source permissions before repeating the check.');
        }
    }

    private function grant(AgentHire $hire, string $tool): ?AgentToolGrant
    {
        $id = $hire->settings['tool_ids'][$tool] ?? null;
        if (! $id) {
            return null;
        }

        $business = $hire->customer;
        $grant = $business instanceof Customer ? ($this->tools->forHire($hire, $business)[$tool] ?? null) : null;
        if (! $grant || $grant->id !== $id) {
            throw new WorkUnavailable('access_changed', 'The approved source is no longer available.');
        }

        return $grant;
    }

    private function tracking(AgentHire $hire, string $url): array
    {
        $evidence = [];
        $probe = clone $hire;
        if ($grant = $this->grant($hire, 'gtm')) {
            $live = $this->google->gtm($grant);
            $evidence[] = "The published container has {$live['tags']} tags, including {$live['paused_tags']} paused.";
            if (! isset($live['public_id'])) {
                return $this->result(false, 'Could not identify the published container.', $evidence, 'Verify the selected container in Tag Manager.');
            }
            $probe->settings = ['container_id' => $live['public_id']] + $hire->settings;
        }
        $page = PublicPage::fetch($url);
        $source = $this->tags->inspectPage($probe, $page, $url);
        $evidence[] = $this->scripts('Page source', $source, $probe);
        if ($source['runtime_tested']) {
            // Only expose fixed issue labels. The raw runtime string contains event and destination identifiers.
            $issues = array_filter($source['issues'], static fn ($issue) => ! in_array($issue['code'],
                ['tag_installation', 'tag_duplicates', 'tag_multiple_ids', 'tag_fallback'], true));
            $evidence[] = $issues ? 'Detected '.implode(', ', array_column($issues, 'title')).'.'
                : 'Completion and repeat each attempted one request. Abandonment and denied consent attempted none.';
            $testedConsent = in_array('tag_consent', $source['checks'], true);
            if (! $testedConsent) {
                $evidence[] = 'Denied consent remains unverified because the allowed scenario did not deliver a positive control.';
            }
            $evidence[] = 'The browser intercepted requests. Live receipt remains unverified.';

            return $this->result($testedConsent, 'Ran the four isolated consent and event scenarios.', $evidence,
                $issues ? reset($issues)['recommendation'] : 'Confirm receipt of one authorised test event in GA4 DebugView.');
        }

        if (! empty($probe->settings['event_name'])) {
            $runtime = collect($source['issues'])->firstWhere('code', 'tag_runtime');

            return $this->result(false, 'The configured browser test could not complete.', $evidence,
                $runtime['recommendation'] ?? 'Verify the configured journey on the approved start page.');
        }

        $rendered = $this->render($page->url);
        if ($rendered) {
            $evidence[] = $this->scripts('Rendered page before interaction', $this->tags->inspectPage($probe, $rendered), $probe);
        } else {
            $evidence[] = 'The isolated page render was unavailable.';
        }

        return $this->result(false, 'Checked installation. Consent and event delivery remain unverified.', $evidence,
            'Configure the test event, GA4 destination and siteToSpendTagTest hook, or verify both consent choices in Tag Assistant.');
    }

    private function scripts(string $label, array $check, AgentHire $hire): string
    {
        $subject = empty($hire->settings['container_id']) ? 'a Google tag script' : 'the expected container script';
        $codes = array_column($check['issues'], 'code');
        $match = in_array('tag_installation', $codes, true) ? 'did not find' : 'found';

        return "{$label} check {$match} {$subject}.".(in_array('tag_duplicates', $codes, true) ? ' Repeated script IDs found.' : '');
    }

    private function search(AgentHire $hire, AgentWorkItem $item, string $url, string $key, array $automation): array
    {
        $page = PublicPage::fetch($url);
        $doc = $page->readableDocument();
        $restricted = SeoIndexability::restricted($page, $doc);
        $canonical = SeoIndexability::canonicalIssue($page, $doc);
        $evidence = [
            $restricted ? 'A robots directive excludes this page.' : 'No exclusion found in the robots header or HTML.',
            $canonical['detail'] ?? 'The canonical link matches the page.',
            'Live markup alone cannot establish indexing.',
        ];
        if ($restricted || $key === 'indexing_restriction') {
            return $this->result(! $restricted, 'Checked indexing directives and the canonical link.', $evidence,
                $restricted ? 'Confirm whether this page should be public before removing any exclusion.' : 'Verify Google’s indexed copy in Search Console.');
        }

        if ($grant = $this->grant($hire, 'search_console')) {
            $business = $hire->customer;
            if (! $business instanceof Customer) {
                throw new WorkUnavailable('access_changed', 'Check access to the business website.');
            }
            $check = WebsiteCheck::saved($business, $grant);
            if ($check && $check['status'] !== 'matched') {
                $warning = WebsiteCheck::warning('search_console', $check['status']);
                if ($check['status'] === 'mismatch') {
                    return $this->result(false, $warning['detail'], $evidence, $warning['recommendation']);
                }
                $evidence[] = $warning['detail'];
            }
            // Match the source report's seven closed days, even for a delayed approval.
            $day = ($item->getAttribute('started_at') ?? $item->getAttribute('finished_at'))->setTimezone($hire->timezone);
            $start = $day->subWeek()->toDateString();
            $end = $day->subDay()->toDateString();
            try {
                $totals = $this->google->searchConsole($grant, $start, $end, $url);
                $evidence[] = "Search Console for this exact page, {$start} to {$end} — {$totals['impressions']} impressions, {$totals['clicks']} clicks, average position {$totals['average_position']}.";
            } catch (WorkUnavailable) {
                $evidence[] = "Page totals were unavailable for {$start} to {$end}. Property totals cannot establish performance for this URL.";
            }
        }

        // Page metadata can describe the offer. Hidden copy, forms and navigation do not belong in a draft.
        foreach ($doc->filter('[hidden], [aria-hidden="true"], form, nav, footer, dialog, textarea, select') as $node) {
            $node->parentNode?->removeChild($node);
        }
        $heading = $this->copy($doc->filter('main h1, article h1')->text('') ?: $doc->filter('h1')->text(''), 65);
        $intro = $doc->filter('main p, article p')->text('') ?: $doc->filter('p')->text('');
        $lead = $this->copy(preg_split('/(?<=[.!?])\s+/u', $intro, 2)[0], 155);
        $brand = $this->copy($doc->filter('meta[property="og:site_name"]')->attr('content', ''), 35);
        $existing = $doc->filter('head title')->text('');
        $description = $doc->filter('meta[name="description"]')->attr('content', '');
        $evidence[] = 'Existing title and description lengths are '.mb_strlen($existing).' and '.mb_strlen($description).' characters.';
        if ($heading === '' || $lead === '' || $heading === $lead) {
            return $this->result(false, 'Insufficient public copy for a grounded search snippet.', $evidence, 'Provide a clear heading and a short public description of the offer.');
        }

        $title = $brand && ! Str::contains($heading, $brand, true) && mb_strlen($heading.' | '.$brand) <= 65 ? $heading.' | '.$brand : $heading;
        if (! BrandRules::allows($title."\n".$lead, $automation)) {
            return $this->result(false, 'The proposed search snippet did not meet the plan’s brand rules.', $evidence,
                'Review the page heading and introduction against the required and blocked phrases before drafting again.');
        }
        $evidence[] = 'Draft title — '.$title;
        $evidence[] = 'Draft description — '.$lead;

        return $this->result(true, 'Prepared an unpublished snippet from the public heading and introduction.', $evidence,
            'Check the page’s leading queries and position in Search Console before approving any copy changes.');
    }

    /** Only short plain public copy may be quoted. No links, contact details or identifiers. */
    private function copy(string $value, int $limit): string
    {
        $value = Str::squish($value);
        if (mb_strlen($value) > $limit || ! preg_match('~^[\pL\pN &’\x27.,!?–-]+$~uD', $value)
            || preg_match('~\b(?:GTM|GT|G|AW)-|\w\.\w|\d(?:[ .-]*\d){6}|[\da-z]{28}~iu', $value)) {
            return '';
        }

        return $value;
    }

    private function compare(string $url, string $rival, array $report): array
    {
        $own = $this->render($url);
        $other = $own ? $this->render($rival) : null;
        if (! $own || ! $other) {
            return $this->result(false, 'Could not render both approved pages in isolation.', [],
                'Check the two public URLs and the isolated renderer. Keep the earlier comparison provisional.');
        }

        $ours = $this->competitor->observations($own);
        $theirs = $this->competitor->observations($other);
        $prior = array_column($report['findings'] ?? [], 'severity', 'title');
        $evidence = $gaps = [];
        foreach (['Headline', 'Offer wording', 'Call to action', 'Search description'] as $name) {
            $gap = ! isset($ours[$name]) && isset($theirs[$name]);
            if ($gap) {
                $gaps[] = strtolower($name);
            }
            $evidence[] = $name.' — business '.(isset($ours[$name]) ? 'present' : 'unseen').', competitor '.(isset($theirs[$name]) ? 'present' : 'unseen').'.'
                .(($prior[$name] ?? null) === 'warning' ? ($gap ? ' Earlier gap reproduced.' : ' Earlier gap not reproduced.') : '');
        }
        $evidence[] = 'Text signals cannot verify offer terms, visibility or conversion impact.';

        return $this->result(true, $gaps ? 'Found differences in rendered markup for '.implode(', ', $gaps).'.' : 'Both pages showed the same signals or the business page showed more.',
            $evidence, $gaps ? 'Test one change to the '.reset($gaps).' using your own verified offer. Hold traffic constant and measure qualified enquiries.'
                : 'Keep the current page as the control and compare qualified enquiries before changing messaging.');
    }

    private function render(string $url): ?PublicPage
    {
        try {
            return PublicPage::fromHtml($this->renderer->agentHtml($url), $url);
        } catch (ConnectionException|\RuntimeException|\InvalidArgumentException) {
            return null;
        }
    }

    private function result(bool $complete, string $summary, array $evidence, string $next): array
    {
        return ['status' => $complete ? 'completed' : 'needs_input', 'summary' => $summary, 'evidence' => $evidence, 'next_step' => $next];
    }
}
