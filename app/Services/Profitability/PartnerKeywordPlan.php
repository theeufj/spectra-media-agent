<?php

namespace App\Services\Profitability;

use App\Models\Customer;
use App\Models\MccAccount;
use App\Services\GoogleAds\KeywordResearch\GenerateKeywordIdeas;
use App\Services\GoogleAds\MCCAccountManager;
use App\Services\GoogleAds\PlannerLocation;
use Illuminate\Support\Facades\Cache;

/** Read-only Google Search history for the private calculator. No campaign or budget is created. */
final class PartnerKeywordPlan
{
    public function estimate(string $url, string $offer, string $market, array $catalogue): array
    {
        $account = preg_replace('/[^0-9]/', '', MccAccount::getActive()?->google_customer_id ?? '');
        $seeds = $this->seeds($offer, $catalogue);
        if (! $seeds) {
            return ['reason' => 'details'];
        }
        if (! $account) {
            return ['reason' => 'unavailable'];
        }

        $customer = new Customer(['name' => 'Partner keyword estimates']);
        $customer->id = 0;
        $location = Cache::remember('partner-geo:'.hash('sha256', mb_strtolower($market)), now()->addDay(),
            fn () => app()->makeWith(PlannerLocation::class, ['customer' => $customer])->resolve($market));
        if (! $location) {
            return ['reason' => 'location'];
        }

        $currency = Cache::remember('partner-currency:'.$account, now()->addHour(), function () use ($account, $customer) {
            $info = app()->makeWith(MCCAccountManager::class, ['customer' => $customer])->getAccountInfo($account);

            return (string) ($info['account_id'] ?? '') === $account && ($info['is_manager'] ?? false)
                ? ($info['currency_code'] ?? null) : null;
        });
        if (! in_array($currency, ['AUD', 'USD', 'CAD', 'NZD', 'GBP', 'EUR'], true)) {
            return ['reason' => 'unavailable'];
        }

        $ideas = app()->makeWith(GenerateKeywordIdeas::class, ['customer' => $customer]);
        $website = parse_url($url, PHP_URL_PATH) === null ? $url.'/' : $url;
        $rows = $ideas($account, $seeds, $website, 'languageConstants/1000', [$location['resource']], 80);
        $keywords = $this->select($rows, $seeds);
        $prices = array_values(array_filter(array_column($keywords, 'cpc_cents')));
        sort($prices, SORT_NUMERIC);
        $n = count($prices);
        // Median of the visible priced ideas. Give each distinct idea one
        // vote, not a weight based on searches that may never become clicks.
        $median = $n ? intdiv($prices[intdiv($n - 1, 2)] + $prices[intdiv($n, 2)] + 1, 2) : null;

        return ['location' => $location['name'], 'currency' => $currency,
            'keywords' => $keywords, 'cpc_cents' => $median];
    }

    /** Expand a single application into its advertised capabilities, never unrelated catalogue items. */
    private function seeds(string $offer, array $catalogue): array
    {
        $phrases = [$offer];
        $product = count($catalogue['products'] ?? []) === 1 ? $catalogue['products'][0] : '';
        $capabilities = $catalogue['services'] ?? [];
        if ($product && ($product === $offer || in_array($offer, $capabilities, true))
            && preg_match('/\b(?:software|app|platform|automation|saas|agent for|assistant for)\b/i', $product)) {
            foreach ($offer === $product ? $capabilities : [$offer] as $feature) {
                $feature = preg_replace('/^(prepare|create|track|manage|generate|automate|send|draft|build|schedule)\s+/i', '', $feature);
                foreach (preg_split('/,|\s+and\s+/i', $feature) as $item) {
                    if (trim($item) !== '') {
                        $phrases[] = trim($item).' software';
                    }
                }
            }
        }

        $seeds = [];
        foreach ($phrases as $phrase) {
            $clean = trim(preg_replace('/[^\pL\pN]+/u', ' ', mb_strtolower($phrase)));
            $clean = implode(' ', array_slice(explode(' ', $clean), 0, 10));
            if (mb_strlen($clean) >= 2 && mb_strlen($clean) <= 80) {
                $seeds[] = $clean;
            }
        }

        return array_slice(array_values(array_unique($seeds)), 0, 10);
    }

    private function words(string $text): array
    {
        $text = preg_replace('/\b(?:quotes?|quotations?|quoting)\b/u', 'quote', mb_strtolower($text));
        $words = preg_split('/[^\pL\pN]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_map(fn ($word) => mb_strlen($word) > 3 ? preg_replace('/(?<!s)s$/', '', $word) : $word, $words);

        return array_values(array_unique(array_diff($words, ['the', 'a', 'an', 'and', 'or', 'for', 'to', 'of', 'in', 'with', 'best', 'near', 'me', 'service', 'software', 'app', 'tool', 'platform', 'system', 'online'])));
    }

    private function select(array $rows, array $seeds): array
    {
        $topics = array_filter(array_map($this->words(...), $seeds));
        $matches = [];
        foreach ($rows as $row) {
            $keyword = trim($row['keyword'] ?? '');
            $volume = (int) ($row['avg_monthly_searches'] ?? 0);
            if ($volume <= 0 || $keyword === '' || mb_strlen($keyword) > 100
                || preg_match('/\b(?:log ?in|sign ?in|sign up|download|tutorial|jobs?|careers?|salary|template|free)\b/iu', $keyword)) {
                continue;
            }
            $words = $this->words($keyword);
            $score = 0;
            foreach ($topics as $topic) {
                $overlap = count(array_intersect($words, $topic));
                if ($overlap >= min(2, count($topic))) {
                    $score = max($score, $overlap);
                }
            }
            if (! $score) {
                continue;
            }
            // A bid for the top of the page is not a historical click price.
            $micros = (int) ($row['average_cpc_micros'] ?? 0);
            $cents = $micros >= 5000 && $micros <= 10000000000 ? intdiv($micros + 5000, 10000) : null;
            $matches[] = [
                'rank' => [$cents !== null, $score, $volume],
                'keyword' => $keyword, 'monthly_searches' => $volume, 'cpc_cents' => $cents,
            ];
        }
        usort($matches, fn ($a, $b) => $b['rank'] <=> $a['rank']);
        $unique = [];
        foreach ($matches as $match) {
            unset($match['rank']);
            // Google returns close variants with identical metrics. Avoid
            // giving those variants extra influence on the suggested price.
            $key = implode(' ', $this->words($match['keyword'])).':'.$match['monthly_searches'].':'.$match['cpc_cents'];
            $unique[$key] ??= $match;
        }

        return array_slice(array_values($unique), 0, 6);
    }
}
