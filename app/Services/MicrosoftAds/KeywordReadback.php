<?php

namespace App\Services\MicrosoftAds;

use App\Models\Campaign;

final class KeywordReadback
{
    public static function ownsGroup(Campaign $campaign, AdGroupService $service, string $group): bool
    {
        if (! $campaign->customer?->microsoft_ads_account_id || ! ctype_digit($group)
            || ! ctype_digit((string) $campaign->microsoft_ads_campaign_id)) {
            return false;
        }

        return array_any($service->getAdGroupsByCampaignId($campaign->microsoft_ads_campaign_id),
            static fn ($row) => (string) ($row['Id'] ?? '') === $group);
    }

    public static function positive(Campaign $campaign, AdGroupService $service, array $receipt): bool
    {
        $group = $receipt['ad_group_resource'] ?? '';
        $id = $receipt['criterion'] ?? '';
        if (! ctype_digit((string) $id) || ! self::ownsGroup($campaign, $service, $group)) {
            return false;
        }

        return array_any($service->getKeywordsByAdGroupId($group), static fn ($keyword) => (string) ($keyword['Id'] ?? '') === $id && ($keyword['Status'] ?? null) === 'Active'
            && strcasecmp($keyword['MatchType'] ?? '', $receipt['match_type']) === 0
            && mb_strtolower(trim($keyword['Text'] ?? '')) === mb_strtolower(trim($receipt['keyword'])));
    }

    public static function negative(AdGroupService $service, string $id, string $text): bool
    {
        $entities = $service->getNegativeKeywordsByCampaignIds([(int) $id]);
        foreach (isset($entities['EntityId']) ? [$entities] : $entities as $entity) {
            if (($entity['EntityType'] ?? null) !== 'Campaign' || (string) ($entity['EntityId'] ?? '') !== $id) {
                continue;
            }
            $rows = $entity['NegativeKeywords']['NegativeKeyword'] ?? [];
            if (array_any(isset($rows['Text']) ? [$rows] : $rows, static fn ($row) => ($row['MatchType'] ?? null) === 'Exact' && mb_strtolower(trim($row['Text'] ?? '')) === mb_strtolower(trim($text)))) {
                return true;
            }
        }

        return false;
    }
}
