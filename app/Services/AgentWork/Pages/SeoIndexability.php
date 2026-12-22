<?php

namespace App\Services\AgentWork\Pages;

use App\Models\Customer;
use App\Services\SEO\SearchConsoleService;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\UriInterface;
use Symfony\Component\DomCrawler\Crawler;

/** Keep live markup checks independent of Google's last indexed copy. */
final class SeoIndexability
{
    public static function restricted(PublicPage $page, Crawler $document): bool
    {
        $directives = [$page->robots];
        foreach ($document->filter('meta[name]') as $tag) {
            if ($tag instanceof \DOMElement && in_array(strtolower(trim($tag->getAttribute('name'))), ['robots', 'googlebot'], true)) {
                $directives[] = $tag->getAttribute('content');
            }
        }

        return (bool) preg_match('/\b(noindex|none)\b/i', implode(' ', $directives));
    }

    public static function canonicalIssue(PublicPage $page, Crawler $document): ?array
    {
        $links = [];
        foreach ($document->filter('head link[rel]') as $link) {
            if ($link instanceof \DOMElement && preg_match('/(?:^|\s)canonical(?:$|\s)/i', $link->getAttribute('rel'))) {
                $links[] = trim($link->getAttribute('href'));
            }
        }

        $problem = match (true) {
            $links === [] => 'The page head is missing a canonical link.',
            count($links) > 1 => 'The page head contains more than one canonical link.',
            default => self::canonicalProblem($page->url, $links[0], $document->filter('base[href]')->first()->attr('href', '')),
        };
        if ($problem === null) {
            return null;
        }

        return [
            'code' => 'canonical', 'title' => 'Canonical URL', 'severity' => 'warning',
            'detail' => $problem,
            'recommendation' => 'Confirm the preferred page. Use one canonical link in the head and align internal links and sitemap entries with it.',
        ];
    }

    /** Resolve relative URLs without fetching another page or disclosing query strings. */
    private static function canonicalProblem(string $url, string $href, string $base): ?string
    {
        $invalid = 'The canonical link does not identify a usable web page.';
        if ($href === '' || preg_match('/[\x00-\x20\\\\#]/', $href)) {
            return $invalid;
        }
        try {
            $current = new Uri($url);
            $root = $base === '' ? $current : UriResolver::resolve($current, new Uri($base));
            $target = UriResolver::resolve($root, new Uri($href));
            if (! in_array($target->getScheme(), ['http', 'https'], true) || $target->getHost() === '' || $target->getUserInfo() !== '') {
                return $invalid;
            }
            if ($target->getHost() !== $current->getHost()) {
                return 'The declared canonical points to another host. Check whether that consolidation is intentional.';
            }

            return self::sameUrl($current, $target) ? null : 'The canonical names a different URL. Check whether this page should be consolidated there.';
        } catch (\InvalidArgumentException) {
            return $invalid;
        }
    }

    private static function sameUrl(UriInterface $a, UriInterface $b): bool
    {
        return (string) $a->withPath($a->getPath() ?: '/') === (string) $b->withPath($b->getPath() ?: '/');
    }

    public static function google(Customer $business, string $url, bool $enabled): array
    {
        $unknown = ['issues' => [], 'checks' => [], 'indexing' => 'Unknown', 'clicks' => null, 'impressions' => null];
        if (! $enabled) {
            return $unknown;
        }

        $result = app(SearchConsoleService::class)->pageSignals($business, $url);
        if (! in_array($result['verdict'] ?? '', ['PASS', 'FAIL', 'NEUTRAL'], true)) {
            return $unknown;
        }
        $issues = [];
        $checks = ['google_indexed'];
        $indexed = $result['verdict'] === 'PASS';
        if (! $indexed) {
            $issues[] = [
                'code' => 'google_indexed', 'title' => 'Page outside Google’s index', 'severity' => 'warning',
                'detail' => 'Google’s last inspection excludes this URL. Its indexed copy may be older than the live page.',
                'recommendation' => 'Confirm the page should appear in search. Check robots rules, canonical links and access, then retest after Google recrawls.',
            ];
        }

        $canonical = $result['google_canonical'] ?? null;
        if (is_string($canonical) && filter_var($canonical, FILTER_VALIDATE_URL) && in_array(parse_url($canonical, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $checks[] = 'google_canonical';
            if (! self::sameUrl(new Uri($url), new Uri($canonical))) {
                $issues[] = [
                    'code' => 'google_canonical', 'title' => 'Google selected a different canonical', 'severity' => 'warning',
                    'detail' => 'Google selected another address for this page on its last crawl.',
                    'recommendation' => 'Verify the preferred address in Search Console and check for conflicting sitemap, link and redirect signals.',
                ];
            }
        }

        return [
            'issues' => $issues, 'checks' => $checks, 'indexing' => $indexed ? 'Indexed' : 'Not indexed',
            'clicks' => $result['clicks'], 'impressions' => $result['impressions'],
        ];
    }
}
