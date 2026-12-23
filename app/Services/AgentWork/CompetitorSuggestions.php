<?php

namespace App\Services\AgentWork;

use App\Models\Customer;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\Profitability\RivalDiscovery;
use App\Services\Profitability\RivalWebsiteEvidence;
use App\Services\Profitability\WebsiteInsights;
use App\Services\Profitability\WebsitePageEvidence;
use Dom\HTMLDocument;

/** Reuse the website research behind the second-opinion report, without the ad library step. */
final readonly class CompetitorSuggestions
{
    private const DIRECTORIES = [
        'google.com', 'youtube.com', 'wikipedia.org', 'linkedin.com', 'reddit.com',
        'facebook.com', 'instagram.com', 'x.com', 'twitter.com', 'g2.com', 'capterra.com',
        'trustpilot.com', 'alternativeto.net', 'sourceforge.net', 'yelp.com',
    ];

    public function __construct(
        private WebsiteInsights $insights,
        private WebsitePageEvidence $evidence,
        private RivalDiscovery $discovery,
        private RivalWebsiteEvidence $websites,
    ) {}

    /** @return list<array{name: string, url: string, matches: list<string>}> */
    public function forWebsite(Customer $business): array
    {
        $deadline = hrtime(true) / 1e9 + 24;
        $domain = RivalDiscovery::domain(parse_url($business->website, PHP_URL_HOST));
        if (! $domain) {
            throw new WorkUnavailable('site_unavailable', 'To find competitors we need a public business domain. You can also enter a competitor page directly.');
        }

        // Read only the confirmed page. Keep private workspace data, URLs and raw HTML out of the model request.
        $page = PublicPage::fetch($business->website, 'business page');
        $details = $this->insights->extract($page->html);
        $offer = $this->summary([...$details['products'], ...$details['services']]);
        // Schema.org often lists only "Brand Platform". Use the page's
        // descriptive metadata before resorting to a marketing headline.
        $brand = RivalWebsiteEvidence::offerWords(($details['business'] ?? '').' '.explode('.', $domain)[0]);
        if (! $this->describesOffer($offer, $brand)) {
            $document = HTMLDocument::createFromString($page->html, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
            $offer = $this->summary([
                $document->querySelector('head title')?->textContent,
                $document->querySelector('head meta[name="description" i]')?->getAttribute('content'),
            ]);
            if (! $this->describesOffer($offer, $brand)) {
                $copy = $this->evidence->extract($document, $details);
                $offer = $this->summary([$copy['headline'], $copy['description']]);
            }
        }
        if (! $this->describesOffer($offer, $brand)) {
            throw new WorkUnavailable('offer_unavailable', 'We could not identify an offer on your site. Enter a public competitor page to compare.');
        }
        $market = $this->summary($details['locations']) ?: 'an unspecified market';
        $platform = RivalDiscovery::inboxPlatform($offer);
        $candidates = $this->discovery->find($domain, $offer, $market, $business->id);

        $suggestions = [];
        foreach ($candidates as $candidate) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining < 1 || count($suggestions) >= 5) {
                break;
            }
            $host = $candidate['domain'];
            foreach (self::DIRECTORIES as $excluded) {
                if (str_ends_with('.'.$host, '.'.$excluded)) {
                    continue 2;
                }
            }

            // RivalDiscovery excludes the owner and duplicate domains. Only the
            // public website can supply evidence, never the suggested name or fit.
            $site = $this->websites->inspect($host, $offer, min(2.5, $remaining));
            if (! $site || strlen($site['url']) > 2048) {
                continue;
            }
            $terms = RivalWebsiteEvidence::specificTerms($site['terms']);
            if (! $terms || ($platform && ! in_array($platform, array_map('strtolower', $terms), true))) {
                continue;
            }
            $suggestions[] = ['name' => $host, 'url' => $site['url'], 'matches' => $terms];
        }

        return $suggestions;
    }

    private function describesOffer(string $offer, array $brand): bool
    {
        $words = array_diff_key(RivalWebsiteEvidence::offerWords($offer), $brand);

        return RivalWebsiteEvidence::specificTerms($words) !== [];
    }

    /** Use short public labels, excluding links, contact details and opaque identifiers. */
    private function summary(array $labels): string
    {
        $values = [];
        foreach ($labels as $label) {
            if (! is_string($label) || preg_match('~[@<>/=]|www\.|\w+\.\w{2,}|\d[\d ()+.-]{5,}\d|[\w-]{40,}~iu', $label)) {
                continue;
            }
            $values[] = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $label));
            if (count($values) === 3) {
                break;
            }
        }

        return trim(mb_substr(implode(', ', $values), 0, 150));
    }
}
