<?php

namespace App\Services\GoogleAds;

use App\Features\AutoHealing;
use App\Models\Campaign;
use App\Models\Setting;
use App\Models\Strategy;
use App\Services\Campaigns\SingleGoogleSearchLandingPage;
use App\Services\GoogleAds\CommonServices\ReadCampaignConfiguration;
use App\Services\GoogleAds\CommonServices\VerifySingleSearchLandingPage;
use Laravel\Pennant\Feature;

/** Prepare supplemental text for owner review. Never replace, unpin, publish or reserve a live repair. */
class GoogleStrengthReview
{
    public function __construct(private GoogleAdStrengthRepair $guard) {}

    public function review(Campaign $campaign, Strategy $strategy, ?string $expectedFingerprint = null): array
    {
        $before = $this->observe($campaign, $strategy, $expectedFingerprint);
        if (! isset($before['ad'])) {
            return $before;
        }
        $ad = $before['ad'];
        $fingerprint = GoogleAdStrengthRepair::copyFingerprint($ad);
        $details = [
            'ad_resource' => $ad['resource_name'], 'copy_fingerprint' => $fingerprint, 'ad_strength' => $ad['ad_strength'],
            'existing_headlines' => count($ad['headlines']), 'existing_descriptions' => count($ad['descriptions']),
        ];
        if ($details['existing_headlines'] >= 15 && $details['existing_descriptions'] >= 4) {
            return ['status' => 'blocked', 'reason' => 'no_free_asset_slots'] + $details;
        }

        // One bounded generation loop for exactly one observed ad. No repair attempt or new campaign copy is saved.
        $attempts = 1;
        $score = $fallback = null;
        $options = [];
        try {
            $reviewed = app(GenerateReviewedRsaCopy::class)->generate($before['campaign'], $before['strategy'],
                array_intersect_key($ad, array_flip(['ad_strength', 'action_items', 'headlines', 'descriptions'])),
                static function (array $history) use (&$attempts): void {
                    $attempts = max($attempts, (int) (end($history)['attempt'] ?? 1));
                });
            $score = $reviewed['review']['gemini_feedback']['overall_score'];
            $options = $this->options($ad, $reviewed['copy']);
            if (! $options) {
                $fallback = 'no_new_assets';
            }
        } catch (\Throwable $e) {
            report($e);
            $fallback = match (true) {
                $e instanceof RsaCopyReviewRejected => 'review_rejected',
                $e instanceof RsaCopyReviewUnavailable => 'review_unavailable',
                $e instanceof InvalidGeneratedRsaCopy => 'invalid_generated_copy',
                default => 'generation_unavailable',
            };
        }

        $after = $this->observe($campaign, $strategy, $fingerprint);
        if (! isset($after['ad']) || $after['campaign']->googleAdsResourceName() !== $before['campaign']->googleAdsResourceName()
            || ! $after['strategy']->signed_off_at->equalTo($before['strategy']->signed_off_at)
            || $after['ad']['final_urls'] !== $ad['final_urls'] || $after['ad']['headline_assets'] !== $ad['headline_assets']
            || $after['ad']['description_assets'] !== $ad['description_assets']) {
            return ['status' => 'skipped', 'reason' => 'ad_changed_during_review', 'attempts' => $attempts] + $details;
        }
        if ($fallback !== null) {
            // Never recover a failed review by using any part of the rejected draft.
            $options = $this->approvedSentences($after['strategy'], $ad);
            $score = null;
            $details['fallback_reason'] = $fallback;
        }
        if (! $options) {
            return ['status' => 'blocked', 'reason' => $fallback, 'attempts' => $attempts] + $details;
        }

        return ['status' => 'staged', 'reason' => GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED,
            'source' => $fallback === null ? 'reviewed_draft' : 'approved_description',
            'copy' => $options, 'reviewer_score' => $score, 'attempts' => $attempts] + $details;
    }

