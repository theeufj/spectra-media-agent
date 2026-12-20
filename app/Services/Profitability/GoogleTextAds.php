<?php

namespace App\Services\Profitability;

use App\Services\GoogleAds\GeoTargets;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Free research only. The public Transparency Center lists Google text creatives,
 * not the keyword, current campaign state, conversions or a specific placement.
 * This response format is not a stable Google Ads API contract. Fail closed.
 */
class GoogleTextAds
{
    private const SEARCH = 'https://adstransparency.google.com/anji/_/rpc/SearchService/SearchCreatives';

    public function recent(string $domain, string $country): array
    {
        $region = GeoTargets::idFor($country);
        if (! $region || RivalDiscovery::domain($domain) !== $domain) {
            return [];
        }

        // The listing timestamp can differ from the country's detail page.
        // Apply both filters in Google itself, with an exclusive end date.
        $today = now('UTC')->startOfDay();
        $from = (int) $today->copy()->subDays(29)->format('Ymd');
        $until = (int) $today->copy()->addDay()->format('Ymd');

        return Cache::remember("v2:ads-window:$from:$region:$domain", $today->copy()->addDay(), function () use ($domain, $region, $from, $until) {
            if (Cache::has('v2:ads-cooldown')) {
                throw new \RuntimeException('Google text ad lookup cooling down');
            }

            // One bounded page, a single explicit country, text format only.
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)
                ->post(self::SEARCH, ['f.req' => json_encode([
                    2 => 6, 3 => [4 => 1, 6 => $from, 7 => $until, 8 => [$region], 12 => [1 => $domain, 2 => true]], 7 => [1 => 1],
                ], JSON_THROW_ON_ERROR)]);
            if (! $response->ok() || strlen($response->body()) > 500000 || ! is_array($response->json())) {
                if ($response->redirect() || in_array($response->status(), [403, 429], true)) {
                    Cache::put('v2:ads-cooldown', true, now()->addMinutes(10));
                }
                throw new \RuntimeException('Google text ad lookup unavailable');
            }

            $matches = [];
            $items = $response->json()[1] ?? [];
            foreach (is_array($items) ? array_slice($items, 0, 6) : [] as $item) {
                $ad = is_array($item) ? $this->parse($item, $domain) : null;
                if ($ad && (int) str_replace('-', '', $ad['last_shown']) >= $from) {
                    $matches[] = $ad;
                }
            }
            // Two distinct readable candidates at most, from the same bounded request.
            usort($matches, fn ($a, $b) => [isset($b['asset_id']), $b['last_shown']] <=> [isset($a['asset_id']), $a['last_shown']]);

            return collect($matches)->unique('creative_id')->unique('asset_id')->take(2)->values()->all();
        });
    }

    private function parse(array $item, string $domain): ?array
    {
        $advertiser = RivalDiscovery::label($item[12] ?? null, 70);
        $destination = RivalDiscovery::domain($item[14] ?? null);
        $shown = $item[7][1] ?? null;
        if (! $advertiser || ! $destination || ! str_ends_with('.'.$destination, '.'.$domain)
            || ($item[4] ?? null) !== 1 || ! is_string($item[1] ?? null) || ! is_string($item[2] ?? null)
            || ! preg_match('/^AR\d{20}$/D', $item[1]) || ! preg_match('/^CR\d{20}$/D', $item[2])
            || ! (is_int($shown) || is_string($shown)) || ! ctype_digit((string) $shown)
            || (int) $shown <= 0 || (int) $shown > now()->timestamp) {
            return null;
        }
        // The provider may include HTML. Extract only an opaque numeric asset id.
        $markup = $item[3][3][2] ?? '';
        if (is_string($markup)) {
            preg_match('~<img\s+src="https://tpc\.googlesyndication\.com/archive/simgad/(\d{1,25})"~i', $markup, $match);
        }

        return [
            'advertiser_id' => $item[1], 'creative_id' => $item[2], 'advertiser' => $advertiser,
            'last_shown' => gmdate('Y-m-d', (int) $shown), 'asset_id' => $match[1] ?? null,
        ];
    }
}
