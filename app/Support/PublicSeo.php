<?php

namespace App\Support;

use Illuminate\Http\Request;

/** The canonical identity and crawl policy of the public marketing surface. */
class PublicSeo
{
    public static function sharedUrl(string $path): string
    {
        return 'https://'.config('public_seo.shared_host').'/'.ltrim($path, '/');
    }

    public static function normalizedHost(Request $request): string
    {
        return strtolower((string) preg_replace('/^www\./i', '', $request->getHost()));
    }

    public static function isPublicHost(Request $request): bool
    {
        $tenant = config('tenants')[self::normalizedHost($request)] ?? null;

        return is_array($tenant) && isset($tenant['key']);
    }

    /** @return array<string, string> Local guide paths that moved to the original publisher. */
    public static function guideRedirects(Request $request): array
    {
        if (self::normalizedHost($request) !== 'realpropertyads.com') {
            return [];
        }

        // These articles have a single publisher. The property site links to
        // the original article instead of producing another copy at launch.
        $paths = [
            '/blog/understanding-roas',
            '/blog/google-ads-small-budget-test',
            '/blog/true-cost-of-managing-google-ads-yourself',
            '/blog/google-ads-for-local-businesses',
            '/blog/ai-google-ads-manager-vs-agency',
            '/blog/google-ads-for-plumbers',
            '/blog/google-ads-for-electricians',
            '/blog/google-ads-for-dentists',
        ];

        return array_combine($paths, array_map(self::sharedUrl(...), $paths));
    }

    public static function canonicalUrl(Request $request): string
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');
        $host = in_array($path, config('public_seo.tenant_specific_paths'), true) && self::isPublicHost($request)
            ? self::normalizedHost($request)
            : config('public_seo.shared_host');

        // Pagination has distinct links/content. Filter combinations remain
        // self-canonical but are noindexed, instead of creating search pages.
        $query = [];
        if ($path === '/blog') {
            $page = $request->query('page');
            if (is_scalar($page) && filter_var($page, FILTER_VALIDATE_INT) && (int) $page > 1) {
                $query['page'] = (int) $page;
            }
            $category = $request->query('category');
            if (is_string($category) && $category !== '' && $category !== 'All') {
                $query['category'] = $category;
            }
        }

        return 'https://'.$host.$path.($query ? '?'.http_build_query($query) : '');
    }

    public static function isPublicPage(Request $request): bool
    {
        $path = '/'.ltrim($request->getPathInfo(), '/');

        return array_key_exists($path, config('public_seo.pages')) || $request->is('blog/*');
    }

    public static function robots(Request $request): ?string
    {
        if (! self::isPublicHost($request) || ! self::isPublicPage($request)) {
            return 'noindex, nofollow';
        }

        if ($request->is('blog') && $request->filled('category') && $request->query('category') !== 'All') {
            return 'noindex, follow';
        }

        return null;
    }
}
