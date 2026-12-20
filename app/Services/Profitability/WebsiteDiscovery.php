<?php

namespace App\Services\Profitability;

use App\Services\Crawling\PublicWebsiteFetcher;
use Dom\HTMLDocument;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/** Read the supplied page first. Only follow relevant links if details are missing. */
final class WebsiteDiscovery
{
    public function __construct(
        private readonly PublicWebsiteFetcher $fetcher,
        private readonly WebsiteInsights $insights,
        private readonly WebsitePageEvidence $evidence,
    ) {}

    public static function address(mixed $website): ?string
    {
        if (! is_string($website) || strlen($website) > 2048) {
            return null;
        }
        $url = preg_split('/[?#]/', trim($website), 2)[0];
        if (! str_contains($url, '://')) {
            $url = 'https://'.ltrim($url, '/');
        }
        if (! filter_var($url, FILTER_VALIDATE_URL) || strlen($url) > 255 || str_contains($url, '\\')
            || ! in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['https', 'http'], true)) {
            return null;
        }

        return $url;
    }

    /** @return array{business: ?string, products: list<string>, services: list<string>, locations: list<string>, page: array}|null */
    public function lookup(mixed $website): ?array
    {
        $url = self::address($website);
        if (! $url) {
            return null;
        }

        $deadline = microtime(true) + 12;
        $page = $this->read($url, $deadline);
        if (! $page) {
            return null;
        }
        $result = $page['suggestions'];
        $document = trim($page['html']) === '' ? null : HTMLDocument::createFromString($page['html'], LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
        $links = $this->relatedPages($page['url'], $document, $result);
        $result['page'] = $this->evidence->extract($document, $result);
        foreach ($links as $group => $link) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $extra = $this->read($link, $deadline);
            if (! $extra || ! $this->sameSite($page['url'], $extra['url'])) {
                continue;
            }
            // Don't mistake a contact form or privacy text for an offer.
            foreach ($group === 'locations' ? ['locations'] : ['products', 'services'] as $field) {
                if (! $result[$field]) {
                    $result[$field] = $extra['suggestions'][$field];
                }
            }
        }

        return $result;
    }

    private function read(string $url, float $deadline): ?array
    {
        try {
            $response = $this->fetcher->getForInsights($url, $deadline - microtime(true));
            $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
            if (! $response->successful() || ! in_array($type, ['text/html', 'application/xhtml+xml'], true)) {
                return null;
            }
            $body = substr($response->body(), 0, 1500000);
            $canonical = (string) $response->effectiveUri() ?: $url;

            return ['html' => $body, 'url' => $canonical, 'suggestions' => $this->insights->extract($body)];
        } catch (\Throwable) {
            // Unreachable sites and non-public redirects are ordinary input
            // failures. Never return remote bodies or URLs in error messages.
            return null;
        }
    }

    /** At most one contact/locations page and one catalogue. Never guess URLs. */
    private function relatedPages(string $url, ?HTMLDocument $page, array $found): array
    {
        if (! $page || ($found['locations'] && ($found['products'] || $found['services']))) {
            return [];
        }
        $links = [];
        foreach ($page->querySelectorAll('a[href]') as $anchor) {
            $text = trim($anchor->textContent);
            $href = trim($anchor->getAttribute('href') ?? '');
            if ($href === '' || $href[0] === '#' || strlen($href) > 255) {
                continue;
            }
            try {
                $target = UriResolver::resolve(new Uri($url), new Uri($href))->withQuery('')->withFragment('');
            } catch (\InvalidArgumentException) {
                continue;
            }
            $link = (string) $target;
            if (! in_array($target->getScheme(), ['http', 'https'], true) || $target->getUserInfo() !== ''
                || ! $this->sameSite($url, $link) || rtrim($link, '/') === rtrim($url, '/')) {
                continue;
            }
            if (! $found['locations'] && preg_match('/^(?:locations?|our locations|service areas?|areas we serve|where we work|contact(?: us)?)$/i', $text)) {
                $links['locations'] ??= $link;
            }
            if (! $found['products'] && ! $found['services'] && preg_match('/^(?:(?:our )?(?:services|products)|what we do)$/i', $text)) {
                $links['offers'] ??= $link;
            }
        }

        return array_unique($links);
    }

    private function sameSite(string $a, string $b): bool
    {
        $host = static fn (string $url) => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));

        return $host($a) === $host($b);
    }
}
