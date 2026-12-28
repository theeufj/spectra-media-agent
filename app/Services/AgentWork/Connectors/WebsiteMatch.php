<?php

namespace App\Services\AgentWork\Connectors;

use Uri\Rfc3986\Uri;

/** Compare configured websites only. A matching address cannot prove that events are firing. */
final class WebsiteMatch
{
    public static function canCompare(string $website): bool
    {
        return self::host(self::page($website)?->getRawHost()) !== null;
    }

    /** @param list<string|null> $uris Web stream default URIs. A missing value means incomplete evidence. */
    public static function ga4(string $website, array $uris, bool $hasApps = false): array
    {
        $unknown = self::result('unverified', 'The GA4 web stream website could not be confirmed.',
            'Check the web stream URLs before using these totals to assess this website.');
        $site = self::host(self::page($website)?->getRawHost());
        if (! $site || ! $uris) {
            return $unknown;
        }

        $expected = self::withoutWww($site);
        $hosts = [];
        foreach ($uris as $uri) {
            $host = self::host(self::page($uri)?->getRawHost());
            if (! $host) {
                return $unknown;
            }
            $hosts[self::withoutWww($host)] = $host;
        }

        if (isset($hosts[$expected])) {
            if ($hasApps || count($hosts) > 1) {
                $other = $hasApps ? 'app activity' : 'other websites';

                return self::result('mixed', "GA4 includes $site and $other.",
                    'Property totals may combine streams. Choose a dedicated property for website-specific reporting.');
            }

            return self::result('matched', "The GA4 web stream website matches $site.");
        }

        // A subdomain can be a separate storefront. Never guess a common business from a shared suffix.
        foreach ($hosts as $domain => $host) {
            if (str_ends_with($expected, '.'.$domain) || str_ends_with($domain, '.'.$expected)) {
                return self::result('unverified', "GA4 lists a related website ($host). This workspace uses $site.",
                    'Confirm that the stream measures this website before using its totals.');
            }
        }

        $message = count($hosts) > 1
            ? "None of the GA4 web streams match $site."
            : 'GA4 lists '.reset($hosts).". This workspace uses $site.";

        return self::result('mismatch', $message, "Choose a Google Analytics property with a web stream for $site.");
    }

    public static function searchConsole(string $website, string $resource): array
    {
        $unknown = self::result('unverified', 'The Search Console website could not be confirmed.',
            'Check the selected domain or URL prefix before using these search totals.');
        $page = self::page($website);
        $site = self::host($page?->getRawHost());
        if (! $page || ! $site) {
            return $unknown;
        }

        if (str_starts_with($resource, 'sc-domain:')) {
            $host = self::host(substr($resource, strlen('sc-domain:')));
            if (! $host) {
                return $unknown;
            }
            $matches = $site === $host || str_ends_with($site, '.'.$host);
        } else {
            $prefix = self::page($resource);
            $host = self::host($prefix?->getRawHost());
            if (! $prefix || ! $host || $prefix->getQuery() !== null || $prefix->getFragment() !== null) {
                return $unknown;
            }
            $matches = $site === $host && $page->getScheme() === $prefix->getScheme()
                && self::port($page) === self::port($prefix)
                && str_starts_with($page->getPath() ?: '/', $prefix->getPath() ?: '/');
        }

        if ($matches) {
            return self::result('matched', "The Search Console property covers the workspace URL on $site.");
        }

        $message = $host === $site
            ? "The Search Console URL prefix does not cover the workspace URL on $site."
            : "Search Console covers $host. This workspace uses $site.";

        return self::result('mismatch', $message, 'Choose a Search Console domain or URL prefix that covers the full workspace URL.');
    }

    private static function page(mixed $value): ?Uri
    {
        $uri = is_string($value) && strlen($value) <= 2048 ? Uri::parse($value) : null;

        return $uri && in_array($uri->getScheme(), ['https', 'http'], true)
            && $uri->getUserInfo() === null && self::port($uri) >= 1 && self::port($uri) <= 65535 ? $uri : null;
    }

    private static function port(Uri $page): int
    {
        return $page->getPort() ?? ($page->getScheme() === 'https' ? 443 : 80);
    }

    /** Only bounded DNS names can appear in a finding. Never echo a path or provider response. */
    private static function host(?string $host): ?string
    {
        if (! $host || strlen($host) > 180 || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));

        return preg_match('/\.[a-z]{2,}$/D', $host) ? $host : null;
    }

    private static function withoutWww(string $host): string
    {
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private static function result(string $status, string $message, string $recommendation = ''): array
    {
        return compact('status', 'message', 'recommendation');
    }
}
