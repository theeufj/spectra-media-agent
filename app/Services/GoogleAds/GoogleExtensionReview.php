<?php

namespace App\Services\GoogleAds;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\Strategy;
use App\Services\Campaigns\AdvertisingEvidence;
use App\Services\GoogleAds\CommonServices\ReadCampaignConfiguration;
use App\Services\GoogleAds\CommonServices\VerifySingleSearchLandingPage;

/** Read-only review of approved, single-destination Search campaigns. Never creates or attaches an asset. */
class GoogleExtensionReview
{
    // Same campaign-level coverage goals as AdExtensionAgent, excluding assets that route clicks elsewhere.
    private const CALLOUT_TARGET = 4;

    public function __construct(private AdvertisingEvidence $evidence) {}

    public function review(Campaign $campaign, Strategy $strategy): array
    {
        $customer = $campaign->customer;
        $account = $customer?->cleanGoogleCustomerId() ?? '';
        $resource = $campaign->googleAdsResourceName();
        if (! $customer || $campaign->customer_id !== $customer->id || $customer->is_sandbox
            || $campaign->status !== CampaignStatus::Active || $campaign->hasPassedEndDate()
            || ! $strategy->signed_off_at || $strategy->campaign_id !== $campaign->id
            || ! ctype_digit($account) || ! $resource || ! preg_match('#^customers/'.$account.'/campaigns/\d+$#D', $resource)
            || ! in_array($strategy->reusableGoogleCampaignId(), [$resource, basename($resource)], true)
            || ! ($url = VerifySingleSearchLandingPage::reviewedUrl($strategy))) {
            return $this->blocked('single_page_approval_unverified');
        }

        $verifier = app(VerifySingleSearchLandingPage::class, ['customer' => $customer]);
        if ($verifier->inspect($account, $resource, $url) !== []) {
            return $this->blocked('single_page_destinations_unverified');
        }

        $reader = app(ReadCampaignConfiguration::class, ['customer' => $customer]);
        $links = $reader->campaignTextAssets($account, $resource);
        $ads = array_filter($reader->ads($account, $resource), static fn ($row) => ($row['campaign']['resourceName'] ?? null) === $resource && ($row['campaign']['status'] ?? null) === 'ENABLED'
            && ($row['adGroup']['status'] ?? null) === 'ENABLED' && ($row['adGroupAd']['status'] ?? null) === 'ENABLED');
        if (! $ads) {
            return $this->blocked('single_page_serving_ads_unverified');
        }
        // A changed local approval or different account invalidates the check, even if the old URL still serves.
        $fresh = $strategy->fresh(['campaign.customer']);
        if (! $fresh?->signed_off_at || $fresh->campaign_id !== $campaign->id
            || $fresh->campaign->status !== CampaignStatus::Active || $fresh->campaign->hasPassedEndDate()
            || $fresh->campaign->customer_id !== $customer->id || $fresh->campaign->customer?->cleanGoogleCustomerId() !== $account
            || $fresh->campaign->googleAdsResourceName() !== $resource || $fresh->reusableGoogleCampaignId() !== $strategy->reusableGoogleCampaignId()
            || VerifySingleSearchLandingPage::reviewedUrl($fresh) !== $url) {
            return $this->blocked('single_page_approval_changed');
        }

        $existing = $eligible = [];
        foreach ($links as $row) {
            $link = $row['campaignAsset'] ?? [];
            $field = $link['fieldType'] ?? null;
            $label = match ($field) {
                'CALLOUT' => $row['asset']['calloutAsset']['calloutText'] ?? null,
                'STRUCTURED_SNIPPET' => $row['asset']['structuredSnippetAsset']['header'] ?? null,
                default => null,
            };
            if (($row['campaign']['resourceName'] ?? null) !== $resource || ! is_string($label) || trim($label) === '') {
                return $this->blocked('campaign_text_inventory_unverified');
            }
            $key = mb_strtolower(trim($label));
            $existing[$field][$key] = true;
            if (($link['status'] ?? null) === 'ENABLED' && ($link['primaryStatus'] ?? null) === 'ELIGIBLE') {
                $eligible[$field][$key] = true;
            }
        }
        $callouts = count($eligible['CALLOUT'] ?? []);
        $snippets = count($eligible['STRUCTURED_SNIPPET'] ?? []);
        $result = ['single_page_verified' => true, 'eligible_callouts' => $callouts, 'eligible_snippets' => $snippets,
            'proposed_callouts' => 0, 'proposed_snippets' => 0, 'proposal' => []];
        if ($callouts >= self::CALLOUT_TARGET && $snippets >= 1) {
            return $result + ['status' => 'verified', 'reason' => 'single_page_text_assets_eligible'];
        }
        $proposal = $this->propose($fresh, $existing, max(0, self::CALLOUT_TARGET - $callouts), $snippets === 0, $ads, $url);
        if (! $proposal['callouts'] && ! $proposal['structured_snippet']) {
            return $result + ['status' => 'blocked', 'reason' => 'no_unused_verified_text_assets'];
        }
        $result['proposal'] = $proposal;
        $result['proposed_callouts'] = count($proposal['callouts']);
        $result['proposed_snippets'] = (int) ($proposal['structured_snippet'] !== null);

        return $result + ['status' => 'staged', 'reason' => 'single_page_text_assets_for_review'];
    }

