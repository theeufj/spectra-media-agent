<?php

namespace App\Http\Controllers;

use App\Models\LearnArticle;
use App\Services\Commercial\Website;
use App\Services\Learn\KnowledgeHub;
use App\Support\PublicSeo;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class LearnController extends Controller
{
    public function index(Request $request, KnowledgeHub $hub, ?string $section = null): Response
    {
        $topic = $request->query('topic');
        $page = $request->query('page', '1');
        $query = $request->query('q') ?? '';
        abort_unless(is_string($query) && is_string($page) && preg_match('/^[1-9][0-9]{0,5}$/D', $page)
            && ($topic === null || (is_string($topic) && isset(LearnArticle::TOPICS[$topic]))), 404);
        $query = mb_substr(Str::squish($query), 0, 100);
        $page = (int) $page;
        $catalogue = $hub->catalogue();
        abort_if($section !== null && ! $catalogue->contains('section', $section), 404);
        $results = $hub->results($catalogue, $section, $topic, $query);
        $path = route('learn.index', ['section' => $section], false);
        $filters = array_filter(['q' => $query, 'topic' => $topic], fn ($value) => $value !== null && $value !== '');
        $pages = new LengthAwarePaginator($results->forPage($page, 12)->values(), $results->count(), 12, $page, [
            'path' => $path, 'query' => $filters,
        ]);
        abort_if($page > $pages->lastPage(), 404);

        // Keep page one canonical. Every results page must be one link from the Hub.
        $urls = $pages->getUrlRange(1, $pages->lastPage());
        $urls[1] = $path.($filters ? '?'.Arr::query($filters) : '');
        $browseServices = $page === 1 && $query === '' && $topic === null && ($section === null || $section === 'faqs');

        return Inertia::render('Learn/Index', $hub->navigation($catalogue, $section) + [
            'websiteServices' => $this->websiteServices($request),
            'section' => $section, 'topic' => $topic, 'query' => $query,
            'serviceFaqs' => $browseServices ? $catalogue->where('section', 'service-faqs')
                ->map(fn ($entry) => $entry->card($entry->published))->values()->all() : [],
            'items' => $pages->getCollection()->map(fn ($entry) => $entry->card($entry->published))->all(),
            'pagination' => [
                'page' => $page, 'last' => $pages->lastPage(), 'total' => $pages->total(),
                'prev' => $urls[$page - 1] ?? null, 'next' => $urls[$page + 1] ?? null,
                'pages' => array_map(fn ($number, $url) => compact('number', 'url'), array_keys($urls), $urls),
            ],
            'meta' => [
                'title' => (LearnArticle::SECTIONS[$section] ?? 'Knowledge hub').($page > 1 ? " – Page {$page}" : '').' | SiteToSpend',
                'description' => $section === 'service-faqs'
                    ? 'Compare marketing services, from AI integration and ad management to tracking, search, ecommerce and local listings. See what each needs to get started.'
                    : 'Explore practical answers, how-to guides, definitions and business examples for using AI agents with your marketing tools.',
                'canonical' => PublicSeo::sharedUrl($path).($page > 1 ? "?page={$page}" : ''),
                'noindex' => $topic !== null || $query !== '',
            ],
        ]);
    }

    private function websiteServices(Request $request): array
    {
        return ! $request->user() && Website::available($request) ? Website::cards() : [];
    }

    public function show(Request $request, KnowledgeHub $hub, string $section, string $slug): Response
    {
        $catalogue = $hub->catalogue();
        $entry = $catalogue->where('section', $section)->firstWhere('slug', '===', $slug);
        abort_unless($entry instanceof LearnArticle, 404);

        $services = $this->websiteServices($request);

        return Inertia::render('Learn/Show', $hub->navigation($catalogue) + $hub->article($entry, $entry->published) + [
            'websiteServices' => $services,
            'servicePage' => $section === 'service-faqs' ? collect($services)->firstWhere('slug', $slug) : null,
            'related' => $hub->related($catalogue, $entry),
            'explore' => $hub->explore($catalogue, $entry),
        ]);
    }

    public function sitemap(): \Illuminate\Http\Response
    {
        $paths = ['/', '/privacy-policy', '/terms-of-service', '/learn', ...Website::paths()];
        $entries = LearnArticle::live()->orderBy('id')->get(['section', 'slug', 'published_at']);
        foreach ($entries->pluck('section')->unique() as $section) {
            $paths[] = '/learn/'.$section;
        }

        return response()->view('learn.sitemap', compact('paths', 'entries'))->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function robots(): \Illuminate\Http\Response
    {
        return response("User-agent: *\nAllow: /\nSitemap: ".PublicSeo::sharedUrl('/sitemap.xml')."\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
