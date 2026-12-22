<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Pages\LastReport;
use App\Services\AgentWork\Pages\PublicPage;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\DomCrawler\Crawler;

final class CompetitorAnalyst implements RunnableAgent
{
    private const ABSENT = 'No matching text found in the source.';

    public function actions(): array
    {
        return ['compare'];
    }

    public function settings(array $input): array
    {
        $settings = Validator::make($input, [
            'url' => PublicPage::rules(),
            'competitor_url' => PublicPage::rules(),
        ])->validate();

        // Two businesses can share a marketplace host, but the same page
        // with a different fragment or trailing slash is still one source.
        if ($this->identity($settings['url']) === $this->identity($settings['competitor_url'])) {
            throw ValidationException::withMessages(['competitor_url' => 'Choose a different public page for the competitor.']);
        }

        return $settings;
    }

    private function identity(string $url): array
    {
        $uri = new Uri($url);

        return [$uri->getHost(), rtrim($uri->getPath(), '/'), $uri->getQuery()];
    }

    public function target(array $settings): string
    {
        return $settings['url'].' vs '.$settings['competitor_url'];
    }

    public function run(AgentHire $hire, AgentWorkItem $item): array
    {
        $own = $this->observations(PublicPage::fetch($hire->settings['url'], 'business page'));
        $rival = $this->observations(PublicPage::fetch($hire->settings['competitor_url'], 'competitor page'));
        $previous = LastReport::before($hire, $item);
        $before = array_column($previous['findings'] ?? [], 'detail', 'title');
        $changed = [];
        $findings = [];
        foreach ([
            'Headline' => 'Make the offer and intended audience clear in the main heading.',
            'Offer wording' => 'Consider whether a verified price, trial or offer would help visitors choose.',
            'Call to action' => 'Make the next step easy to find and check that it leads to the intended enquiry or checkout.',
            'Search description' => 'Summarise the benefit and next step in the description visitors may see in search.',
        ] as $title => $advice) {
            $detail = $rival[$title] ?? self::ABSENT;
            $gap = isset($rival[$title]) && ! isset($own[$title]);
            $yourPage = isset($own[$title]) ? "Your page shows “{$own[$title]}”." : 'No matching text was found on your page.';
            $recommendation = $yourPage.' '.$advice;
            if (isset($before[$title]) && $before[$title] !== $detail) {
                $changed[] = strtolower($title);
                $change = $before[$title] === self::ABSENT
                    ? 'The previous check found no matching text.'
                    : "Previously the competitor showed “{$before[$title]}”.";
                $recommendation = $change.' '.$recommendation;
            }
            $findings[] = compact('title', 'detail', 'recommendation') + ['severity' => $gap ? 'warning' : 'info'];
        }

        $summary = $previous
            ? ($changed ? 'The competitor page changed its '.implode(', ', $changed).'.' : 'The sampled competitor text is unchanged.')
            : 'This first comparison sets a baseline for future checks.';
        $summary .= ' Each finding quotes the competitor first. Public source text may omit dynamic content. Check offer terms before acting.';

        $report = [
            'title' => 'Competitor page comparison',
            'summary' => $summary,
            'metrics' => [
                ['label' => 'Your page', 'value' => (string) parse_url($hire->settings['url'], PHP_URL_HOST)],
                ['label' => 'Competitor', 'value' => (string) parse_url($hire->settings['competitor_url'], PHP_URL_HOST)],
                ['label' => 'Changed signals', 'value' => $previous ? (string) count($changed) : 'First check'],
            ],
            'findings' => $findings,
        ];

        return empty($hire->settings['invited']) ? $report
            : app(ReportKnowledge::class)->apply($hire, $report, ['own' => $own, 'rival' => $rival]);
    }

    /** Bounded excerpts, never the full page or embedded scripts. */
    private function observations(PublicPage $page): array
    {
        $doc = $page->readableDocument();
        $observations = [
            'Headline' => $doc->filter('h1')->text(''),
            'Search description' => $doc->filter('meta[name="description"]')->attr('content', ''),
            'Call to action' => $this->match($doc->filter('a, button'), '/\b(book|order|shop|buy|contact|reserve|request|enquire|quote|subscribe|sign up|get started|try|call|start|apply)\b/i'),
            'Offer wording' => $this->match($doc->filter('p, li, h1, h2, h3, strong, span'), '/[$£€]\s?\d|\d+\s*%\s*off\b|\b(free|trial|save|discount|special offer)\b/iu'),
        ];

        return array_map(fn ($text) => Str::limit(Str::squish($text), 150), array_filter($observations));
    }

    private function match(Crawler $nodes, string $pattern): string
    {
        foreach ($nodes as $node) {
            $text = $node->textContent;
            if (strlen($text) <= 600 && preg_match($pattern, $text)) {
                return $text;
            }
        }

        return '';
    }
}
