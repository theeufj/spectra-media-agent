<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string|null $conversion_webhook_secret
 * @property string $campaign_type
 * @property array<int, array<string, mixed>>|null $creative_concepts
 * @property array<int, array<string, mixed>>|null $creative_candidates
 * @property array<string, mixed>|null $creative_review
 * @property array<string, mixed>|null $creative_release_review
 * @property array<string, mixed>|null $creative_approval
 * @property array<string, mixed>|null $creative_revision
 * @property array<string, mixed>|null $creative_publication
 * @property array<string, mixed>|null $launch_intent
 */
class Strategy extends Model
{
    use HasFactory, HasPublicUuid;

    /**
     * deployment_status values that mean "this strategy is live on the platform".
     *
     * VerifyDeployment moves 'deployed' to 'verified'; ActivateCampaigns then
     * moves 'verified' to 'active' after enabling the platform campaign. All
     * three are live states. Excluding 'active' made health and diagnostic jobs
     * skip precisely the campaigns that had completed activation.
     */
    public const DEPLOYED_STATUSES = ['deployed', 'verified', 'active'];

    /** Live states that still need an ENABLED transition on the platform. */
    public const ACTIVATABLE_STATUSES = ['deployed', 'verified'];

    protected $hidden = ['launch_intent', 'conversion_webhook_secret'];

    public function supportsVideo(): bool
    {
        return ! in_array($this->campaign_type, ['search', 'shopping', 'local_services'], true)
            && ! preg_match('/search|sem/i', $this->platform);
    }

    /** Strategies live on their platform. */
    public function scopeDeployed($query)
    {
        return $query->whereIn('deployment_status', self::DEPLOYED_STATUSES);
    }

    /** Is this strategy live on its platform? */
    public function isDeployed(): bool
    {
        return in_array($this->deployment_status, self::DEPLOYED_STATUSES, true);
    }

    /** These deployments intentionally create a paused campaign for later activation. */
    public function awaitsActivation(): bool
    {
        if (! in_array($this->deployment_status, self::ACTIVATABLE_STATUSES, true)) {
            return false;
        }

        $metadata = $this->execution_result['metadata'] ?? [];

        return array_key_exists('facebook_activation_pending', $metadata)
            || isset($metadata['google_pmax_staging'])
            || (isset($metadata['google_search_staging']) && ($metadata['search_reach_activation']['enabled_verified'] ?? false) !== true)
            || ($this->launch_intent !== null && in_array(\App\Services\DeploymentService::normalizePlatform($this->platform), ['microsoft', 'linkedin'], true));
    }

    /** Prior platform objects can still spend after requeueing or plan filtering. */
    public function hasDeploymentFootprint(): bool
    {
        return $this->isDeployed() || $this->deployment_status === 'deploying'
            || $this->deployed_at !== null || ! empty($this->google_ads_campaign_id)
            || ! empty($this->facebook_campaign_id) || ! empty($this->execution_result['platform_ids']);
    }

    /** Queue/deploy intent reserves money, but cannot substitute for approval of new ads. */
    public function requiresInitialMarketResearch(): bool
    {
        return ! $this->isDeployed() && $this->deployed_at === null
            && empty($this->google_ads_campaign_id) && empty($this->facebook_campaign_id)
            && empty($this->execution_result['platform_ids']) && $this->reusableGoogleCampaignId() === null;
    }

    /** A plan restriction does not establish that an existing platform campaign stopped. */
    public function reservesDeploymentBudget(): bool
    {
        return $this->hasDeploymentFootprint()
            || $this->signed_off_at !== null && $this->deployment_status !== 'skipped_plan';
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'campaign_id',
        'platform',
        'daily_budget',
        'generation_id',
        'ad_extensions',
        'conversion_goals',
        'campaign_type',
        'ad_copy_strategy',
        'imagery_strategy',
        'creative_concepts',
        'creative_candidates',
        'creative_review',
        'creative_release_review',
        'creative_approval',
        'video_strategy',
        'signed_off_at',
        'bidding_strategy',
        'cpa_target',
        'revenue_cpa_multiple',
        'execution_plan',
        'execution_result',
        'execution_time',
        'execution_errors',
        'collateral_errors',
        'generate_video',
        'google_ads_ad_group_id',
        'linkedin_creative_id',
        'status',
        'deployed_at',
        'deployment_status',
        'deployment_error',
    ];

    /**
     * The attributes that should be cast.
     */
    protected $casts = [
        'conversion_webhook_secret' => 'encrypted',
        'signed_off_at' => 'datetime',
        'deployed_at' => 'datetime',
        'bidding_strategy' => 'array',
        'creative_concepts' => 'array',
        'creative_candidates' => 'array',
        'creative_review' => 'array',
        'creative_release_review' => 'array',
        'creative_approval' => 'array',
        'launch_intent' => 'array',
        'creative_revision' => 'array',
        'creative_publication' => 'array',
        'ad_extensions' => 'array',
        'conversion_goals' => 'array',
        'execution_plan' => 'array',
        'execution_result' => 'array',
        'execution_errors' => 'array',
        'collateral_errors' => 'array',
        'generate_video' => 'boolean',
        'execution_time' => 'float',
    ];

