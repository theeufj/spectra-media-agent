<?php

namespace App\Services\Profitability;

use App\Services\Crawling\PublicWebsiteFetcher;
use Dom\HTMLDocument;

/** Corroborate offer words on a candidate's own site. Never return page text or links extracted from the page. */
class RivalWebsiteEvidence
{
    private const GENERIC = ['ai', 'app', 'software', 'platform', 'service', 'product', 'tool', 'solution', 'agent'];

    private const SKIP = 'script,style,noscript,template,svg,iframe,form,dialog,blockquote,nav,aside,footer,time,'
        .'[role="navigation"],[role="contentinfo"],[hidden],[aria-hidden="true" i],[inert],.hidden,.sr-only,.visually-hidden,'
        .'[style*="display:none" i],[style*="display: none" i],[style*="visibility:hidden" i],[style*="visibility: hidden" i],'
        .'[class*="footer" i],[id*="footer" i],[class*="testimonial" i],[class*="cookie" i]';

    public function __construct(private readonly PublicWebsiteFetcher $fetcher) {}

    /** A generic category word alone cannot corroborate an offer. */
    public static function specificTerms(array $terms): array
    {
        foreach ($terms as $term) {
            $key = mb_strtolower($term);
            if (! in_array(rtrim($key, 's'), self::GENERIC, true)) {
                return $terms;
            }
        }

        return [];
    }

    /** @return list<string> */
    public function terms(string $domain, string $offer, float $seconds): array
    {
        return $this->inspect($domain, $offer, $seconds)['terms'] ?? [];
    }

    /** @return array{terms: list<string>, url: string}|null */
    public function inspect(string $domain, string $offer, float $seconds): ?array
    {
        $domain = RivalDiscovery::domain($domain);
        if (! $domain || ! is_finite($seconds) || $seconds <= 0 || ! trim($offer)) {
            return null;
        }

        try {
            $response = $this->fetcher->getForInsights('https://'.$domain.'/', min(3.0, $seconds));
            $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
            if (! $response->ok() || ! in_array($type, ['text/html', 'application/xhtml+xml'], true)
                || $response->header('cf-mitigated') === 'challenge') {
                return null;
            }
            // PublicWebsiteFetcher has checked and pinned every hop. Verify attribution separately.
            $uri = $response->effectiveUri();
            if ($uri) {
                $host = RivalDiscovery::domain($uri->getHost());
                if ($uri->getScheme() !== 'https' || $uri->getUserInfo() !== '' || $uri->getPort() !== null
                    || ! $host || ! str_ends_with('.'.$host, '.'.$domain)) {
                    return null;
                }
            }
            $html = substr($response->body(), 0, 1500000);
            if (! preg_match('/<(?:html|head|title|meta|main|h1|body|section|article|p)\b/i', $html)) {
                return null;
            }

            $terms = $this->matches(HTMLDocument::createFromString($html, LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8'), $offer);

            // The agent later reads exactly one approved page. Preserve a canonical
            // www host or locale path, never credentials, query strings or fragments.
            $url = $uri ? (string) $uri->withFragment('')->withQuery('') : 'https://'.$domain.'/';

            return ['terms' => $terms, 'url' => $url];
        } catch (\Throwable) {
            // Timeouts, blocked hops and malformed sites provide no evidence.
            return null;
        }
    }

    private function matches(HTMLDocument $page, string $offer): array
    {
        foreach ($page->querySelectorAll(self::SKIP) as $node) {
            $node->parentNode?->removeChild($node);
        }
        $title = $page->querySelector('head title')?->textContent;
        $heading = $page->querySelector('h1')?->textContent;
        if (preg_match('/access denied|just a moment|checking your browser|are you (?:a )?(?:human|robot)|verify (?:that )?you|security check|captcha|request blocked|domain (?:is )?for sale|page not found|^\s*(?:403|404|forbidden)\b/i', trim($title.' '.$heading))) {
            return [];
        }
        $copy = $title.' '.$page->querySelector('head meta[name="description" i]')?->getAttribute('content');
        $content = $page->querySelector('main, [role="main"]') ?? $page;
        foreach ($content->querySelectorAll('h1,h2,h3,p,li') as $node) {
            $copy .= ' '.mb_substr($node->textContent, 0, 500);
            if (strlen($copy) > 24000) {
                break;
            }
        }

        $words = self::offerWords(mb_strcut($copy, 0, 26000));
        $matches = [];
        foreach (self::offerWords($offer) as $key => $word) {
            if (isset($words[$key])) {
                $matches[$key] = $word;
            }
        }
        $priority = static fn ($key) => match ($key) {
            'outlook', 'gmail', 'shopify', 'slack', 'salesforce', 'hubspot', 'zendesk' => 0,
            default => in_array($key, self::GENERIC, true) ? 2 : 1,
        };
        uksort($matches, fn ($a, $b) => $priority($a) <=> $priority($b));

        return array_slice(array_values($matches), 0, 3);
    }

    /** Local word matching shared by offer research and private report checks.
     * @return array<string, string> Normalised term to the first observed spelling.
     */
    public static function offerWords(#[\SensitiveParameter] string $text): array
    {
        preg_match_all('/\b\pL{2,36}\b/u', $text, $tokens);
        $words = [];
        foreach ($tokens[0] as $token) {
            $key = mb_strtolower($token);
            if (in_array($key, ['an', 'and', 'as', 'at', 'by', 'for', 'from', 'in', 'of', 'on', 'or', 'the', 'to', 'with', 'your', 'our', 'best', 'free', 'online', 'near', 'me'], true)) {
                continue;
            }
            if (mb_strlen($key) > 3 && $key !== 'sales') {
                $key = preg_replace('/(ss|sh|ch|x)es$/', '$1', $key);
                $key = preg_replace('/(?<![siu])s$/', '', $key);
            }
            $words[$key] ??= $token;
        }

        return $words;
    }
}
