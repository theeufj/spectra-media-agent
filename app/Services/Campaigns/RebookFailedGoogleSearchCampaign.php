<?php

namespace App\Services\Campaigns;

use App\Enums\CampaignStatus;
use App\Jobs\DeployCampaign;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\Strategy;
use App\Models\User;
use App\Policies\CampaignPolicy;
use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Shift a never-submitted fixed Search draft without carrying over its launch approval. */
final class RebookFailedGoogleSearchCampaign
{
    /** Returns false when this draft already starts on the advertiser's current calendar date. */
    public function rebook(Campaign $campaign, Strategy $strategy, User $owner, string $expectedLaunchId): bool
    {
        $this->authorize($campaign, $owner);
        if (! Str::isUuid($expectedLaunchId) || $strategy->campaign_id !== $campaign->id) {
            throw ValidationException::withMessages(['campaign_id' => 'The selected strategy and failed launch must belong to this campaign.']);
        }

        // Match both the deferred leg lock and the normal/legacy deploy job identities.
        $keys = ['launch-leg:'.$expectedLaunchId,
            UniqueLock::getKey(new DeployCampaign($campaign)),
            UniqueLock::getKey(new DeployCampaign($campaign, strategyId: $strategy->id, launchId: $expectedLaunchId))];
        $locks = [];
        try {
            foreach ($keys as $key) {
                $lock = Cache::lock($key, 180);
                if (! $lock->get()) {
                    throw ValidationException::withMessages(['campaign_id' => 'Another launch operation is in progress for this campaign.']);
                }
                $locks[] = $lock;
            }

            return DB::transaction(function () use ($campaign, $strategy, $owner, $expectedLaunchId): bool {
                $current = Campaign::whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                $this->authorize($current, $owner);
                $strategies = $current->strategies()->orderBy('id')->limit(2)->lockForUpdate()->get();
                $selected = $strategies->first();
                if ($strategies->count() !== 1 || $selected?->id !== $strategy->id) {
                    throw ValidationException::withMessages(['campaign_id' => 'Rebooking requires the same dedicated Google Search strategy.']);
                }
                $selected->setRelation('campaign', $current);
                $cap = GoogleSearchTotalBudget::forStrategy($selected);
                self::assertUnsubmitted($current, $selected, $expectedLaunchId);

                $zone = $current->customer?->timezone;
                if ($cap === null || ! is_string($zone) || ! in_array($zone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)) {
                    throw ValidationException::withMessages(['campaign_id' => 'Verify the approved fixed budget and advertiser timezone before changing the dates.']);
                }
                $today = CarbonImmutable::today($zone);
                if ($cap['start_date'] === $today->toDateString()) {
                    return false;
                }
                if ($cap['start_date'] > $today->toDateString()) {
                    throw ValidationException::withMessages(['campaign_id' => 'This draft already has an upcoming approved start date.']);
                }

                $offset = (int) CarbonImmutable::parse($cap['start_date'], 'UTC')->diffInDays(CarbonImmutable::parse($cap['end_date'], 'UTC'));
                $dates = ['start_date' => $today->toDateString(), 'end_date' => $today->addDays($offset)->toDateString()];
                $nextBudget = [...$cap, ...$dates];
                $state = $current->search_delivery_state ?? [];
                $previousResearch = $state['market_research']['request_id'] ?? null;
                $previousApproval = $current->budget_confirmed_at?->toIso8601String();
                // An older research job must not publish under its previous request ID.
                unset($state['market_research']);
                $current->update([
                    ...$dates,
                    'spend_guardrails' => [...$current->spend_guardrails, 'google_total_budget' => $nextBudget],
                    'search_delivery_state' => $state,
                    'approved_daily_budget' => null,
                    'budget_confirmed_at' => null,
                ]);
                $selected->update(['bidding_strategy' => [...$selected->bidding_strategy, 'google_total_budget' => $nextBudget]]);
                ActivityLogger::log('campaign_search_rebooked', 'Rebooked the unlaunched Google Search campaign for fresh review.', $current, [
                    'authorized_owner_id' => $owner->id,
                    'strategy_id' => $selected->id,
                    'previous_launch_id' => $expectedLaunchId,
                    'previous_research_request_id' => $previousResearch,
                    'previous_budget_approved_at' => $previousApproval,
                    'previous_budget' => $cap,
                    'rebooked_budget' => $nextBudget,
                ]);

                return true;
            });
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
        }
    }

    /** Confirm that an existing rebooking still identifies this exact unsubmitted flight. */
    public static function awaitsFreshBudget(Campaign $campaign, Strategy $strategy): bool
    {
        $intentId = $strategy->launch_intent['id'] ?? null;
        if ($campaign->budget_confirmed_at !== null || $campaign->approved_daily_budget !== null
            || ! is_string($intentId) || ! Str::isUuid($intentId) || $strategy->campaign_id !== $campaign->id
            || $campaign->strategies()->count() !== 1) {
            return false;
        }
        try {
            self::assertUnsubmitted($campaign, $strategy, $intentId);
            $cap = GoogleSearchTotalBudget::forStrategy($strategy);
        } catch (ValidationException) {
            return false;
        }

        return $cap !== null && ActivityLog::where('action', 'campaign_search_rebooked')
            ->whereMorphedTo('subject', $campaign)->where('properties->strategy_id', $strategy->id)
            ->where('properties->previous_launch_id', $intentId)->whereJsonContains('properties->rebooked_budget', $cap)->exists();
    }

    private function authorize(Campaign $campaign, User $owner): void
    {
        if (! $campaign->customer || ! $owner->isOwnerOf($campaign->customer) || ! app(CampaignPolicy::class)->deploy($owner, $campaign)) {
            throw new AuthorizationException('Only a current workspace owner may rebook this campaign.');
        }
    }

    private static function assertUnsubmitted(Campaign $campaign, Strategy $strategy, string $expectedLaunchId): void
    {
        $intent = $strategy->launch_intent ?? [];
        if ($campaign->status !== CampaignStatus::Draft || $campaign->pending_admin_deployment_at !== null
            || $strategy->deployment_status !== 'failed' || $strategy->signed_off_at === null
            || ($intent['version'] ?? null) !== 2 || ($intent['id'] ?? null) !== $expectedLaunchId
            || empty($intent['budget_approved_at']) || empty($intent['creative_fingerprint'])
            || isset($intent['started_at']) || isset($intent['platform_submission_started_at']) || isset($intent['campaign_create_checkpoint'])
            || array_key_exists('campaign_create', $intent) || isset($intent['staged_accounts'])
            || ($intent['funding']['code'] ?? null) === 'funded'
            || $strategy->hasDeploymentFootprint() || $strategy->google_ads_ad_group_id
            || Campaign::whereKey($campaign->id)->withDeployedPlatforms()->exists()
            || CampaignSpendGuardrails::automaticChangesSuspended($campaign)
            || DB::table('launch_funding_reservations')->where('strategy_id', $strategy->id)->exists()) {
            throw ValidationException::withMessages(['campaign_id' => 'Only a failed, unfunded draft that has never started deployment may be rebooked.']);
        }
    }
}
