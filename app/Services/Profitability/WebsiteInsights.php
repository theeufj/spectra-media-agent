<?php

namespace App\Services\Profitability;

use Dom\HTMLDocument;

/**
 * Suggestions from one public document. Do not infer a target market from
 * language, currency, phone codes, domain suffixes or illustrative examples.
 */
final class WebsiteInsights
{
    private const EMPTY = ['business' => null, 'products' => [], 'services' => [], 'locations' => []];

    private const SKIP = '[hidden],[aria-hidden="true"],template,blockquote,dialog,form,[id*="example" i],[class*="example" i],'
        .'[id*="sample" i],[class*="sample" i],[class*="testimonial" i],[id*="demo" i],[class~="demo" i]';

    private const GROUPS = [
        'products' => 'products?|collections?|shop',
        'services' => 'services?|solutions?|what we do',
        'locations' => 'locations?|service areas?|areas we (?:serve|cover|service)|suburbs we serve|areas served',
    ];

    /** @return array{business: ?string, products: list<string>, services: list<string>, locations: list<string>} */
    public function extract(string $html): array
    {
        if (trim($html) === '') {
            return self::EMPTY;
        }

        $page = HTMLDocument::createFromString(substr($html, 0, 1_500_000), LIBXML_NOERROR | LIBXML_COMPACT, 'UTF-8');
        $business = $this->label($page->querySelector('meta[property="og:site_name" i]')?->getAttribute('content'));
        $result = self::EMPTY;
        $addresses = [];
        $apps = [];

        $entities = $this->entities($page);
        $places = [];
        foreach ($entities as $entity) {
            if (is_string($entity['@id'] ?? null) && isset($entity['name'])) {
                $places[$entity['@id']] = $this->label($entity['name']);
            }
        }
        foreach ($entities as $item) {
            $types = [];
            foreach ((array) ($item['@type'] ?? []) as $type) {
                if (is_string($type)) {
                    $types[] = strtolower((string) preg_replace('~^https?://schema\.org/|^schema:~i', '', $type));
                }
            }
            if (array_intersect($types, ['person', 'review', 'article', 'blogposting'])) {
                continue;
            }
            $name = $this->label($item['name'] ?? null);
            if (array_intersect($types, ['organization', 'localbusiness', 'corporation', 'website']) || isset($item['address'])) {
                $business ??= $name;
            }
            if (array_intersect($types, ['product', 'productgroup', 'individualproduct'])) {
                $result['products'][] = $name;
            } elseif (array_intersect($types, ['webapplication', 'softwareapplication', 'mobileapplication'])) {
                $apps[] = $item;
            } elseif (array_intersect($types, ['service', 'professionalservice', 'financialproduct']) || isset($item['serviceType'])) {
                $result['services'][] = $name === $business ? null : $name;
                foreach ((array) ($item['serviceType'] ?? []) as $service) {
                    $result['services'][] = $this->label($service);
                }
            }

            foreach (['areaServed', 'serviceArea'] as $key) {
                foreach ($this->values($item[$key] ?? null) as $place) {
                    $id = is_array($place) ? $place['@id'] ?? null : null;
                    $place = is_array($place) ? $place['name'] ?? null : $place;
                    $result['locations'][] = $this->label($place) ?? (is_string($id) ? ($places[$id] ?? null) : null);
                }
            }
            foreach ($this->values($item['address'] ?? null) as $address) {
                if (is_array($address)) {
                    $addresses[] = $this->label($address['addressLocality'] ?? $address['addressRegion'] ?? null);
                }
            }
        }

        $title = $page->querySelector('title')->textContent ?? $page->querySelector('meta[property="og:title" i]')?->getAttribute('content');
        $parts = preg_split('/\s*[|•·]\s*|\s+[–—-]\s+/u', (string) $title) ?: [];
        $headline = $this->label($parts[0] ?? null);
        foreach ($apps as $app) {
            $name = $this->label($app['name'] ?? null);
            // An app often uses its brand as its schema name. The first title
            // segment is more useful when it actually describes the product.
            $result['products'][] = $name && $name !== $business ? $name : ($headline ?? $name);
            foreach ((array) ($app['featureList'] ?? []) as $feature) {
                $result['services'][] = $this->label($feature);
            }
            if (empty($app['featureList']) && is_string($app['description'] ?? null)) {
                foreach ($this->features($app['description']) as $feature) {
                    $result['services'][] = $feature;
                }
            }
        }

        $this->readPage($page, $result, $addresses);
        if (! array_filter($result['locations'])) {
            $result['locations'] = $addresses;
        }
        if (! array_filter($result['products']) && ! array_filter($result['services'])) {
            foreach ([$headline, $this->label($page->querySelector('h1')?->textContent)] as $candidate) {
                if (! $candidate || $candidate === $business) {
                    continue;
                }
                if (preg_match('/\b(?:software|platform|app|tool|system)\b/iu', $candidate)) {
                    $result['products'][] = $candidate;
                    break;
                }
                if (preg_match('/\b(?:services?|repairs?|installation|maintenance|consulting|cleaning|plumbing|design|landscaping|photography|coaching)\b/iu', $candidate)) {
                    $result['services'][] = $candidate;
                    break;
                }
            }
        }

        $result['business'] = $business;
        foreach (array_keys(self::GROUPS) as $group) {
            $unique = [];
            foreach (array_filter($result[$group]) as $label) {
                $unique[mb_strtolower($label)] ??= $label;
            }
            $result[$group] = array_slice(array_values($unique), 0, 8);
        }

        // Only enrich a descriptive title used in place of the brand. Named
        // applications and catalogues with several products keep their labels.
        if (count($apps) === 1 && $headline && $result['products'] === [$headline]
            && ($this->label($apps[0]['name'] ?? null) ?? $business) === $business
            && preg_match('/\b(?:agent|assistant|copilot)\b/iu', $headline)
            && ! preg_match('/\b(?:AI|artificial intelligence)\b/iu', $headline)
            && $this->hasAiEvidence($page, $apps[0], $headline)) {
            $noun = preg_match('/^[A-Z][a-z]/', $headline) ? lcfirst($headline) : $headline;
            $result['products'][0] = $this->label('AI '.$noun) ?? $headline;
        }

        return $result;
    }

