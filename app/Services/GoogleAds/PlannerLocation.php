<?php

namespace App\Services\GoogleAds;

use Google\Ads\GoogleAds\V26\Enums\GeoTargetConstantStatusEnum\GeoTargetConstantStatus;
use Google\Ads\GoogleAds\V26\Services\SuggestGeoTargetConstantsRequest;
use Google\Ads\GoogleAds\V26\Services\SuggestGeoTargetConstantsRequest\LocationNames;

/** A market estimate must never silently fall back to a broader or different place. */
class PlannerLocation extends BaseGoogleAdsService
{
    private const ALIASES = [
        'au' => 'Australia', 'nz' => 'New Zealand', 'us' => 'United States',
        'usa' => 'United States', 'gb' => 'United Kingdom', 'uk' => 'United Kingdom',
        'uae' => 'United Arab Emirates',
    ];

    /** @return array{name: string, resource: string}|null */
    public function resolve(string $market): ?array
    {
        $market = trim(preg_replace('/\s+/u', ' ', $market) ?? '');
        if ($market === '' || mb_strlen($market) > 150) {
            return null;
        }
        $parts = array_map('trim', explode(',', $market));
        if (in_array('', $parts, true)) {
            return null;
        }

        $last = strtolower(end($parts));
        $country = self::ALIASES[$last] ?? ucwords($last);
        // CA, IN, GA etc. can mean a state or a country. Ask for the full name.
        if (strlen($country) <= 2 || strlen($parts[0]) <= 2 && count($parts) > 1) {
            return null;
        }
        $countryId = GeoTargets::idFor($country);
        if ($countryId && count($parts) === 1) {
            return ['name' => $country, 'resource' => 'geoTargetConstants/'.$countryId];
        }

        $request = new SuggestGeoTargetConstantsRequest(['locale' => 'en']);
        $code = GeoTargets::countryCodeFor($country);
        if ($code !== null) {
            array_pop($parts);
            $request->setCountryCode($code);
        }
        $request->setLocationNames(new LocationNames(['names' => [implode(', ', $parts)]]));
        $this->ensureClient();
        $response = $this->client->getGeoTargetConstantServiceClient()->suggestGeoTargetConstants($request, [
            'retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 5000],
        ]);

        // Suggestions are fuzzy. Only accept exact names, with any supplied
        // region qualifiers verified against the English canonical hierarchy.
        $matches = [];
        foreach ($response->getGeoTargetConstantSuggestions() as $suggestion) {
            $target = $suggestion->getGeoTargetConstant();
            if (! $target || $target->getStatus() !== GeoTargetConstantStatus::ENABLED
                || ($code !== null && $target->getCountryCode() !== $code)
                || mb_strtolower($target->getName()) !== mb_strtolower($parts[0])
                || ! preg_match('~^geoTargetConstants/[1-9][0-9]*$~D', $target->getResourceName())) {
                continue;
            }
            $canonical = array_map('trim', explode(',', $target->getCanonicalName()));
            if (count($canonical) < 2 || in_array('', $canonical, true)
                || array_diff(array_map('mb_strtolower', $parts), array_map('mb_strtolower', $canonical))) {
                continue;
            }
            $matches[$target->getResourceName()] = [
                'name' => implode(', ', $canonical),
                'resource' => $target->getResourceName(),
            ];
        }

        return count($matches) === 1 ? reset($matches) : null;
    }
}
