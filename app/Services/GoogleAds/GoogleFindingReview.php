<?php

namespace App\Services\GoogleAds;

use App\Features\AutoHealing;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Strategy;
use App\Services\Campaigns\SingleGoogleSearchLandingPage;
use App\Services\Observatory\AgentTrace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Pennant\Feature;

/** Review-only receipts. These activities are never consumable by the deployment or recommendation workers. */
final class GoogleFindingReview
{
    public const COPY = 'search_copy_suggestions';

    public const EXTENSIONS = 'search_extension_suggestions';

    public function __construct(private AgentTrace $trace, private GoogleAdStrengthRepair $guard) {}

    public function approvedSearch(Campaign $campaign): ?Strategy
    {
        $strategy = $this->guard->strategyForCampaign($campaign);
        if (! $strategy?->signed_off_at || $strategy->campaign_type !== 'search'
            || ! in_array($strategy->deployment_status, Strategy::DEPLOYED_STATUSES, true)
            || $strategy->deployment_error || $campaign->platform_status !== 'ENABLED'
            || ! in_array($this->guard->mutationBlocked($campaign, $strategy), [null, 'single_landing_page_restricts_extensions'], true)
            || ! Feature::for($campaign->customer)->active(AutoHealing::class)) {
            return null;
        }

        return $strategy;
    }

    /** A signed single page excludes sitelinks by design. Require live evidence before clearing that warning. */
    public function extensions(Campaign $campaign, Strategy $strategy): ?string
    {
        if (! SingleGoogleSearchLandingPage::required($strategy)) {
            return 'single_page_not_required';
        }
        $review = app(GoogleExtensionReview::class)->review($campaign, $strategy);
        $verified = $review['single_page_verified'] === true;
        $this->trace->step('sitelink_policy', $verified ? 'verified' : 'unverified', [
            'reason' => $verified ? 'single_landing_page_confirmed' : $review['reason'],
            'action' => 'exclude_sitelinks', 'strategy_id' => $strategy->id, 'submitted' => false,
        ], $campaign->id);
        $proposal = $review['proposal'];
        unset($review['proposal']);

        if ($verified && $review['status'] === 'staged') {
            $key = $this->key($strategy, $proposal);
            $this->save($campaign, $strategy, self::EXTENSIONS, $key, $proposal, $review);
        }

        $this->trace->step('extension_review', $review['status'], [...$review, 'submitted' => false], $campaign->id);

        return $verified && in_array($review['status'], ['staged', 'verified'], true) ? null : $review['reason'];
    }

    public function strength(Campaign $campaign, Strategy $strategy): void
    {
        $snapshot = $strategy->execution_result['metadata']['google_readiness'] ?? [];
        $weak = collect($snapshot['ad_strength']['unresolved'] ?? [])->firstWhere('reason', 'weak_ad_strength');
        $fingerprint = $weak['copy_fingerprint'] ?? '';
        if (($snapshot['skip_reason'] ?? null) !== GoogleAdStrengthRepair::COPY_APPROVAL_REQUIRED
            || ($snapshot['campaign_resource'] ?? null) !== $campaign->googleAdsResourceName()
            || ($snapshot['ad_strength']['checked'] ?? false) !== true
            || ! preg_match('/^[a-f0-9]{64}$/D', $fingerprint) || empty($weak['ad_resource'])
            || empty($weak['observed_at']) || ! Carbon::parse($weak['observed_at'])->between(now()->subHours(3), now())) {
            $this->trace->step('strength_review', 'skipped', ['reason' => 'no_recent_locked_weak_ad'], $campaign->id);

            return;
        }

        $key = $this->key($strategy, [$weak['ad_resource'], $fingerprint]);
        if ($this->previous($campaign, self::COPY, $key)) {
            return;
        }
        // Bound failed attempts as well as successes. This lock is independent of all campaign and delivery leases.
        if (! Cache::add('search-copy-review:'.$campaign->id, true, now()->addDay())) {
            $this->trace->step('strength_review', 'skipped', ['reason' => 'review_cooldown'], $campaign->id);

            return;
        }
        $review = app(GoogleStrengthReview::class)->review($campaign, $strategy, $fingerprint);
        $proposal = $review['copy'] ?? [];
        unset($review['copy']);
        if ($review['status'] === 'staged') {
            if (($review['ad_resource'] ?? '') !== $weak['ad_resource'] || ($review['copy_fingerprint'] ?? '') !== $fingerprint) {
                $this->trace->step('strength_review', 'blocked', ['reason' => 'review_target_mismatch'], $campaign->id);

                return;
            }
            $review['proposed_headlines'] = count($proposal['headlines']);
            $review['proposed_descriptions'] = count($proposal['descriptions']);
            $this->save($campaign, $strategy, self::COPY, $key, $proposal, $review);
        }
        $this->trace->step('strength_review', $review['status'] === 'staged' ? 'needs_review' : $review['status'],
            [...$review, 'submitted' => false], $campaign->id);
    }

