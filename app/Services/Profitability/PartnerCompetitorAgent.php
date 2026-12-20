<?php

namespace App\Services\Profitability;

use App\Services\GoogleAds\GeoTargets;
use App\Services\Observatory\AgentTrace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Read-only research for free V2 reports. Never run against an authenticated customer's ad account. */
class PartnerCompetitorAgent
{
    public function __construct(
        private readonly RivalDiscovery $discovery,
        private readonly RivalWebsiteEvidence $websites,
        private readonly GoogleTextAds $library,
        private readonly AdMessage $messages,
        private readonly AgentTrace $trace,
    ) {}

    public function research(string $domain, string $offer, string $market): array
    {
        $location = Cache::get('partner-geo:'.hash('sha256', mb_strtolower($market)))['name'] ?? $market;
        $country = GeoTargets::countryCodeFor(trim(last(explode(',', $location))));
        if (! $country) {
            return ['reason' => 'location'];
        }

        // Only a duplicate-request lock, usage counters and a provider cooldown
        // survive a request. No Google records or research results are cached.
        $key = 'v2:research-lock:'.hash('sha256', json_encode([$domain, mb_strtolower($offer), mb_strtolower($market)], JSON_THROW_ON_ERROR));
        $this->trace->begin(self::class, ['origin' => app()->runningInConsole() ? 'console' : 'request']);
        try {
            $lock = Cache::lock($key, 60);
            if (! $lock->get()) {
                $this->trace->step('research_in_progress', 'skipped');

                return ['reason' => 'limited'];
            }
            try {
                // Bound anonymous model usage across IPs as well as individual request throttles.
                if (RateLimiter::increment('v2:research:hour', 3600) > 30) {
                    $this->trace->step('research_limit', 'blocked');

                    return ['reason' => 'limited'];
                }

                return $this->investigate($domain, $offer, $market, $country);
            } finally {
                $lock->release();
            }
        } catch (\Throwable $e) {
            $this->trace->step('competitor_research', 'failed');
            throw $e;
        } finally {
            $this->trace->finish();
        }
    }

    private function investigate(string $domain, string $offer, string $market, string $country): array
    {
        $start = microtime(true);
        $rivals = $this->discovery->find($domain, $offer, $market);
        $this->trace->step('suggested_competitors', $rivals ? 'found' : 'unavailable', ['total' => count($rivals)]);
        if (! $rivals) {
            return ['reason' => 'unavailable'];
        }

        $verified = $others = $candidates = [];
        $platform = RivalDiscovery::inboxPlatform($offer);
        $failures = $checked = $matched = $lookups = $skipped = 0;
        $cooldown = null;
        foreach (array_slice($rivals, 0, 6) as $rival) {
            $remaining = 22 - (microtime(true) - $start);
            if (count($verified) === 2 || $lookups >= 4 || $remaining < 1) {
                break;
            }
            $checked++;
            $terms = $this->websites->terms($rival['domain'], $offer, min(2.5, $remaining));
            // An ad for a different product at the same company cannot establish inbox support.
            if ($platform && ! in_array(strtolower($platform), array_map('strtolower', $terms), true)) {
                continue;
            }
            $rival['website_terms'] = RivalWebsiteEvidence::specificTerms($terms);
            if ($rival['website_terms']) {
                $matched++;
            }
            try {
                $lookups++;
                $ads = $this->library->recent($rival['domain'], $country);
                if ($ads) {
                    $candidates[count($verified)] = $ads;
                    $verified[] = [...$rival, 'ad' => $this->publicAd($ads[0])];

                    continue;
                }
            } catch (AdLibraryCooldown $e) {
                if ($e->getCode()) {
                    $cooldown = $e->getCode();
                    $failures++;
                } else {
                    $cooldown ??= 0;
                    $skipped++;
                    $lookups--;
                }
            } catch (\Throwable $e) {
                $failures++;
                if ($failures === 1) {
                    report($e);
                }
            }
            // Never promote a model suggestion without independent evidence.
            if ($rival['website_terms']) {
                $others[] = [...$rival, 'ad' => null];
            }
            if (($failures || $skipped) && count($others) + count($verified) >= 2) {
                break;
            }
        }
        $this->trace->step('competitor_websites', $matched ? 'found' : 'unconfirmed', [
            'total' => $matched, 'requested' => $checked,
        ]);
        $partial = $failures > 0 || $skipped > 0;
        $adStatus = match (true) {
            $partial => $verified ? 'partial' : 'unavailable',
            ! $lookups => 'skipped',
            default => $verified ? 'verified' : 'no_match',
        };
        $this->trace->step('google_text_ads', $adStatus, [
            'total' => count($verified), 'requested' => $lookups, 'errors' => $failures,
            'skipped' => $skipped, 'target' => $country, 'code' => $cooldown ?: null,
            'reason' => $cooldown !== null ? 'provider_cooldown' : null,
        ]);
        if (! $verified && ! $others) {
            return ['reason' => 'unavailable'];
        }
        // First try one ad per competitor, then check one alternate for weak matches.
        // Keep the original Google record whenever the copy cannot be read.
        $rank = ['other' => 1, 'unclear' => 2, 'direct' => 3];
        foreach ([0, 1] as $pass) {
            foreach ($candidates as $i => $ads) {
                if (microtime(true) - $start > 29) {
                    break 2;
                }
                $asset = $ads[$pass]['asset_id'] ?? null;
                $match = $verified[$i]['ad']['offer_match'];
                if (! $asset || $match === 'direct') {
                    continue;
                }
                try {
                    $message = $this->messages->read($asset, $offer);
                    if ($message && $rank[$message['offer_match']] > ($rank[$match] ?? 0)) {
                        $verified[$i]['ad'] = $this->publicAd($ads[$pass], $message);
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        if ($verified) {
            $matches = array_count_values(array_filter(array_column(array_column($verified, 'ad'), 'offer_match')));
            $read = array_sum($matches);
            $this->trace->step('ad_message', $read === count($verified) ? 'read' : 'partial', ['total' => $read]);
            $this->trace->step('offer_match', isset($matches['direct']) ? 'found' : 'unconfirmed', ['total' => $matches['direct'] ?? 0]);
        }

        return [
            'country' => $country, 'checked_on' => now('UTC')->toDateString(),
            'partial' => $partial,
            'competitors' => array_slice([...$verified, ...$others], 0, 2),
        ];
    }

    private function publicAd(array $ad, ?array $message = null): array
    {
        unset($ad['asset_id']);

        return [...$ad, 'summary' => $message['summary'] ?? null, 'offer_match' => $message['offer_match'] ?? null];
    }
}
