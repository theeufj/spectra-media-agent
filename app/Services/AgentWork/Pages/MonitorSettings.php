<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Models\Customer;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\DomCrawler\Crawler;

final class MonitorSettings
{
    public static function validate(array $input, string $role): array
    {
        $common = Validator::make($input, [
            'url' => PublicPage::rules(),
            'monitor' => ['required', 'accepted'],
            'paths' => ['nullable', 'string', 'max:5000'],
            'page_limit' => ['sometimes', 'integer', 'between:1,20'],
            'monitor_frequency' => ['sometimes', 'in:daily,weekly'],
            'rendered' => ['sometimes', 'boolean'],
            'search_console' => ['sometimes', 'boolean'],
            'managed_gtm' => ['sometimes', 'boolean'],
        ])->validate();
        $url = new Uri($common['url']);
        if ($url->getPort() || $url->getQuery() !== '' || $url->getFragment() !== '' || ! self::safePath($url->getPath() ?: '/')) {
            throw ValidationException::withMessages(['url' => 'Use a public page without a query, fragment, custom port or encoded path.']);
        }
        if ($url->getPath() === '') {
            $url = $url->withPath('/');
        }
        $paths = array_values(array_unique(array_filter(array_map('trim', explode("\n", $common['paths'] ?? '')), static fn (string $line) => $line !== '')));
        foreach ($paths as $path) {
            $prefix = str_ends_with($path, '/*');
            if (! self::safePath($prefix ? substr($path, 0, -1) : $path)) {
                throw ValidationException::withMessages(['paths' => 'Use one public path per line, such as /contact or /services/*. Exclude queries, encoded paths and account actions.']);
            }
        }
        $settings = [
            'url' => (string) $url, 'monitor' => true, 'paths' => implode("\n", $paths),
            'page_limit' => (int) ($common['page_limit'] ?? 10),
            'monitor_frequency' => $common['monitor_frequency'] ?? 'weekly',
        ];
        if (count($paths) > 40 || count(self::seeds($settings)) > $settings['page_limit']) {
            throw ValidationException::withMessages(['paths' => 'The starting page and exact paths must fit the page limit. Use at most 40 path rules.']);
        }
        if ($role === 'seo_auditor') {
            return $settings + ['rendered' => (bool) ($common['rendered'] ?? false), 'search_console' => (bool) ($common['search_console'] ?? false)];
        }
        $tag = TagJourney::settings($input);
        $managed = (bool) ($common['managed_gtm'] ?? false);
        if ($managed && ! str_starts_with($tag['container_id'] ?? '', 'GTM-')) {
            throw ValidationException::withMessages(['container_id' => 'Enter the GTM container ID assigned to this business for managed review.']);
        }

        return $settings + ['managed_gtm' => $managed] + $tag;
    }

    /** These optional checks belong to the approved website, never to an imported grant. */
    public static function ownerOptions(AgentHire $hire): array
    {
        return $hire->monitored() && $hire->usesOwnerSetup()
            ? array_intersect_key($hire->settings, array_flip([
                'monitor', 'paths', 'page_limit', 'monitor_frequency', 'event_name', 'destination', 'required_fields',
                'value_cents', 'container_id', 'managed_gtm', 'search_console', 'rendered',
            ])) : [];
    }

    public static function matches(Customer $business, string $url): bool
    {
        $host = parse_url($business->website ?? '', PHP_URL_HOST);

        return $host && strcasecmp($host, (string) parse_url($url, PHP_URL_HOST)) === 0;
    }

    public static function scope(AgentHire $hire): string
    {
        $settings = $hire->settings;
        unset($settings['monitor_frequency'], $settings['page_limit'], $settings['tool_ids'], $settings['source_ids']);
        ksort($settings);

        return hash('sha256', json_encode($settings, JSON_THROW_ON_ERROR));
    }

    private static function safePath(string $path): bool
    {
        return strlen($path) <= 512 && preg_match('~^/[a-zA-Z0-9_./-]*$~D', $path)
            && ! str_contains($path, '//')
            && ! preg_match('~(?:^|/)(?:\.{1,2}|admin|wp-admin|login|logout|log-out|signout|sign-out|delete|remove|unsubscribe|cart|add-to-cart|pay|purchase|account|api)(?:/|$)~i', $path)
            && ! preg_match('~\.(?:jpg|jpeg|webp|ico|gif|png|svg|mp4|mp3|pdf|zip|css|js|xml|json)$~i', $path);
    }

    public static function seeds(array $settings): array
    {
        $urls = [$settings['url']];
        foreach (explode("\n", $settings['paths']) as $path) {
            if ($path !== '' && ! str_ends_with($path, '/*')) {
                $urls[] = (string) (new Uri($settings['url']))->withPath($path);
            }
        }

        return array_values(array_unique($urls));
    }

    /** Resolve only public, query-free GET destinations inside the approved origin and path rules. */
    public static function links(PublicPage $page, array $settings): array
    {
        $base = new Uri($page->url);
        $origin = new Uri($settings['url']);
        // getForAgent accepts a canonical HTTPS upgrade. Resolve links on
        // the resulting origin even if the document sets a different base.
        if ($base->getScheme() === 'https' && $origin->getScheme() === 'http') {
            $origin = $origin->withScheme('https');
        }
        $doc = new Crawler($page->html);
        $rules = explode("\n", $settings['paths']);
        $urls = [];
        $baseHref = $doc->filter('base[href]')->first()->attr('href', '');
        if ($baseHref !== '') {
            try {
                $base = UriResolver::resolve($base, new Uri($baseHref));
            } catch (\InvalidArgumentException) {
                return [];
            }
        }

        foreach ($doc->filter('a[href]')->slice(0, 500) as $anchor) {
            if (! $anchor instanceof \DOMElement || $anchor->hasAttribute('download')) {
                continue;
            }
            $href = trim($anchor->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#') || strlen($href) > 2048 || str_contains($href, '\\')) {
                continue;
            }
            try {
                $to = UriResolver::resolve($base, new Uri($href))->withFragment('');
            } catch (\InvalidArgumentException) {
                continue;
            }
            $path = $to->getPath() ?: '/';
            if ($to->getAuthority() !== $origin->getAuthority() || $to->getScheme() !== $origin->getScheme()
                || $to->getQuery() !== '' || ! self::safePath($path)) {
                continue;
            }
            foreach ($rules as $rule) {
                if ($path === $rule || (str_ends_with($rule, '/*') && str_starts_with($path, substr($rule, 0, -1)))) {
                    $urls[(string) $to->withPath($path)] = true;
                    break;
                }
            }
            if (count($urls) >= 60) {
                break;
            }
        }

        return array_keys($urls);
    }

    public static function template(string $url): string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $parts = explode('/', $path);
        if (count($parts) <= 1) {
            return '/'.$path;
        }
        array_pop($parts);

        return '/'.implode('/', $parts).'/*';
    }
}