    private function hasAiEvidence(HTMLDocument $page, array $app, string $headline): bool
    {
        $description = is_string($app['description'] ?? null) ? mb_substr($app['description'], 0, 500) : '';
        if (preg_match('/\bAI(?:[- ]powered)?\s+'.preg_quote($headline, '/').'\b/iu', $description)) {
            return true;
        }

        // A navigation label such as "AI scheduling software" must describe
        // the same capability as the main heading or application description.
        $heading = $page->querySelector('h1');
        $hero = $heading && ! $heading->closest(self::SKIP) ? $this->label($heading->textContent) : null;
        foreach ($page->querySelectorAll('nav a[href^="/"]') as $index => $link) {
            if ($index >= 100) {
                break;
            }
            if ($link->closest(self::SKIP) || str_starts_with((string) $link->getAttribute('href'), '//')) {
                continue;
            }
            $label = $this->label($link->textContent);
            if ($label && preg_match('/^AI(?:[- ]powered)? ([\pL-]{4,}(?: [\pL-]+){0,2}) (?:software|app|assistant|agent|tool)$/iu', $label, $match)
                && preg_match('/\b'.preg_quote($match[1], '/').'\b/iu', $hero.' '.$description)) {
                return true;
            }
        }

        return false;
    }

    /** Follow commercial relationships, not reviews, FAQ examples or blog authors. */
    private function entities(HTMLDocument $page): array
    {
        $items = [];
        foreach ($page->querySelectorAll('script[type="application/ld+json" i]') as $script) {
            $data = json_decode($script->textContent, true, 32);
            if (! is_array($data)) {
                continue;
            }
            foreach ($this->walk($data) as $item) {
                $items[] = $item;
                if (count($items) === 256) {
                    return $items;
                }
            }
        }

        return $items;
    }

    private function walk(array $data): iterable
    {
        if (array_is_list($data)) {
            foreach ($data as $child) {
                if (is_array($child)) {
                    yield from $this->walk($child);
                }
            }

            return;
        }
        yield $data;
        foreach (['@graph', 'mainEntity', 'hasOfferCatalog', 'itemListElement', 'item', 'itemOffered', 'makesOffer', 'offers', 'department', 'location', 'provider'] as $key) {
            if (is_array($data[$key] ?? null)) {
                yield from $this->walk($data[$key]);
            }
        }
    }

