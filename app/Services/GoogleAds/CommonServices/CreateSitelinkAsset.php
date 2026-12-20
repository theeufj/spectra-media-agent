<?php

namespace App\Services\GoogleAds\CommonServices;

use App\Models\Strategy;
use App\Services\Campaigns\CampaignTrackingUrl;
use App\Services\GoogleAds\BaseGoogleAdsService;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsException;
use Google\Ads\GoogleAds\V26\Common\SitelinkAsset;
use Google\Ads\GoogleAds\V26\Enums\AssetTypeEnum\AssetType;
use Google\Ads\GoogleAds\V26\Resources\Asset;
use Google\Ads\GoogleAds\V26\Services\AssetOperation;
use Google\Ads\GoogleAds\V26\Services\MutateAssetsRequest;

class CreateSitelinkAsset extends BaseGoogleAdsService
{
    /**
     * Create a Sitelink Asset.
     *
     * @param  string  $linkText  The visible text for the sitelink (max 25 chars)
     * @param  string  $description1  First line of description (max 35 chars)
     * @param  string  $description2  Second line of description (max 35 chars)
     * @param  string  $finalUrl  The landing page URL
     * @return string|null Resource name of the created Asset
     */
    public function __invoke(string $customerId, string $linkText, string $description1, string $description2, string $finalUrl, Strategy $strategy): ?string
    {
        if (! $this->customer) {
            return null;
        }
        $links = app(\App\Services\Campaigns\AdvertisingEvidence::class)->sitelinks($this->customer,
            [['text' => $linkText, 'url' => $finalUrl, 'desc1' => $description1, 'desc2' => $description2]], 1);
        $link = $links[0] ?? null;
        // This low-level writer must not silently substitute a different destination.
        if (! $link || $link['text'] !== $linkText || $link['url'] !== app(\App\Services\Campaigns\AdvertisingEvidence::class)->url($finalUrl)) {
            return null;
        }
        [$linkText, $description1, $description2] = [$link['text'], $link['desc1'], $link['desc2']];
        $this->ensureClient();

        $sitelinkAsset = new SitelinkAsset(['link_text' => $linkText]);
        if ($description1 !== '' && $description2 !== '') {
            $sitelinkAsset->setDescription1($description1);
            $sitelinkAsset->setDescription2($description2);
        }

        $asset = new Asset([
            'name' => 'Sitelink: '.$linkText.' - '.uniqid(),
            'type' => AssetType::SITELINK,
            'sitelink_asset' => $sitelinkAsset,
            'final_urls' => [$finalUrl],
        ]);

        $suffix = CampaignTrackingUrl::googleSearchSitelinkSuffix($finalUrl, $strategy);
        if ($suffix !== null) {
            $asset->setFinalUrlSuffix($suffix);
        }

        $assetOperation = new AssetOperation;
        $assetOperation->setCreate($asset);

        try {
            $assetServiceClient = $this->client->getAssetServiceClient();
            $response = $assetServiceClient->mutateAssets(new MutateAssetsRequest([
                'validate_only' => $this->dryRun,
                'customer_id' => $customerId,
                'operations' => [$assetOperation],
            ]));

            $assetResourceName = $response->getResults()[0]->getResourceName();
            $this->logInfo("Created Sitelink Asset: $assetResourceName");

            return $assetResourceName;
        } catch (GoogleAdsException $e) {
            $this->logError('Failed to create Sitelink Asset: '.$e->getMessage(), $e);

            return null;
        }
    }
}
