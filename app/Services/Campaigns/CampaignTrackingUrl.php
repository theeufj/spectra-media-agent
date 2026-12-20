<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Models\Strategy;
use App\Services\DeploymentService;

class CampaignTrackingUrl
{
    /** Keep the verified destination intact. Google appends the suffix when the sitelink is clicked. */
    public static function googleSearchSitelinkSuffix(string $url, Strategy $strategy): ?string
    {
        if ($strategy->campaign_type !== 'search' || (int) $strategy->campaign_id < 1
            || DeploymentService::normalizePlatform((string) $strategy->platform) !== 'google') {
            return null;
        }

        $tracking = [
            'utm_source' => 'google',
            'utm_medium' => 'search',
            'utm_campaign' => 'spectra_'.$strategy->campaign_id,
            'utm_content' => 'sitelink',
        ];
        // Existing query parameters belong to the destination owner. Never add a second value.
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $parameter) {
            $key = strtolower(urldecode(explode('=', $parameter, 2)[0]));
            unset($tracking[$key]);
        }

        return $tracking === [] ? null : http_build_query($tracking);
    }

    public static function forStrategy(string $url, Campaign $campaign, Strategy $strategy, string $platform, ?string $offer = null): string
    {
        [$url, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');

        $tracking = [
            'utm_source' => $platform,
            'utm_medium' => $strategy->campaign_type ?? ($platform === 'facebook' ? 'social' : 'cpc'),
            'utm_campaign' => 'spectra_'.$campaign->id,
            'utm_content' => 'strategy_'.$strategy->id.($offer === null ? '' : '_offer_'.$offer),
        ];

        $parameters = array_filter(explode('&', $query), static function (string $parameter) use ($tracking): bool {
            $key = urldecode(explode('=', $parameter, 2)[0]);

            return $parameter !== '' && ! array_key_exists($key, $tracking);
        });
        $parameters[] = http_build_query($tracking);

        return $path.'?'.implode('&', $parameters).($fragment === null ? '' : '#'.$fragment);
    }
}