    private function blocked(string $reason): array
    {
        return ['status' => 'blocked', 'reason' => $reason, 'single_page_verified' => false,
            'eligible_callouts' => null, 'eligible_snippets' => null, 'proposed_callouts' => 0, 'proposed_snippets' => 0, 'proposal' => []];
    }

    /** Use only signed labels found on the reviewed page or complete sentences in a signed, serving RSA. */
    private function propose(Strategy $strategy, array $existing, int $needed, bool $needsSnippet, array $ads, string $url): array
    {
        $candidates = $strategy->ad_extensions['callouts'] ?? $strategy->bidding_strategy['callouts'] ?? [];
        $snippets = $strategy->ad_extensions['structured_snippets'] ?? $strategy->bidding_strategy['structured_snippets'] ?? [];
        $pageText = '';
        if ($candidates || $snippets) {
            $landing = $this->evidence->url(explode('#', (string) $strategy->campaign->landing_page_url, 2)[0]);
            $pageText = $this->evidence->pages($strategy->campaign->customer)[$landing]['content'] ?? '';
        }
        $callouts = [];
        foreach ((array) $candidates as $text) {
            if ($this->supported($text, $pageText)) {
                $callouts[mb_strtolower($text)] = $text;
            }
        }
        // Single-page launches may have no configured extensions at all. Never trim a claim to fit
        // or lift a price without its currency, term and spend qualification.
        foreach ($ads as $row) {
            $ad = GoogleAdStrengthRepair::ad($row);
            if (! $ad['is_rsa'] || $ad['final_urls'] !== [$url] || ! GoogleAdStrengthRepair::reviewed($ad)) {
                continue;
            }
            foreach ($strategy->execution_result['metadata']['google_search_baseline']['ads'] ?? [] as $signed) {
                if (($signed['resource'] ?? '') !== $ad['resource_name'] || ! $ad['resource_name']) {
                    continue;
                }
                foreach (array_intersect($ad['descriptions'], $signed['descriptions'] ?? []) as $description) {
                    foreach (preg_split('/\.\s+(?=\p{Lu})/u', rtrim($description, '.')) ?: [] as $sentence) {
                        if ($this->safeLabel($sentence) && str_contains($sentence, ' ')) {
                            $callouts[mb_strtolower($sentence)] = $sentence;
                        }
                    }
                }
            }
        }
        $callouts = array_slice(array_values(array_diff_key($callouts, $existing['CALLOUT'] ?? [])), 0, $needed);
        $snippet = null;
        if ($needsSnippet) {
            foreach (isset($snippets['header']) ? [$snippets] : (array) $snippets as $item) {
                $header = $item['header'] ?? null;
                $values = $item['values'] ?? [];
                if (! $this->safeLabel($header) || isset($existing['STRUCTURED_SNIPPET'][mb_strtolower($header)])
                    || ! is_array($values) || ! array_is_list($values) || count($values) < 3 || count($values) > 10
                    || ! array_all($values, fn ($value) => $this->supported($value, $pageText))
                    || count(array_unique(array_map('mb_strtolower', $values))) !== count($values)) {
                    continue;
                }
                $snippet = ['header' => $header, 'values' => $values];
                break;
            }
        }

        return ['callouts' => $callouts, 'structured_snippet' => $snippet];
    }

    private function supported(mixed $value, string $text): bool
    {
        return $this->safeLabel($value) && preg_match('/(?<!\w)'.preg_quote($value, '/').'(?!\w)/iu', $text) === 1;
    }

    private function safeLabel(mixed $value): bool
    {
        return is_string($value) && mb_strwidth($value) <= 25
            && preg_match("/^\\p{L}[\\p{L}\\p{M} '&’-]*\\p{L}$/uD", $value) === 1;
    }
}