    private function observe(Campaign $campaign, Strategy $strategy, ?string $expectedFingerprint): array
    {
        $fresh = Campaign::with('customer')->where('customer_id', $campaign->customer_id)->find($campaign->id);
        $signed = $fresh?->strategies()->find($strategy->id);
        $customer = $fresh?->customer;
        if (! $fresh || ! $customer || ! $signed || ! $signed->signed_off_at || $signed->campaign_type !== 'search'
            || ! str_contains(strtolower($signed->platform), 'google') || ! empty($signed->bidding_strategy['search_offer_groups'])) {
            return ['status' => 'skipped', 'reason' => 'signed_search_strategy_required'];
        }
        $signed->setRelation('campaign', $fresh);
        $hold = $this->guard->mutationBlocked($fresh, $signed, rewritesSearchCopy: true);
        if ($hold !== GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED) {
            return ['status' => 'skipped', 'reason' => $hold ?? 'copy_unlocked'];
        }
        // The approval hold is checked before other mutation holds. Keep customer opt-outs and funding checks.
        $blocked = match (true) {
            (bool) $fresh->spend_safety_hold => 'spend_safety_hold',
            $customer->service_type === 'setup_only' => 'setup_only',
            ! Feature::for($customer)->active(AutoHealing::class) => 'auto_healing_disabled',
            Setting::get('managed_billing_enabled', true) && ! $customer->isSelfFundedAds()
                && ! $customer->adSpendCredit()->first()?->canRunCampaigns() => 'ad_spend_unfunded',
            default => null,
        };
        if ($blocked) {
            return ['status' => 'skipped', 'reason' => $blocked];
        }
        $account = $customer->cleanGoogleCustomerId();
        $resource = $fresh->googleAdsResourceName();
        if (! ctype_digit($account) || ! $resource || ! preg_match("#^customers/{$account}/campaigns/\d+$#D", $resource)
            || ! in_array($signed->reusableGoogleCampaignId(), [$resource, basename($resource)], true)
            || ! preg_match("#^customers/{$account}/adGroups/(\d+)$#D", (string) $signed->google_ads_ad_group_id, $group)) {
            return ['status' => 'skipped', 'reason' => 'google_strategy_target_changed'];
        }
        $single = SingleGoogleSearchLandingPage::required($signed);
        $url = $single ? VerifySingleSearchLandingPage::reviewedUrl($signed) : null;
        if ($single && ! $url) {
            return ['status' => 'blocked', 'reason' => 'reviewed_url_missing'];
        }
        $reader = app(ReadCampaignConfiguration::class, ['customer' => $customer]);
        foreach ($reader->ads($account, $resource) as $row) {
            $ad = GoogleAdStrengthRepair::ad($row);
            if (($row['campaign']['resourceName'] ?? null) !== $resource
                || ! preg_match("#^customers/{$account}/adGroupAds/{$group[1]}~\d+$#D", $ad['resource_name'])
                || ! $ad['is_rsa'] || $ad['campaign_status'] !== 'ENABLED' || $ad['ad_group_status'] !== 'ENABLED' || $ad['status'] !== 'ENABLED'
                || ! GoogleAdStrengthRepair::reviewed($ad) || ! in_array($ad['ad_strength'], ['POOR', 'AVERAGE'], true)
                || ($expectedFingerprint !== null && $expectedFingerprint !== GoogleAdStrengthRepair::copyFingerprint($ad))) {
                continue;
            }
            if (empty($ad['final_urls']) || ($single && $ad['final_urls'] !== [$url])) {
                return ['status' => 'blocked', 'reason' => 'ad_destination_changed'];
            }

            return ['ad' => $ad, 'campaign' => $fresh, 'strategy' => $signed];
        }

        return ['status' => 'skipped', 'reason' => 'weak_ad_not_confirmed'];
    }

    /** Only exact strings, with no new prices, numbers or links, that fit alongside all existing assets. */
    private function options(array $ad, array $candidate): array
    {
        $key = static fn (string $text) => preg_replace('/[^\pL\pN]/u', '', mb_strtolower($text));
        $options = [];
        foreach (['headlines' => [15, 30], 'descriptions' => [4, 90]] as $field => [$slots, $limit]) {
            $seen = array_fill_keys(array_map($key, $ad[$field]), true);
            $options[$field] = [];
            foreach ($candidate[$field] as $text) {
                $id = $key($text);
                if ($id === '' || isset($seen[$id]) || mb_strwidth($text) > $limit
                    || preg_match('/[\pN\p{Sc}{}@]|:\/\/|\w\.\w/iu', $text)) {
                    continue;
                }
                if (count($ad[$field]) + count($options[$field]) >= $slots) {
                    break;
                }
                $options[$field][] = $text;
                $seen[$id] = true;
            }
        }
        if (! $options['headlines'] && ! $options['descriptions']) {
            return [];
        }
        GoogleAdStrengthRepair::copy([...$ad['headlines'], ...$options['headlines']], [...$ad['descriptions'], ...$options['descriptions']]);

        return $options;
    }

    private function approvedSentences(Strategy $strategy, array $ad): array
    {
        foreach ($strategy->execution_result['metadata']['google_search_baseline']['ads'] ?? [] as $approved) {
            if (($approved['resource'] ?? null) === $ad['resource_name'] && ($approved['final_urls'] ?? []) === $ad['final_urls']
                && $this->guard->sameCopy($ad, $approved)) {
                $sentences = [];
                foreach ($ad['descriptions'] as $description) {
                    foreach (preg_split('/(?<=[.!?])\s+/u', $description) as $sentence) {
                        if (! preg_match('/\b(?:fee|fees|costs?|spend|billing|monthly|price|separate)\b/iu', $sentence)) {
                            $sentences[] = $sentence;
                        }
                    }
                }

                return $this->options($ad, ['headlines' => $sentences, 'descriptions' => []]);
            }
        }

        return [];
    }
}
