<?php

namespace App\Services\Profitability;

/** Derive searches from the confirmed offer, keeping the role and integration separate. */
final class OfferKeywords
{
    private const GROUPS = ['direct', 'platform', 'category'];

    private array $phrases = [];

    private bool $assistant = false;

    public function __construct(string $offer)
    {
        $phrase = $this->clean($offer);
        $this->add($phrase, 'direct');

        // An agent for an integration is a single product. Turning a list of
        // things it can do into standalone products changes the buying intent.
        $phrase = str_replace(['microsoft outlook', 'google gmail'], ['outlook', 'gmail'], $phrase);
        if (preg_match('/^(outlook|gmail) (ai .+ (?:agent|assistant))$/', $phrase, $parts)) {
            $phrase = $parts[2].' for '.$parts[1];
        }
        if (! preg_match('/^(ai )?([\pL\pN ]+?) (?:agent|assistant)(?: for ([\pL\pN ]+))?$/u', $phrase, $parts)) {
            return;
        }
        $role = $parts[2];
        $platform = $parts[3] ?? '';
        $mail = in_array($platform, ['outlook', 'gmail'], true);
        if ($role === 'ai' || (! $parts[1] && ! $mail)) {
            return;
        }
        // Do not turn audience phrases such as “for small businesses” into
        // platforms. A non-integration offer still uses its own full wording.
        if ($platform !== '' && ! $mail && ! in_array($platform, ['slack', 'teams', 'microsoft teams', 'salesforce', 'hubspot', 'shopify', 'zendesk', 'whatsapp', 'google workspace'], true)) {
            return;
        }
        $this->assistant = true;
        if ($platform !== '') {
            $this->add("ai $role agent for $platform", 'direct');
            $this->add("ai $role assistant for $platform", 'direct');
            $this->add("$platform ai $role agent", 'direct');
            $this->add("$platform ai $role assistant", 'direct');
            $this->add("$platform ai assistant", 'platform');
            $this->add("$platform ai agent", 'platform');
            if ($mail) {
                $this->add("ai email assistant for $platform", 'platform');
                $this->add("ai email agent for $platform", 'platform');
            }
        }
        $group = $platform === '' ? 'direct' : 'category';
        $this->add("ai $role agent", $group);
        $this->add("ai $role assistant", $group);
    }

    private function clean(string $text): string
    {
        $text = trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($text)));

        return preg_replace('/\b(?:artificial intelligence|ai powered|ai based)\b/u', 'ai', $text);
    }

    private function add(string $phrase, string $group): void
    {
        if (mb_strlen($phrase) >= 2 && mb_strlen($phrase) <= 80 && substr_count($phrase, ' ') < 10 && preg_match('/\pL/u', $phrase)) {
            $this->phrases[$phrase] ??= $group;
        }
    }

    public function seeds(): array
    {
        return array_keys($this->phrases);
    }

    private function terms(string $text): array
    {
        $text = str_replace(['microsoft outlook', 'google gmail'], ['outlook', 'gmail'], $this->clean($text));
        $text = preg_replace('/\b(?:quotes?|quotations?|quoting)\b/u', 'quote', $text);
        $text = preg_replace('/\b(?:software|apps?|tools?|platforms?|systems?|programs?)\b/u', 'software', $text);
        $words = array_map(fn ($word) => mb_strlen($word) > 3 ? preg_replace('/(?<!s)s$/', '', $word) : $word, explode(' ', $text));
        $ignore = ['the', 'a', 'an', 'and', 'or', 'for', 'to', 'of', 'in', 'with', 'best', 'near', 'me', 'online'];
        if ($this->assistant) {
            $ignore[] = 'software';
        }
        $words = array_unique(array_diff($words, $ignore));
        sort($words);

        return $words;
    }

    private function bidCents(mixed $micros): ?int
    {
        return is_int($micros) && $micros >= 5000 && $micros <= 10000000000
            ? intdiv($micros + 5000, 10000) : null;
    }

    public function select(array $rows): array
    {
        $topics = [];
        foreach ($this->phrases as $phrase => $group) {
            $terms = $this->terms($phrase);
            if ($terms && $terms !== ['software'] && $terms !== ['ai']) {
                $topics[implode(' ', $terms)] ??= $group;
            }
        }
        $matches = [];
        foreach ($rows as $row) {
            $keyword = trim($row['keyword'] ?? '');
            $volume = (int) ($row['avg_monthly_searches'] ?? 0);
            if ($volume <= 0 || $keyword === '' || mb_strlen($keyword) > 100
                || preg_match('/\b(?:log ?in|sign ?in|sign up|download|tutorials?|jobs?|careers?|salary|templates?|free)\b/iu', $keyword)) {
                continue;
            }
            $words = $this->terms($keyword);
            $key = implode(' ', $words);
            $fit = $topics[$key] ?? null;
            // Ordinary offers can include location or buying modifiers. For
            // assistants, only allow the explicit role/platform combinations.
            if (! $fit && ! $this->assistant) {
                foreach ($topics as $topic => $group) {
                    if (! array_diff(explode(' ', (string) $topic), $words)) {
                        $fit = $group;
                        break;
                    }
                }
            }
            if (! $fit) {
                continue;
            }
            // A bid for the top of the page is not a historical click price.
            $micros = (int) ($row['average_cpc_micros'] ?? 0);
            $cents = $micros >= 5000 && $micros <= 10000000000 ? intdiv($micros + 5000, 10000) : null;
            $match = [
                'rank' => [array_search($fit, self::GROUPS, true), $cents === null, ! isset($topics[$key]), ! isset($this->phrases[mb_strtolower($keyword)]), -$volume],
                'keyword' => $keyword, 'monthly_searches' => $volume, 'cpc_cents' => $cents, 'fit' => $fit,
            ];
            // Google reports auction pressure for a search, never the
            // identity or actual bids of individual advertisers.
            $index = $row['competition_index'] ?? null;
            $low = $this->bidCents($row['low_top_of_page_bid_micros'] ?? null);
            $high = $this->bidCents($row['high_top_of_page_bid_micros'] ?? null);
            if (is_int($index) && $index >= 0 && $index <= 100) {
                $match['competition_index'] = $index;
            }
            if ($low !== null && $high !== null && $high >= $low) {
                $match['top_bid_cents'] = [$low, $high];
            }
            // Word order and inflection variants should never vote twice.
            if (! isset($matches[$key]) || $match['rank'] < $matches[$key]['rank']) {
                $matches[$key] = $match;
            }
        }
        usort($matches, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return array_map(static function ($row) {
            unset($row['rank']);

            return $row;
        }, array_slice($matches, 0, 6));
    }
}
