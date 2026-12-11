<?php

namespace App\Services\Campaigns;

use App\Models\Campaign;
use App\Services\DeploymentService;

/** Resolve each Google campaign once, including the legacy parent ID. */
final class GoogleCampaignResources
{
    /** @return list<string> */
    public static function forCampaign(Campaign $campaign): array
    {
        ['resources' => $resources, 'errors' => $errors] = self::inspect($campaign);
        if ($errors !== []) {
            throw new \RuntimeException(implode(' ', $errors));
        }

        return $resources;
    }

    /**
     * A shutdown must still try every valid target if another ID cannot be resolved.
     *
     * @return array{resources: list<string>, errors: list<string>, entries: array<string, array>}
     */
    public static function inspect(Campaign $campaign): array
    {
        $ids = [$campaign->google_ads_campaign_id];
        $errors = [];
        $firstGoogle = true;
        // Use the same launch-account binding and ambiguous ownership rules
        // as billing. Expose old execution-result IDs only on this read view.
        $view = clone $campaign;
        $view->setRelation('strategies', $campaign->strategies()->orderBy('id')->get());
        foreach ($view->strategies as $strategy) {
            if (DeploymentService::normalizePlatform((string) $strategy->platform) !== 'google' && ! $strategy->google_ads_campaign_id) {
                continue;
            }
            $platformIds = $strategy->execution_result['platform_ids'] ?? [];
            $id = $strategy->google_ads_campaign_id ?: ($platformIds['campaign'] ?? $platformIds['campaign_id'] ?? null);
            if (! $id && ($strategy->isDeployed() || $strategy->deployment_status === 'deploy_unverified')
                && ! ($firstGoogle && $campaign->google_ads_campaign_id)) {
                $errors[] = "Google campaign ID missing for deployed strategy {$strategy->id}.";
            }
            if (is_string($id) || is_int($id)) {
                $strategy->google_ads_campaign_id = (string) $id;
            }
            $ids[] = $id;
            $firstGoogle = false;
        }

        $account = $campaign->customer?->cleanGoogleCustomerId() ?? '';
        $entries = collect(CampaignResourceInventory::entries($view))
            ->where('platform', 'google')->keyBy('resource_name')->all();
        $resources = [];
        foreach ($ids as $id) {
            if ($id === null || $id === '') {
                continue;
            }
            if (! ctype_digit($account)) {
                $errors[] = 'Google ad account is missing.';
                break;
            }
            $id = is_int($id) || is_string($id) ? (string) $id : '';
            $resource = ctype_digit($id) ? "customers/{$account}/campaigns/{$id}" : $id;
            if (! preg_match("#^customers/{$account}/campaigns/[1-9][0-9]*$#D", $resource) || ! isset($entries[$resource])) {
                $errors[] = "Google campaign identifier is invalid or belongs to another account for campaign {$campaign->id}.";

                continue;
            }
            $resources[$resource] = $resource;
        }

        return ['resources' => array_values($resources), 'errors' => array_values(array_unique($errors)), 'entries' => $entries];
    }
}