    /** Compare a later hourly Google observation with the same ad. Never credit an unpublished suggestion. */
    public function followUp(Campaign $campaign, Strategy $strategy, array $snapshot): void
    {
        if (empty($snapshot['ad_strength']['checked']) || empty($snapshot['ad_strength']['observations'])) {
            return;
        }
        $previous = $this->records($campaign, self::COPY)->where('details->strategy_id', $strategy->id)->latest('id')->first();
        if (! $previous) {
            return;
        }
        $details = $previous->details;
        $observed = collect($snapshot['ad_strength']['observations'])->firstWhere('ad_resource', $details['ad_resource']);
        if (! $observed || empty($observed['observed_at']) || Carbon::parse($observed['observed_at'])->lte($previous->created_at)
            || empty($observed['copy_fingerprint']) || ($observed['copy_identity_source'] ?? null) !== 'observed') {
            return;
        }
        $this->trace->step('strength_follow_up', 'observed', [
            'before' => $details['ad_strength'], 'observed' => $observed['evidence']['ad_strength'] ?? 'UNKNOWN',
            'checked_at' => $observed['observed_at'], 'review_run' => $previous->getAttribute('run_id'),
            'reason' => $observed['copy_fingerprint'] === $details['copy_fingerprint'] ? 'original_copy_unchanged' : 'different_copy_observed',
            'submitted' => false,
        ], $campaign->id);
    }

    private function key(Strategy $strategy, array $identity): string
    {
        return hash('sha256', json_encode([$strategy->id, $strategy->signed_off_at, $strategy->google_ads_campaign_id,
            $strategy->bidding_strategy['landing_page_url'] ?? null, $identity], JSON_THROW_ON_ERROR));
    }

    /** @return \Illuminate\Database\Eloquent\Builder<AgentActivity> */
    private function records(Campaign $campaign, string $action): \Illuminate\Database\Eloquent\Builder
    {
        return AgentActivity::where('customer_id', $campaign->customer_id)->where('campaign_id', $campaign->id)
            ->where('action', $action)->where('status', 'staged')->where('created_at', '>=', now()->subDays(90));
    }

    private function previous(Campaign $campaign, string $action, string $key): bool
    {
        $record = $this->records($campaign, $action)->where('details->review_key', $key)->latest('id')->first();
        if ($record) {
            $this->trace->step('review_retained', 'staged', ['operation' => $action, 'review_run' => $record->getAttribute('run_id'),
                'reason' => 'unchanged_review_already_staged', 'submitted' => false], $campaign->id);
        }

        return (bool) $record;
    }

    private function save(Campaign $campaign, Strategy $strategy, string $action, string $key, array $proposal, array $review): void
    {
        Cache::lock('search-review:'.$campaign->id.':'.$action, 30)->block(5, function () use ($campaign, $strategy, $action, $key, $proposal, $review) {
            if ($this->previous($campaign, $action, $key)) {
                return;
            }
            $type = $action === self::COPY ? 'ad copy' : 'text extensions';
            AgentActivity::record('creative', $action, "Prepared Google Search {$type} for review. Nothing was published.",
                $campaign->customer_id, $campaign->id,
                [...$review, 'strategy_id' => $strategy->id, 'submitted' => false, 'review_key' => $key, 'draft_assets' => $proposal], 'staged');
        });
    }
}
