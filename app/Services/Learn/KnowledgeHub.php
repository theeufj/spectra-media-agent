<?php

namespace App\Services\Learn;

use App\Models\LearnArticle;
use App\Support\PublicSeo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class KnowledgeHub
{
    /** Prefer practical next steps over title matches for the service pages. Resolve against live copy only. */
    private const SERVICE_READING = [
        'mcp-and-ai-integration' => ['how-to/plan-your-mcp-server', 'faqs/mcp-action-limits', 'use-cases/weekly-review-in-chat'],
        'paid-advertising' => ['faqs/daily-ad-spend', 'how-to/find-wasted-ad-spend', 'use-cases/ads-running-no-conversions'],
        'in-house-marketing' => ['faqs/client-handover', 'how-to/measure-time-saved', 'use-cases/pilot-for-a-small-team'],
        'analytics-and-tracking' => ['how-to/reconcile-bookings-and-website-events', 'faqs/crm-versus-analytics', 'use-cases/unexpected-analytics-figures'],
        'seo-and-ai-search' => ['how-to/audit-a-service-page', 'faqs/seo-score-and-rankings', 'glossary/generative-engine-optimisation'],
        'agentic-commerce' => ['use-cases/advertising-returns-after-refunds', 'faqs/anonymous-sales-data', 'glossary/attribution'],
        'maps-and-business-profiles' => ['how-to/plan-business-profile-posts', 'faqs/scheduled-post-approval', 'use-cases/compare-social-post-times'],
    ];

    /** Only the public snapshot is ever loaded when browsing or searching. */
    public function catalogue(): Collection
    {
        return LearnArticle::live()->orderBy('id')->get(['section', 'topic', 'slug', 'published', 'published_at'])->toBase();
    }

    public function navigation(Collection $catalogue, ?string $section = null): array
    {
        $counts = $catalogue->countBy('section');
        $topics = ($section ? $catalogue->where('section', $section) : $catalogue)->countBy('topic');

        return [
            'sections' => collect(LearnArticle::SECTIONS)->only($counts->keys())->map(fn ($label, $key) => [
                'key' => $key, 'label' => $label, 'url' => route('learn.index', $key, false), 'count' => $counts->get($key, 0),
            ])->values()->all(),
            'topics' => collect(LearnArticle::TOPICS)->only($catalogue->pluck('topic'))->map(fn ($label, $key) => [
                'key' => $key, 'label' => $label, 'count' => $topics->get($key, 0),
            ])->values()->all(),
            'hubUrl' => route('learn.index', [], false),
            'homeUrl' => route('landing', [], false),
            'signInUrl' => route(auth()->check() ? 'dashboard' : 'login', [], false),
        ];
    }

    public function results(Collection $catalogue, ?string $section, ?string $topic, string $query): Collection
    {
        $items = $catalogue->when($section, fn ($all) => $all->where('section', $section))
            ->when($topic, fn ($all) => $all->where('topic', $topic));
        if ($query !== '') {
            $phrase = $this->normalise($query);
            if ($phrase === '') {
                return collect();
            }
            // A pasted question like "How do I connect ChatGPT to Analytics?" should find the guide.
            $words = array_unique(explode(' ', $phrase));
            $terms = array_diff($words, ['a', 'an', 'and', 'are', 'can', 'do', 'does', 'how', 'i', 'is', 'my',
                'of', 'the', 'to', 'what', 'where', 'which', 'with', 'why']) ?: $words;

            return $items->map(function (LearnArticle $entry) use ($phrase, $terms) {
                $copy = $entry->published;
                $title = $this->normalise($copy['title']);
                $text = $this->normalise(implode(' ', [$title, $copy['summary'], LearnArticle::TOPICS[$entry->topic],
                    ...array_merge(...$copy['sections'])]));
                $score = (int) str_contains($title, $phrase) * 20 + (int) str_contains($text, $phrase) * 5;
                foreach ($terms as $term) {
                    if (! str_contains($text, $term)) {
                        return null;
                    }
                    $score += (int) str_contains($title, $term);
                }

                return compact('score', 'entry');
            })->filter()->sortByDesc('score')->pluck('entry');
        }
        if (in_array($section, ['faqs', 'glossary'], true)) {
            return $items->sortBy(fn ($entry) => Str::lower($entry->published['title']))->values();
        }

        // Alternate formats so a large FAQ collection never crowds out guides.
        return $items->groupBy('section')->map(fn ($group) => $group->values())
            ->flatMap(fn ($group) => $group->map(fn ($entry, $position) => compact('entry', 'position'))->all())
            ->sortBy('position')->pluck('entry');
    }

    private function normalise(string $text): string
    {
        return trim((string) preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($text)));
    }

    public function article(LearnArticle $entry, array $copy): array
    {
        $article = $entry->card($copy) + ['sections' => $copy['sections']];
        $canonical = PublicSeo::sharedUrl($article['url']);
        $title = $article['title'];
        $summary = $article['summary'];
        $schema = match ($entry->section) {
            'faqs', 'service-faqs' => ['@type' => 'FAQPage', 'mainEntity' => array_map(
                fn ($pair) => ['@type' => 'Question', 'name' => $pair[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $pair[1]]],
                $entry->section === 'service-faqs'
                    ? $copy['sections']
                    : [[$title, $summary.' '.implode(' ', array_column($copy['sections'], 1))]],
            )],
            'glossary' => ['@type' => 'DefinedTerm', 'name' => $title, 'description' => $summary],
            'how-to' => ['@type' => 'HowTo', 'name' => $title, 'description' => $summary,
                'step' => array_map(fn ($step) => ['@type' => 'HowToStep', 'name' => $step[0], 'text' => $step[1]], $copy['sections'])],
            default => ['@type' => 'Article', 'headline' => $title, 'description' => $summary],
        };

        return [
            'article' => $article,
            'meta' => [
                'title' => $title.' | SiteToSpend', 'description' => $summary, 'canonical' => $canonical,
                'schema' => ['@context' => 'https://schema.org', 'url' => $canonical] + $schema,
            ],
        ];
    }

    public function related(Collection $catalogue, LearnArticle $entry): array
    {
        $others = $catalogue->whereNotIn('section', [$entry->section, 'service-faqs']);
        $preferred = match ($entry->section.'/'.$entry->slug) {
            // These integrations import documents, unlike the reporting sources in the same topic.
            'faqs/google-drive-file-missing', 'faqs/onedrive-file-selection', 'faqs/notion-page-selection', 'faqs/supported-knowledge-files' => [
                'how-to/share-brand-guidelines', 'glossary/brand-guidelines', 'use-cases/which-draft-is-approved',
            ],
            'faqs/two-agents-disagree' => ['how-to/review-an-agent-recommendation', 'glossary/ai-agent', 'use-cases/pilot-for-a-small-team'],
            default => $entry->section === 'service-faqs' ? (self::SERVICE_READING[$entry->slug] ?? []) : [],
        };
        if ($preferred) {
            $byPath = $others->keyBy(fn ($other) => $other->section.'/'.$other->slug);

            return collect($preferred)->map(fn ($path) => $byPath->get($path))->filter()
                ->map(fn ($other) => $other->card($other->published))->values()->all();
        }
        // Match whole terms so "ads" doesn't recommend every page about leads.
        $title = $this->terms($entry->published['title']);
        $summary = $this->terms($entry->published['summary']);
        $ranked = $others->map(function (LearnArticle $other) use ($entry, $title, $summary) {
            $heading = $this->terms($other->published['title']);
            $description = $this->terms($other->published['summary']);

            // The small-team pilot is the worked example for agent selection and delegation.
            $sameSubject = $other->topic === $entry->topic
                || ($entry->topic === 'agents' && $other->section === 'use-cases' && $other->slug === 'pilot-for-a-small-team');
            $score = ($sameSubject ? 9 : 0)
                + 3 * count(array_intersect($title, $heading))
                + count(array_intersect($title, $description))
                + count(array_intersect($summary, $heading));

            // One shared word in unrelated titles is not enough on its own.
            return $score >= 4 ? compact('other', 'score') : null;
        })->filter()->sortByDesc('score')->pluck('other');

        // Prefer different formats, then fill gaps with relevant articles from the same format.
        return $ranked->unique('section')->union($ranked)->take(3)
            ->map(fn ($other) => $other->card($other->published))->values()->all();
    }

    private function terms(string $text): array
    {
        $words = array_unique(explode(' ', $this->normalise($text)));

        return array_diff(array_filter($words, fn ($word) => mb_strlen($word) >= 3 || $word === 'ai'), [
            'the', 'with', 'can', 'and', 'does', 'how', 'why', 'what', 'sitetospend', 'for', 'are', 'from',
            'your', 'when', 'which', 'should', 'you', 'will', 'who', 'our', 'before', 'after', 'use', 'about',
            'that', 'their', 'they', 'this', 'one', 'using', 'has', 'team', 'out', 'into', 'need', 'set', 'plan', 'updates', 'service',
        ]);
    }

    /** Complement the cross-format cards with neighbouring articles and links back to their service FAQ. */
    public function explore(Collection $catalogue, LearnArticle $entry): array
    {
        $peers = $catalogue->where('section', $entry->section)->where('topic', $entry->topic)->values();
        $position = $peers->search(fn (LearnArticle $other) => $other->slug === $entry->slug);
        $links = collect();
        if ($position !== false) {
            $links->push($peers->get($position - 1), $peers->get($position + 1));
        }
        foreach (self::SERVICE_READING as $category => $paths) {
            if (in_array($entry->section.'/'.$entry->slug, $paths, true)) {
                $links->push($catalogue->where('section', 'service-faqs')->firstWhere('slug', '===', $category));
            }
        }

        return $links->filter()->map(fn (LearnArticle $other) => [
            'title' => $other->published['title'], 'url' => $other->path(),
        ])->values()->all();
    }
}