    /**
     * A Strategy belongs to a Campaign.
     * This defines the inverse of the one-to-many relationship.
     * In Go, this might be a pointer back to the parent Campaign struct: `Campaign *Campaign`.
     *
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * The Google Ads campaign this strategy may reuse on redeploy, or null if
     * it must create its own.
     *
     * Prefers the strategy's own id. The legacy campaign-level id is honoured
     * only by the campaign's first Google strategy — it was that strategy's
     * deploy that created it. Handing it to every Google strategy attached
     * the second strategy's ad groups to the first one's campaign (wrong
     * type, wrong budget).
     */
    public function reusableGoogleCampaignId(): ?string
    {
        if ($this->google_ads_campaign_id) {
            return $this->google_ads_campaign_id;
        }

        $campaign = $this->campaign;
        if (! $campaign instanceof Campaign || ! $campaign->google_ads_campaign_id) {
            return null;
        }

        $firstGoogleStrategyId = $campaign->strategies()
            ->where(fn ($q) => $q->where('platform', 'like', '%google%')->orWhere('platform', 'like', '%Google%'))
            ->orderBy('id')
            ->value('id');

        if ($firstGoogleStrategyId !== $this->id || $campaign->strategies()->whereKeyNot($this->id)
            ->whereNotNull('google_ads_campaign_id')->get()->contains(fn (Strategy $other) => basename($other->google_ads_campaign_id) === basename($campaign->google_ads_campaign_id))) {
            return null;
        }

        return $campaign->google_ads_campaign_id;
    }

    /**
     * Record a freshly created Google Ads campaign against this strategy,
     * keeping the legacy campaign-level column filled for everything that
     * still reads it (verification fallback, budget jobs).
     */
    public function recordGoogleCampaignId(string $resourceName): void
    {
        $this->forceFill(['google_ads_campaign_id' => $resourceName])->save();

        Campaign::whereKey($this->campaign_id)->whereNull('google_ads_campaign_id')
            ->update(['google_ads_campaign_id' => $resourceName]);
        $this->unsetRelation('campaign');
    }

    public function reusableFacebookCampaignId(): ?string
    {
        if ($this->facebook_campaign_id) {
            return $this->facebook_campaign_id;
        }
        foreach (\App\Services\Campaigns\CampaignResourceInventory::entries($this->campaign) as $entry) {
            if ($entry['platform'] === 'facebook' && $entry['strategy_id'] === $this->id) {
                return $entry['resource_id'];
            }
        }

        return null;
    }

    public function recordFacebookCampaignId(string $resourceId): void
    {
        $this->forceFill(['facebook_campaign_id' => $resourceId])->save();
        Campaign::whereKey($this->campaign_id)->whereNull('facebook_ads_campaign_id')
            ->update(['facebook_ads_campaign_id' => $resourceId]);
        $this->unsetRelation('campaign');
    }

    /**
     * Strategy-level performance rows.
     *
     * The inverse of PerformanceData::strategy(), which has existed since the
     * model was added but was never declared on this side — so every
     * `->with('strategies.performanceData')` in the codebase was a fatal
     * "call to undefined relationship" waiting to happen.
     *
     * ⚠ NOTHING WRITES `performance_data`. The four fetch jobs
     * (FetchGoogleAdsPerformanceData and friends) all write the per-platform,
     * campaign-keyed tables instead — see Campaign::googleAdsPerformanceData()
     * and its siblings. So this relation is correct but returns an empty
     * collection, and the services that read it
     * (BudgetAllocationService, PortfolioOptimizationService,
     * DashboardDataService, StatisticalSignificanceService) will compute zeros
     * rather than crash.
     *
     * That is a deliberate improvement on crashing, not a claim that those
     * services work. They are all currently unreferenced; before wiring any of
     * them up, either populate this table or repoint them at the per-platform
     * relations. Repointing is not a rename: those tables store one row per
     * campaign PER DATE and call the money column `cost`, whereas these
     * services expect a single row with `spend`, so the aggregation has to be
     * chosen rather than assumed.
     *
     * @return HasMany<PerformanceData, $this>
     */
    public function performanceData(): HasMany
    {
        return $this->hasMany(PerformanceData::class);
    }

    /**
     * Get the ad copies for the strategy.
     *
     * The generic matters: without it PHPStan resolves
     * `$strategy->adCopies->first()` to a bare Model, so every read of
     * ->headlines / ->descriptions in the deployment agents looked like an
     * undefined property and the real errors were invisible behind it.
     *
     * @return HasMany<AdCopy, $this>
     */
    public function adCopies(): HasMany
    {
        return $this->hasMany(AdCopy::class);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<AdCopy> */
    public function deployableAdCopies(): \Illuminate\Database\Eloquent\Builder
    {
        return app(\App\Services\Creative\CreativeRelease::class)->approvedCopy($this->adCopies()->getQuery(), $this);
    }

    /**
     * Get the image collaterals for the strategy.
     *
     * @return HasMany<ImageCollateral, $this>
     */
    public function imageCollaterals(): HasMany
    {
        return $this->hasMany(ImageCollateral::class);
    }

    /**
     * Get the video collaterals for the strategy.
     *
     * @return HasMany<VideoCollateral, $this>
     */
    public function videoCollaterals(): HasMany
    {
        return $this->hasMany(VideoCollateral::class);
    }

    /**
     * Get the targeting configuration for the strategy.
     *
     * @return HasOne<TargetingConfig, $this>
     */
    public function targetingConfig(): HasOne
    {
        return $this->hasOne(TargetingConfig::class);
    }
}