    private function values(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [$value];
    }

    /** Extract short capability phrases, keeping compound nouns together. */
    private function features(string $description): iterable
    {
        $verbs = '(?:create|prepare|track|manage|automate|send|schedule|generate|draft|organise|organize|monitor|build|analyse|analyze|collect|sync|edit|book|process|record)';
        $phrases = preg_split('/[.;!?]\s+|(?:,?\s+and\s+|,\s+)(?='.$verbs.'\b)/iu', mb_substr($description, 0, 500));
        foreach ($phrases ?: [] as $phrase) {
            if (preg_match('/^'.$verbs.'\s+/iu', $phrase)) {
                $feature = preg_split('/\s+(?:using|without|with|from|in order to)\s+/iu', $phrase, 2)[0];
                yield $this->label(ucfirst($feature));
            }
        }
    }

    private function readPage(HTMLDocument $page, array &$result, array &$addresses): void
    {
        $group = null;
        $section = null;
        $selector = 'h1,h2,h3,h4,a[href],li,p,[itemprop="name"],[itemprop="addressLocality"],[itemprop="areaServed"]';
        foreach ($page->querySelectorAll($selector) as $index => $element) {
            if ($index >= 900) {
                break;
            }
            if ($element->closest(self::SKIP)) {
                continue;
            }

            $label = $this->label($element->getAttribute('content') ?? $element->textContent);
            $tag = $element->localName;
            if ($tag === 'h1' || $tag === 'h2') {
                $group = $this->group($label ?? '');
                $section = $element->closest('section,nav,article,header,footer,main');
            }
            if (! $label) {
                continue;
            }
            if ($element->getAttribute('itemprop') === 'addressLocality') {
                $addresses[] = $label;

                continue;
            }
            if (preg_match('/^(?:(?:we )?(?:proudly )?(?:serve|serving|servicing|covering)|service areas?:|areas served:)\s+(.+)$/iu', $label, $match)) {
                $names = preg_split('/,\s*(?:and )?|\s+(?:and|&)\s+/iu', $match[1]) ?: [];
                foreach ($names as $name) {
                    if (preg_match("/^\\p{Lu}[\\p{L}.'’ -]{1,50}$/u", $name) && str_word_count($name) <= 5) {
                        $result['locations'][] = $name;
                    }
                }

                continue;
            }
            $target = match ($element->getAttribute('itemprop')) {
                'areaServed' => 'locations',
                'name' => match (true) {
                    $element->closest('[itemtype$="/Product" i]') !== null => 'products',
                    $element->closest('[itemtype$="/Service" i]') !== null => 'services',
                    default => null,
                },
                default => null,
            };
            if ($tag === 'a') {
                $path = parse_url($element->getAttribute('href'), PHP_URL_PATH);
                if (is_string($path) && preg_match('~^/([^/]+)/[^/]+~', $path, $match)) {
                    $target ??= $this->group(str_replace('-', ' ', $match[1]));
                }
            }
            if (! $target && $group && in_array($tag, ['li', 'h3', 'h4', 'a'], true)
                && $section === $element->closest('section,nav,article,header,footer,main')) {
                $target = $group;
            }
            if ($target && ! $this->group($label)
                && ! ($tag === 'li' && $element->querySelector('p,h3,h4,a'))) {
                $result[$target][] = $label;
            }
        }
    }

    private function group(string $label): ?string
    {
        foreach (self::GROUPS as $group => $matches) {
            if (preg_match('/^(?:(?:our|all|featured|popular|top) )?(?:'.$matches.')$/iu', $label)) {
                return $group;
            }
        }

        return null;
    }

    private function label(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $text = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $value), " \t\n\r\0\x0B.:");
        if (mb_strlen($text) < 2 || mb_strlen($text) > 119 || ! preg_match('/\p{L}/u', $text)
            || preg_match('~[<>?]|https?://|^(?:home|welcome|learn more|read more|view (?:all|more)|shop now|get started|contact us|book now|sign in|sample|example|demo)\b~iu', $text)) {
            return null;
        }

        return $text;
    }
}
