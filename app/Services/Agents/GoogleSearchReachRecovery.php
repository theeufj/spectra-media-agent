<?php

namespace App\Services\Agents;

use App\Enums\CampaignStatus;
use App\Features\AutoHealing;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Customer;
use App\Notifications\CriticalAgentAlert;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\GoogleAds\BaseGoogleAdsService;
use App\Services\GoogleAds\Diagnostics\InspectSearchDelivery;
use App\Services\GoogleAds\GoogleAdRankRepair;
use App\Services\GoogleAds\KeywordResearch\MeasureKeywordTrial;
use App\Services\GoogleAds\KeywordResearch\SubmitSearchKeyword;
use App\Services\GoogleAds\Support\SearchBudgetReadback;
use App\Services\Observatory\AgentTrace;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType;
use Google\Ads\GoogleAds\V26\Enums\BiddingStrategyTypeEnum\BiddingStrategyType;
use Google\Ads\GoogleAds\V26\Resources\AdGroupCriterion;
use Google\Ads\GoogleAds\V26\Services\AdGroupCriterionOperation;
use Google\Ads\GoogleAds\V26\Services\MutateAdGroupCriteriaRequest;
use Google\Protobuf\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

/** Observe a restart separately from historical traffic; never loosen approved spending limits. */
class GoogleSearchReachRecovery
{
    public function __construct(private GoogleSearchReachPlanner $planner) {}

    public function check(Campaign $campaign): array
    {
        $campaign = $campaign->fresh(['customer']) ?? $campaign;
        $previous = $this->preserveLegacyKeywordCompletion($campaign->search_delivery_state ?? []);
        $state = [...$previous, 'checked_at' => now()->toIso8601String(),
            'stale_after_hours' => (int) config('optimization.search_delivery.stale_after_hours', 3),
            'mutation_allowed' => false, 'keyword_bid_status' => null, 'errors' => []];
        try {
            if ((! $campaign->spend_safety_hold && $campaign->status !== CampaignStatus::Active) || $campaign->hasPassedEndDate()) {
                return $this->save($campaign, [...$state, 'status' => 'paused',
                    'blocked_reason' => $campaign->spend_safety_hold ? 'spend_safety_hold' : 'campaign_not_active']);
            }
            if (! $campaign->customer?->google_ads_customer_id || ! $campaign->googleCampaignNumericId()) {
                throw new \RuntimeException('The Google customer or campaign identifier is unavailable.');
            }
            if (CampaignSpendGuardrails::pendingAiMaxRequest($campaign) !== null && CampaignSpendGuardrails::aiMaxPilot($campaign) === null) {
                return $this->save($campaign, [...$state, 'status' => 'pending_native_automation',
                    'blocked_reason' => 'ai_max_request_pending', 'mutation_allowed' => false]);
            }
            if (CampaignSpendGuardrails::aiMaxPilot($campaign) !== null) {
                // The separate spend-safety job keeps checking money, tracking
                // and configuration. Keyword/creative recovery cannot take over
                // an owner-approved native learning period.
                return $this->save($campaign, [...$state, 'status' => 'native_automation',
                    'blocked_reason' => 'ai_max_pilot_owns_optimization', 'mutation_allowed' => false]);
            }
            // A partial mining batch may change the settings fingerprint itself.
            // That change must never erase its unresolved verification journal.
            if (! empty($previous['verification']['errors'])
                || (! empty($previous['cost_protection']['mutation_started_at']) && empty($previous['cost_protection']['verified_at']))) {
                return $this->save($campaign, [...$state, 'status' => 'needs_review',
                    'blocked_reason' => ! empty($previous['verification']['errors']) ? 'partial_repair_unresolved' : 'cost_reduction_outcome_unverified']);
            }
            if (! empty($previous['repair']['rollback']['started_at'])) {
                $rollback = $previous['repair']['rollback'];
                if (($rollback['status'] ?? null) !== 'verified' || empty($rollback['verified_at'])
                    || ($previous['repair']['origin'] ?? null) !== 'autonomous_theme' || ! empty($previous['repair']['errors'])) {
                    return $this->save($campaign, [...$state, 'status' => 'needs_review',
                        'blocked_reason' => ($rollback['status'] ?? null) === 'verified'
                            ? 'bounded_expansion_rolled_back' : 'bounded_expansion_rollback_unverified']);
                }
                // Resume observation only after Google confirmed every pause.
                // The weekly attempt ledger survives and paused terms stay excluded.
                $state['last_rolled_back_trial'] = array_intersect_key($previous['repair'],
                    array_flip(['started_at', 'added_keywords', 'keyword_performance', 'rollback']));
                $previous['evaluation_started_at'] = $rollback['verified_at'];
                unset($state['repair'], $state['verification'], $state['diagnosis'], $state['last_research_at']);
            }
            if (! $campaign->strategies()->where('campaign_type', 'search')
                ->whereIn('deployment_status', ['active', 'verified', 'deployed'])->exists()) {
                return $this->save($campaign, [...$state, 'status' => 'paused', 'blocked_reason' => 'not_deployed_search_campaign']);
            }
            if ($this->rankRepairCoolingDown($campaign)) {
                // The durable repair owns this server-imposed read cooldown. Let its
                // local ownership/permission checks run before making any Google read.
                // Old measurements and fingerprints remain old; this is no fresh proof.
                $result = $this->repairAdRank($campaign, [], ['status' => 'collecting_evidence',
                    'reason' => 'google_api_quota_cooldown']);

                return $this->saveRankResult($campaign, $state, $result);
            }
            $started = $this->evaluationStart($campaign, $previous);
            $snapshot = $this->inspect($campaign, $started);
            if (! $snapshot) {
                throw new \RuntimeException('Google did not return a Search delivery snapshot.');
            }
            if (($snapshot['channel'] ?? null) !== AdvertisingChannelType::SEARCH) {
                return $this->save($campaign, [...$state, 'status' => 'paused', 'blocked_reason' => 'not_search_campaign']);
            }
            if (($snapshot['status'] ?? null) !== 2 && ! $campaign->spend_safety_hold) {
                return $this->save($campaign, [...$state, 'status' => 'paused', 'blocked_reason' => 'google_campaign_not_enabled']);
            }
            $state['keyword_bid_status'] = $this->keywordBidStatus($snapshot);
            $fingerprint = $this->fingerprint($campaign, $snapshot);
            if (isset($previous['config_fingerprint']) && $previous['config_fingerprint'] !== $fingerprint) {
                // No earlier metrics may certify a changed keyword/bid/targeting configuration.
                $started = CarbonImmutable::now();
                $snapshot['measurement'] = ['started_at' => $started->toIso8601String(),
                    'from' => $started->toIso8601String(), 'through' => $started->toIso8601String(),
                    'complete_hours' => 0, 'impressions' => 0, 'clicks' => 0, 'cost_micros' => 0, 'conversions' => 0];
                if ($this->keywordVerificationPending($state)) {
                    // A partial or unverified remote write changes the keyword
                    // fingerprint itself. That cannot erase the failed attempt.
                    $state['repair']['errors'][] = ['code' => 'repair_configuration_changed',
                        'message' => 'Live settings changed after a repair started. Review its outcome before resetting this incident.'];
                } else {
                    unset($state['verification'], $state['diagnosis'], $state['last_research_at'], $state['alert_key'],
                        $state['last_alert_at'], $state['repair_reach_gate'], $state['required_verification_hours']);
                }
            }
            $measurement = $snapshot['measurement'] ?? null;
            if (! is_array($measurement) || ! isset($measurement['complete_hours'], $measurement['impressions'])) {
                throw new \RuntimeException('Google hourly delivery evidence is unavailable.');
            }
            $providerStart = $snapshot['evaluation_started_at'] ?? $measurement['started_at'] ?? null;
            if (is_string($providerStart)) {
                $started = $started->max(CarbonImmutable::parse($providerStart));
            }
            $state = [...$state, 'evaluation_started_at' => $started->toIso8601String(),
                'measurement_started_at' => $started->toIso8601String(), 'config_fingerprint' => $fingerprint,
                'measurement' => $measurement, 'currency_code' => $snapshot['currency_code'] ?? null,
                'verified_limits' => ['checked_at' => $state['checked_at'],
                    'daily_budget_micros' => $snapshot['daily_budget_micros'] ?? null,
                    ...SearchBudgetReadback::totalBudgetSettings($snapshot),
                    'cpc_bid_ceiling_micros' => $snapshot['actual_cpc_ceiling_micros'] ?? null]];
            $rank = $this->rankDiagnosis($snapshot);
            $rank['evidence'] = $snapshot['rank_evidence'] ?? [];
            $rank['evidence']['status'] = match ($rank['status']) {
                'rank_limited', 'not_rank_limited' => 'verified',
                'collecting_evidence' => 'collecting_evidence',
                default => 'unavailable',
            };
            $rank['evidence']['reason'] = $rank['reason'] ?? null;
            $state['ad_rank']['diagnosis'] = $rank;
            $pendingRankRepair = ($state['ad_rank']['repair']['status'] ?? null) === 'verifying'
                || $this->hasPendingRankRepair($campaign);
            $pendingKeywordVerification = $this->keywordVerificationPending($state);
            if (! $pendingRankRepair && $pendingKeywordVerification && ! $campaign->spend_safety_hold) {
                // Observe an existing keyword attempt before starting a new
                // creative mutation that would change its measurement baseline.
                return $this->verify($campaign, $snapshot, $state);
            }
            $mature = (int) $measurement['complete_hours'] >= (int) config('optimization.search_delivery.diagnosis_after_hours', 12);
            $stalled = $this->zeroClickWindow($measurement)
                && $campaign->customer->service_type === 'managed'
                && CampaignSpendGuardrails::automationLimits($campaign) !== null
                && ! CampaignSpendGuardrails::automaticChangesSuspended($campaign);
            $rankBaseline = null;
            if (! $pendingRankRepair && $rank['status'] === 'rank_limited'
                && CampaignSpendGuardrails::automationLimits($campaign) !== null
                && ! CampaignSpendGuardrails::automaticChangesSuspended($campaign)) {
                // Repeated creative repairs cannot make an expensive keyword
                // theme affordable. Read its capped reach before starting a new
                // rank mutation; an in-flight creative attempt still owns recovery.
                $rankBaseline = $this->planner->assess($campaign, $snapshot);
            }
            if ($pendingRankRepair || ($rank['status'] === 'rank_limited'
                && ! $this->knownInsufficientForecast($rankBaseline ?? []))) {
                // Creative repair has its own narrow permissions and durable
                // read-back workflow. A passing reach forecast cannot hide rank loss.
                $result = $this->repairAdRank($campaign, $snapshot, $rank);

                return $this->saveRankResult($campaign, $state, $result);
            }
            $enoughTraffic = (int) $measurement['impressions'] >= (int) config('optimization.search_delivery.min_impressions', 5);
            $meaningfulTraffic = $enoughTraffic && (int) ($measurement['clicks'] ?? 0)
                >= max(1, (int) config('optimization.search_delivery.min_meaningful_clicks', 3));
            // A restarted campaign can already have a new fingerprint but still
            // carry the previous run's cooldown. Only reuse research for this window.
            $lastResearch = empty($state['last_research_at']) ? null : CarbonImmutable::parse($state['last_research_at']);
            $cooldown = (int) config('optimization.search_delivery.research_cooldown_hours', 24);
            $priorDiscovery = $previous['diagnosis']['theme_discovery'] ?? null;
            if (($priorDiscovery['discovery']['status'] ?? null) === 'unavailable') {
                $cooldown = min(3, $cooldown);
            }
            $scope = GoogleSearchReachPlanner::themeContextFingerprint($campaign);
            if ($scope === null && ($priorDiscovery !== null || ! empty($previous['theme_history']))) {
                // An owner revoked ongoing limits. Never downgrade a managed
                // theme trial to an automatic repair with weaker permissions.
                return $this->save($campaign, [...$state, 'status' => 'approval_required',
                    'blocked_reason' => 'approved_automation_limits_changed']);
            }
            $researchDue = ! $lastResearch || $lastResearch->getTimestamp() < $started->getTimestamp()
                || ($previous['research_scope'] ?? null) !== $scope
                || $lastResearch->lte(now()->subHours($cooldown));
            $research = $mature && $researchDue && ($stalled || ! $enoughTraffic || $campaign->spend_safety_hold);
            $diagnosis = ! $research && $rankBaseline !== null ? $rankBaseline : $this->planner->assess($campaign, $snapshot, $research);
            $reachRisk = $this->hasReachRisk($diagnosis);
            $knownInsufficientReach = $this->knownInsufficientForecast($diagnosis);
            if (! $research && ($mature || $knownInsufficientReach) && $researchDue && $reachRisk) {
                // A little traffic is not proof that the existing keyword theme
                // has enough forecast reach for an economically useful test.
                $research = true;
                $diagnosis = $this->planner->assess($campaign, $snapshot, true);
                $reachRisk = $this->hasReachRisk($diagnosis);
            }
            if ($research) {
                $state['last_research_at'] = now()->toIso8601String();
                $state['research_scope'] = $scope;
                unset($state['repair_reach_gate'], $state['required_verification_hours']);
                if (isset($diagnosis['theme_discovery'])) {
                    $state = $this->recordThemeResearch($campaign, $state, $diagnosis);
                }
            }
            // Fresh failures stay failures. Only merge the still-current researched
            // proposal into a successful hourly baseline assessment.
            if (! $researchDue && ($previous['config_fingerprint'] ?? null) === $fingerprint
                && ($previous['diagnosis']['status'] ?? null) === 'evidence_ready'
                && ($diagnosis['status'] ?? null) === 'evidence_ready') {
                foreach (['candidate_keywords', 'combined_forecast', 'proposal', 'auto_repair_safe',
                    'bounded_expansion_candidate', 'theme_discovery', 'researched_candidates', 'tested_portfolios', 'candidate_historical'] as $key) {
                    if (array_key_exists($key, $previous['diagnosis'])) {
                        $diagnosis[$key] = $previous['diagnosis'][$key];
                    }
                }
            }
            $state['diagnosis'] = $diagnosis;
            if (! $campaign->spend_safety_hold && $enoughTraffic && ! $reachRisk
                && ($diagnosis['status'] ?? null) === 'evidence_ready') {
                if (($blocked = $this->servingBlocked($snapshot)) !== null) {
                    // Earlier impressions cannot prove that the campaign can
                    // still serve with its current ad and keyword eligibility.
                    $state = [...$state, 'status' => 'needs_review', 'blocked_reason' => $blocked];

                    return $mature ? $this->alertAndSave($campaign, $state) : $this->save($campaign, $state);
                }
                if ($meaningfulTraffic) {
                    unset($state['alert_key'], $state['last_alert_at']);

                    return $this->save($campaign, [...$state, 'status' => 'delivering', 'blocked_reason' => null]);
                }
            }
            if (! $mature) {
                if (($diagnosis['status'] ?? null) !== 'evidence_ready') {
                    return $this->save($campaign, [...$state, 'status' => 'unavailable', 'blocked_reason' => 'reach_evidence_unavailable']);
                }

                return $this->save($campaign, [...$state, 'status' => ! empty($diagnosis['issues']) ? 'low_reach' : 'collecting_evidence',
                    'blocked_reason' => 'collecting_complete_hours']);
            }
            if (($diagnosis['status'] ?? null) !== 'evidence_ready') {
                return $this->alertAndSave($campaign, [...$state, 'status' => 'unavailable',
                    'blocked_reason' => 'reach_evidence_unavailable']);
            }
            if (! $stalled && ! $campaign->spend_safety_hold && $enoughTraffic && ! $reachRisk) {
                // Impressions alone show that an ad appeared, not that the test
                // reached prospective customers. Keep observing before another write.
                return $this->save($campaign, [...$state, 'status' => 'low_traffic',
                    'blocked_reason' => $rank['status'] === 'unavailable' ? 'ad_rank_evidence_unavailable' : 'insufficient_meaningful_traffic']);
            }
            $blocked = $this->mutationBlocked($campaign, $snapshot, $diagnosis, $state);
            if ($blocked !== null) {
                $state['diagnosis']['proposal']['blocked_reason'] = $blocked;
                $explanation = GoogleSearchDeliveryAlertContent::holdReason($blocked);
                $state['diagnosis']['proposal']['blocked_by'] = array_values(array_unique([
                    ...($state['diagnosis']['proposal']['blocked_by'] ?? []), $explanation]));

                return $this->alertAndSave($campaign, [...$state, 'status' => 'approval_required', 'blocked_reason' => $blocked]);
            }

            return $this->repair($campaign, $snapshot, [...$state, 'status' => 'repairing',
                'mutation_allowed' => true, 'blocked_reason' => null]);
        } catch (\Throwable $e) {
            report($e);
            Log::error('Search delivery watchdog could not complete', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
            // A remote write may precede a failed read-back. Keep its durable
            // attempt, so a retry cannot silently add the same keywords again.
            $state = $this->preserveLegacyKeywordCompletion([...$state, ...($campaign->fresh()->search_delivery_state ?? []),
                'checked_at' => now()->toIso8601String(), 'keyword_bid_status' => null]);
            if ($this->keywordVerificationPending($state)) {
                $state['repair']['errors'][] = ['code' => 'repair_readback_unavailable',
                    'message' => 'Repair read-back could not finish. Review the live keywords before retrying.'];
            }
            $state['errors'] = [['code' => 'search_delivery_check_unavailable',
                'message' => 'We could not verify current Search delivery. A later check or administrator review is required.']];

            return $this->alertAndSave($campaign, [...$state, 'status' => 'unavailable',
                'mutation_allowed' => false, 'blocked_reason' => 'search_delivery_check_unavailable']);
        }
    }

    private function recordThemeResearch(Campaign $campaign, array $state, array $diagnosis): array
    {
        $research = $diagnosis['theme_discovery'];
        $themes = $research['themes'];
        $summary = ['checked_at' => $research['checked_at'], 'scope' => $research['scope'], 'names' => array_column($themes, 'name'),
            'terms' => array_values(array_unique(array_merge(array_column($diagnosis['researched_candidates'], 'text'),
                ...array_column($themes, 'seeds')))),
            'status' => $research['discovery']['status'] ?? 'unavailable',
            'improved' => $research['improved'], 'forecasted' => array_column($diagnosis['researched_candidates'], 'text'),
            'selected' => array_column($diagnosis['candidate_keywords'], 'text'),
            'baseline_clicks' => $diagnosis['forecast']['clicks'] ?? null,
            'projected_clicks' => $diagnosis['combined_forecast']['clicks'] ?? null,
            'period_days' => $diagnosis['forecast']['period_days'] ?? null];
        if ($summary['status'] === 'complete' && $themes !== []) {
            $state['theme_history'] = array_slice([...($state['theme_history'] ?? []), $summary], -4);
        }
        AgentActivity::record('search_delivery', 'keyword_themes_researched',
            'Researched '.count($themes).' new search themes at the existing CPC limit. No changes made during research.',
            $campaign->customer_id, $campaign->id, $summary);

        return $state;
    }

    /** Count positive criteria by Google resource only when the live status evidence is complete. */
    private function keywordBidStatus(?array $snapshot): ?array
    {
        if (! is_array($snapshot['keywords'] ?? null)) {
            return null;
        }

        $enabled = [];
        foreach ($snapshot['keywords'] as $keyword) {
            $status = $keyword['status'] ?? null;
            $groupStatus = $keyword['ad_group_status'] ?? null;
            if (in_array($status, ['PAUSED', 'REMOVED'], true) || in_array($groupStatus, ['PAUSED', 'REMOVED'], true)) {
                continue;
            }
            $resource = $keyword['resource_name'] ?? null;
            $reasons = $keyword['primary_status_reasons'] ?? null;
            if ($status !== 'ENABLED' || $groupStatus !== 'ENABLED' || ! is_string($resource) || $resource === '' || ! is_array($reasons)) {
                return null;
            }
            $enabled[$resource] = ($enabled[$resource] ?? false) || in_array('AD_GROUP_CRITERION_BELOW_FIRST_PAGE_BID', $reasons, true);
        }

        return ['enabled_keywords' => count($enabled), 'below_first_page_bid' => count(array_filter($enabled))];
    }

    private function keywordVerificationPending(array $state): bool
    {
        return ! empty($state['repair']['started_at'])
            && (empty($state['repair']['delivery_verified_at']) || ! empty($state['repair']['errors']));
    }

    private function preserveLegacyKeywordCompletion(array $state): array
    {
        if (! empty($state['repair']['started_at']) && empty($state['repair']['delivery_verified_at'])
            && empty($state['repair']['errors'])
            && in_array('recovered', [$state['reach_status'] ?? null, $state['status'] ?? null], true)) {
            // Preserve a legacy completed outcome when ordinary delivery checks
            // replace its display status. This migrates history, not fresh proof.
            $state['repair']['delivery_verified_at'] = $state['checked_at'] ?? now()->toIso8601String();
            $state['repair']['delivery_verification_source'] = 'legacy_recovered_state';
        }

        return $state;
    }

    private function evaluationStart(Campaign $campaign, array $previous): CarbonImmutable
    {
        $trial = CampaignSpendGuardrails::activeTrial($campaign);
        if (! empty($trial['started_at'])) {
            $start = CarbonImmutable::parse($trial['started_at']);

            return empty($previous['evaluation_started_at']) ? $start : $start->max(CarbonImmutable::parse($previous['evaluation_started_at']));
        }
        if (! empty($previous['evaluation_started_at'])) {
            return CarbonImmutable::parse($previous['evaluation_started_at']);
        }
        $deployed = $campaign->strategies()->whereIn('deployment_status', ['active', 'verified', 'deployed'])
            ->whereNotNull('deployed_at')->max('deployed_at');

        return $deployed ? CarbonImmutable::parse($deployed)->max(now()->subHours(48)) : CarbonImmutable::now();
    }

    private function hasReachRisk(array $diagnosis): bool
    {
        $codes = array_column($diagnosis['issues'] ?? [], 'code');
        if (array_intersect($codes, ['insufficient_forecast_reach', 'no_active_keywords']) !== []) {
            return true;
        }

        // Low historical volume per term is advisory when the current set can
        // collectively deliver enough forecast traffic under the actual limits.
        $forecast = $diagnosis['forecast'] ?? [];

        $days = $forecast['period_days'] ?? 30;
        $clicks = $forecast['clicks'] ?? null;
        $useful = ($forecast['success'] ?? false) === true && is_int($days) && $days > 0
            && is_numeric($clicks) && is_finite((float) $clicks) && $clicks >= 0
            && $clicks * 30 / $days >= (int) config('optimization.search_delivery.min_forecast_clicks', 30);

        return in_array('limited_keyword_demand', $codes, true) && ! $useful;
    }

    private function knownInsufficientForecast(array $diagnosis): bool
    {
        $forecast = $diagnosis['forecast'] ?? [];
        $days = $forecast['period_days'] ?? null;
        $clicks = $forecast['clicks'] ?? null;

        return ($diagnosis['status'] ?? null) === 'evidence_ready'
            && ($forecast['success'] ?? null) === true && ($forecast['source'] ?? null) === 'google_keyword_forecast'
            && is_int($days) && $days > 0 && is_numeric($clicks) && is_finite((float) $clicks) && $clicks >= 0
            && $clicks * 30 / $days < (int) config('optimization.search_delivery.min_forecast_clicks', 30);
    }

    private function rankDiagnosis(array $snapshot): array
    {
        $evidence = $snapshot['rank_evidence'] ?? [];
        $rank = [...$evidence, 'status' => 'unavailable', 'checked_at' => now()->toIso8601String(),
            'evidence_checked_at' => $evidence['checked_at'] ?? null, 'issues' => [],
            'currency_code' => $snapshot['currency_code'] ?? null];
        if (($evidence['status'] ?? null) === 'collecting_evidence') {
            return [...$rank, 'status' => 'collecting_evidence', 'reason' => 'ad_rank_collecting_complete_days'];
        }
        if (($evidence['status'] ?? null) !== 'verified' || ! is_string($evidence['checked_at'] ?? null)
            || ! is_string($evidence['from'] ?? null) || ! is_string($evidence['through'] ?? null)
            || ($evidence['account_timezone'] ?? null) !== ($snapshot['time_zone'] ?? null)
            || ! in_array($evidence['account_timezone'] ?? '', timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true)) {
            return [...$rank, 'reason' => 'ad_rank_evidence_unavailable'];
        }
        try {
            $checked = CarbonImmutable::parse($evidence['checked_at']);
            $timezone = $evidence['account_timezone'];
            $from = CarbonImmutable::createFromFormat('!Y-m-d', $evidence['from'], $timezone);
            $through = CarbonImmutable::createFromFormat('!Y-m-d', $evidence['through'], $timezone);
            $measurementFrom = CarbonImmutable::parse($snapshot['measurement']['from'])->setTimezone($timezone);
            $measurementStarted = CarbonImmutable::parse($snapshot['evaluation_started_at'] ?? $snapshot['measurement']['started_at']);
            if ($measurementFrom->lt($measurementStarted)) {
                return [...$rank, 'reason' => 'ad_rank_window_unverified'];
            }
            $expectedFrom = ($measurementFrom->isStartOfDay() ? $measurementFrom : $measurementFrom->addDay())->startOfDay();
            $expectedThrough = CarbonImmutable::parse($snapshot['measurement']['through'])->setTimezone($timezone)->startOfDay()->subDay();
            if (! $from || ! $through || $from->toDateString() !== $evidence['from'] || $through->toDateString() !== $evidence['through']
                || ! $from->equalTo($expectedFrom) || ! $through->equalTo($expectedThrough) || $through->lt($from)
                || $checked->lt(now()->subHours((int) config('optimization.search_delivery.ad_rank.evidence_stale_after_hours', 3)))
                || $checked->gt(now()->addMinutes(5))) {
                return [...$rank, 'reason' => 'ad_rank_window_unverified'];
            }
            $days = (int) $from->diffInDays($through->addDay());
            if (($evidence['complete_days'] ?? null) !== $days
                || $days < (int) config('optimization.search_delivery.ad_rank.min_complete_days', 1)
                || (int) ($snapshot['measurement']['complete_hours'] ?? 0) < (int) config('optimization.search_delivery.ad_rank.min_complete_hours', 24)) {
                return [...$rank, 'status' => 'collecting_evidence', 'reason' => 'ad_rank_collecting_complete_days'];
            }
        } catch (\Throwable) {
            return [...$rank, 'reason' => 'ad_rank_window_unverified'];
        }
        foreach (['lost_to_rank', 'lost_to_budget', 'impression_share'] as $field) {
            $share = $evidence[$field] ?? null;
            if (! is_numeric($share) || ! is_finite($share) || $share < 0 || $share > 1) {
                return [...$rank, 'reason' => 'ad_rank_share_unverified'];
            }
        }
        foreach (['impressions', 'clicks', 'cost_micros'] as $field) {
            if (! is_int($evidence[$field] ?? null) || $evidence[$field] < 0) {
                return [...$rank, 'reason' => 'ad_rank_traffic_unverified'];
            }
        }
        if ($evidence['impressions'] < (int) config('optimization.search_delivery.ad_rank.min_impressions', 10)) {
            return [...$rank, 'status' => 'collecting_evidence', 'reason' => 'ad_rank_insufficient_observations'];
        }
        if ($evidence['lost_to_rank'] >= (float) config('optimization.search_delivery.ad_rank.lost_rank_threshold', 0.70)
            && $evidence['clicks'] < max(1, (int) config('optimization.search_delivery.min_meaningful_clicks', 3))) {
            return [...$rank, 'status' => 'rank_limited', 'issues' => [AgentIssue::make('sustained_ad_rank_loss',
                'Google reports sustained Search opportunity lost to Ad Rank with few clicks in the current configuration window. Improve ad relevance and assets within the existing spending limits.')->toArray()]];
        }

        return [...$rank, 'status' => 'not_rank_limited', 'reason' => null];
    }

    private function hasPendingRankRepair(Campaign $campaign): bool
    {
        // A concurrent check can save a transient lock/read failure over the
        // display state. The durable attempt still owns staging and verification.
        $attempt = AgentActivity::where('campaign_id', $campaign->id)->where('customer_id', $campaign->customer_id)
            ->where('action', 'ad_rank_repair')->latest('id')->first();

        return $attempt !== null && in_array($attempt->status, ['running', 'pending'], true)
            && in_array($attempt->details['phase'] ?? '', ['preparing', 'staging_assets', 'awaiting_policy_review',
                'activating', 'observing_delivery'], true);
    }

    private function rankRepairCoolingDown(Campaign $campaign): bool
    {
        $attempt = AgentActivity::where('campaign_id', $campaign->id)->where('customer_id', $campaign->customer_id)
            ->where('action', 'ad_rank_repair')->latest('id')->first();
        if (! $attempt) {
            return false;
        }
        $details = $attempt->details ?? [];
        if (! in_array($attempt->status, ['running', 'pending'], true)
            || ! in_array($details['phase'] ?? '', ['staging_assets', 'awaiting_policy_review', 'activating', 'observing_delivery'], true)
            || ($details['customer_id'] ?? null) !== $campaign->customer_id
            || ($details['google_customer_id'] ?? null) !== $campaign->customer->cleanGoogleCustomerId()
            || ($details['campaign_resource'] ?? null) !== $campaign->googleAdsResourceName()
            || ! in_array($details['quota_source'] ?? null, ['inspect', 'spend', 'ads', 'assets'], true)
            || ! is_string($details['next_check_at'] ?? null)) {
            return false;
        }
        try {
            $next = CarbonImmutable::parse($details['next_check_at']);

            return $next->isFuture() && $next->lte(now()->addHour());
        } catch (\Throwable) {
            return false;
        }
    }

    private function saveRankResult(Campaign $campaign, array $state, array $result): array
    {
        $state['ad_rank']['repair'] = $result;
        $state['mutation_allowed'] = (bool) ($result['mutation_allowed'] ?? false);
        $state['status'] = match ($result['status'] ?? 'unavailable') {
            'verifying' => 'verifying',
            'held' => 'approval_required',
            'needs_review' => 'needs_review',
            'no_op' => ($result['metadata']['rank_recovery_verified'] ?? false) ? 'recovered' : 'low_traffic',
            default => 'unavailable',
        };
        $state['blocked_reason'] = match ($state['status']) {
            'verifying' => 'ad_rank_repair_verification_pending',
            'recovered' => null,
            'approval_required' => 'ad_rank_repair_not_authorized',
            'unavailable' => 'ad_rank_repair_unavailable',
            default => 'ad_rank_limits_reached',
        };
        $reason = $result['metadata']['blocked_reason'] ?? $result['metadata']['reason']
            ?? $result['blocked_reason'] ?? $result['reason'] ?? null;
        if (is_string($reason) && $reason !== '' && $state['status'] !== 'recovered') {
            $state['blocked_reason'] = $reason;
        }
        if ($reason === 'google_api_quota_cooldown') {
            $state['mutation_allowed'] = false;
        }

        return in_array($state['status'], ['needs_review', 'unavailable', 'approval_required'], true)
            ? $this->alertAndSave($campaign, $state) : $this->save($campaign, $state);
    }

    protected function repairAdRank(Campaign $campaign, array $snapshot, array $rankDiagnosis): array
    {
        return app(GoogleAdRankRepair::class)->repair($campaign, $snapshot, $rankDiagnosis);
    }

    private function zeroClickWindow(array $measurement): bool
    {
        return (int) ($measurement['complete_hours'] ?? 0) >= (int) config('optimization.search_delivery.diagnosis_after_hours', 12)
            && ($measurement['clicks'] ?? null) === 0 && is_numeric($measurement['conversions'] ?? null)
            && (float) $measurement['conversions'] === 0.0;
    }

    private function mutationBlocked(Campaign $campaign, array $snapshot, array $diagnosis, array $state, bool $requiresOngoingLimits = false): ?string
    {
        $current = $campaign->fresh(['customer']);
        if (! $current || $current->hasPassedEndDate()) {
            return 'campaign_not_active';
        }
        if (isset($diagnosis['theme_discovery'])) {
            $requiresOngoingLimits = true;
            if (! $this->zeroClickWindow($snapshot['measurement'] ?? [])) {
                return 'keyword_stall_unconfirmed';
            }
            if (($diagnosis['theme_discovery']['scope'] ?? null) !== GoogleSearchReachPlanner::themeContextFingerprint($current)) {
                return 'approved_automation_limits_changed';
            }
        }
        if (CampaignSpendGuardrails::automaticChangesSuspended($current)) {
            return $current->spend_safety_hold ? 'spend_safety_hold' : 'approved_bounded_trial';
        }
        if ($current->status !== CampaignStatus::Active) {
            return 'campaign_not_active';
        }
        if (! $current->customer || $current->customer->service_type === 'setup_only'
            || $current->customer->google_ads_link_status === 'revoked'
            || ! Feature::for($current->customer)->active(AutoHealing::class)) {
            return 'automatic_management_not_enabled';
        }
        $approved = self::moneyToMicros($current->approved_daily_budget);
        if (! $current->budget_confirmed_at || $approved <= 0 || (int) ($snapshot['daily_budget_micros'] ?? 0) > $approved) {
            return 'approved_budget_unverified';
        }
        if ((int) ($snapshot['actual_cpc_ceiling_micros'] ?? 0) <= 0) {
            return 'existing_cpc_cap_required';
        }
        $limits = CampaignSpendGuardrails::automationLimits($current);
        if (($requiresOngoingLimits && $limits === null)
            || ($limits !== null && (! CampaignSpendGuardrails::permitsKeywordBid($current, (int) $snapshot['actual_cpc_ceiling_micros'])
                || ! CampaignSpendGuardrails::permitsDailyBudget($current, (int) ($snapshot['daily_budget_micros'] ?? 0))))) {
            return 'approved_automation_limits_changed';
        }
        if (! $this->totalBudgetMatches($current, $snapshot)
            || ($state['verified_limits']['total_budget_micros'] ?? null) !== (SearchBudgetReadback::totalBudgetSettings($snapshot)['total_budget_micros'] ?? null)) {
            return 'approved_budget_unverified';
        }
        if (($snapshot['google_search_enabled'] ?? false) !== true) {
            return 'search_inventory_unavailable';
        }
        if (($snapshot['approved_ads'] ?? 0) < 1) {
            return 'approved_search_ad_required';
        }
        if (! isset($snapshot['eligible_keywords'])) {
            return 'search_keyword_eligibility_unavailable';
        }
        if (empty($this->safeCandidates($snapshot, $diagnosis))) {
            return 'forecasted_relevant_keywords_required';
        }
        $attempts = array_filter($state['repair_attempts'] ?? [], fn ($at) => CarbonImmutable::parse($at)->gte(now()->subDays(7)));
        if (count($attempts) >= min(1, max(0, (int) config('optimization.search_delivery.max_attempts_per_week', 1)))) {
            return 'repair_attempt_limit';
        }

        return null;
    }

    private function totalBudgetMatches(Campaign $campaign, array $snapshot): bool
    {
        $settings = $campaign->spend_guardrails ?? [];
        if (! array_key_exists('google_total_budget', $settings) && ($snapshot['budget_period'] ?? null) !== 'CUSTOM_PERIOD') {
            return true;
        }

        return is_array($settings['google_total_budget'] ?? null)
            && SearchBudgetReadback::matches($settings['google_total_budget'], $snapshot);
    }

    private function servingBlocked(array $snapshot): ?string
    {
        if (($snapshot['channel'] ?? null) !== AdvertisingChannelType::SEARCH) {
            return 'not_search_campaign';
        }
        if (($snapshot['status'] ?? null) !== 2) {
            return 'google_campaign_not_enabled';
        }
        if (($snapshot['google_search_enabled'] ?? false) !== true) {
            return 'search_inventory_unavailable';
        }
        if (($snapshot['approved_ads'] ?? 0) < 1) {
            return 'approved_search_ad_required';
        }
        if (! isset($snapshot['eligible_keywords'])) {
            return 'search_keyword_eligibility_unavailable';
        }
        if ($snapshot['eligible_keywords'] < 1) {
            return 'eligible_search_keyword_required';
        }

        return null;
    }

    private function safeCandidates(array $snapshot, array $diagnosis): array
    {
        $candidates = [];
        foreach ($diagnosis['candidate_keywords'] ?? [] as $candidate) {
            if (! is_array($candidate) || ($candidate['relevant'] ?? false) !== true
                || ($candidate['negative_conflict'] ?? true) !== false || ($candidate['forecasted'] ?? false) !== true
                || ! in_array($candidate['match_type'] ?? null, ['EXACT', 'PHRASE'], true)
                || ($candidate['forecast']['success'] ?? false) !== true || ($candidate['forecast']['clicks'] ?? 0) <= 0
                || ! is_string($candidate['text'] ?? null) || trim($candidate['text']) === ''
                || ! is_string($candidate['selection_reason'] ?? null) || trim($candidate['selection_reason']) === '') {
                continue;
            }
            $adGroup = $candidate['ad_group_resource'] ?? null;
            $activeGroups = array_column(array_filter($snapshot['keywords'] ?? [],
                fn ($keyword) => ($keyword['status'] ?? null) === 'ENABLED'
                    && ($keyword['ad_group_status'] ?? null) === 'ENABLED'), 'ad_group_resource');
            if (! is_string($adGroup) || ! in_array($adGroup, $activeGroups, true)) {
                continue;
            }
            $duplicate = false;
            foreach ($snapshot['keywords'] ?? [] as $existing) {
                if (strtolower(trim((string) ($existing['text'] ?? ''))) === strtolower(trim($candidate['text']))) {
                    $duplicate = true;
                }
            }
            if ($duplicate || $this->negativeConflict($candidate, $snapshot['negative_keywords'] ?? [])) {
                continue;
            }
            $candidates[strtolower(trim($candidate['text']))] = $candidate;
        }

        return array_slice(array_values($candidates), 0, min(3, max(0, (int) config('optimization.search_delivery.max_keywords_per_repair', 3))));
    }

    private function negativeConflict(array $candidate, array $negatives): bool
    {
        return GoogleSearchReachPlanner::negativeConflict($candidate['text'], $negatives, $candidate['ad_group_resource']);
    }

    private function repair(Campaign $campaign, array $snapshot, array $state): array
    {
        // Research is not mutation authorization. Read live settings again after it finishes.
        $fresh = $campaign->fresh(['customer']);
        if (! $fresh) {
            throw new \RuntimeException('Campaign was removed during reach diagnosis.');
        }
        $live = $this->inspect($fresh, CarbonImmutable::parse($state['evaluation_started_at']));
        $state['keyword_bid_status'] = $this->keywordBidStatus($live);
        if (! $live || $this->fingerprint($fresh, $live) !== $state['config_fingerprint']) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'configuration_changed_during_diagnosis']);
        }
        if (($blocked = $this->mutationBlocked($fresh, $live, $state['diagnosis'], $state)) !== null) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'approval_required', 'blocked_reason' => $blocked, 'mutation_allowed' => false]);
        }
        $candidates = $this->safeCandidates($live, $state['diagnosis']);
        $proposed = $live;
        $proposed['keywords'] = [...array_values(array_filter($live['keywords'] ?? [], fn ($keyword) => ($keyword['status'] ?? null) === 'ENABLED'
            && ($keyword['ad_group_status'] ?? null) === 'ENABLED')),
            ...array_map(fn ($candidate) => $candidate + ['status' => 'ENABLED', 'ad_group_status' => 'ENABLED']
                + (($live['bidding_strategy'] ?? null) === BiddingStrategyType::MANUAL_CPC ? ['cpc_bid_micros' => $live['actual_cpc_ceiling_micros']] : []), $candidates)];
        $bounded = CampaignSpendGuardrails::automationLimits($fresh) !== null;
        $changes = array_map(fn ($candidate) => ['action' => 'add', 'text' => $candidate['text'],
            'match_type' => $candidate['match_type'], 'ad_group_resource' => $candidate['ad_group_resource'],
            'selection_reason' => $candidate['selection_reason']]
            + (isset($candidate['cpc_bid_micros']) ? ['bid_micros' => $candidate['cpc_bid_micros']] : []), $candidates);
        $proof = $bounded ? app(GoogleSearchMutationGuard::class)->assessBoundedExpansion($fresh, $changes)
            : $this->mutationReach($fresh, $proposed);
        $state['repair_reach_gate'] = $proof;
        if (! ($proof['reach_gate']['ready'] ?? false)) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'repair_reach_unverified', 'mutation_allowed' => false]);
        }
        // Forecasting may take time; new live settings or a newly approved hold invalidate this plan.
        $live = $this->inspect($fresh, CarbonImmutable::parse($state['evaluation_started_at']));
        $state['keyword_bid_status'] = $this->keywordBidStatus($live);
        if (! $live || $this->fingerprint($fresh, $live) !== $state['config_fingerprint']) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'configuration_changed_during_diagnosis']);
        }
        if (($blocked = $this->mutationBlocked($fresh, $live, $state['diagnosis'], $state, $bounded)) !== null) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'approval_required', 'blocked_reason' => $blocked, 'mutation_allowed' => false]);
        }
        $state['repair_attempts'] = array_values(array_filter($state['repair_attempts'] ?? [],
            fn ($at) => CarbonImmutable::parse($at)->gte(now()->subDays(7))));
        $forecast = $proof['assessment']['forecast'] ?? [];
        $verificationHours = max(1, (int) config('optimization.search_delivery.verify_hours', 24));
        if ($bounded && is_numeric($forecast['clicks'] ?? null) && $forecast['clicks'] > 0
            && is_int($forecast['period_days'] ?? null) && $forecast['period_days'] > 0) {
            // A portfolio forecast for one click per day cannot be judged
            // against a three-click recovery target after just one day.
            $verificationHours = max($verificationHours, min(168, (int) ceil(
                max(1, (int) config('optimization.search_delivery.min_meaningful_clicks', 3)) * 24 * $forecast['period_days'] / $forecast['clicks'])));
        }
        $admissionHours = $verificationHours + max(0, (int) config('optimization.search_delivery.reporting_lag_hours', 3)) + 2;
        if ($bounded && ! $this->evaluationHorizonFits($fresh, $live, CarbonImmutable::now()->addHours($admissionHours))) {
            return $this->alertAndSave($fresh, [...$state, 'status' => 'approval_required',
                'blocked_reason' => 'insufficient_evaluation_horizon', 'mutation_allowed' => false,
                'required_verification_hours' => $verificationHours]);
        }
        $state['repair_attempts'][] = now()->toIso8601String();
        $state['reach_status'] = 'verifying';
        $state['keyword_bid_status'] = null;
        $state['repair'] = ['started_at' => now()->toIso8601String(), 'added_keywords' => [], 'errors' => [],
            ...($bounded ? ['purpose' => 'bounded_expansion', 'baseline_fingerprint' => $state['config_fingerprint'],
                'origin' => $candidates[0]['origin'] ?? 'reach_repair',
                'total_budget_micros' => $live['total_budget_micros'] ?? null,
                'cpc_ceiling_micros' => $live['actual_cpc_ceiling_micros'],
                'baseline_keyword_resources' => array_map(fn ($keyword) => $keyword['resource_name'] ?? $keyword['resource'] ?? null, $live['keywords']),
                'estimated_reach_only' => true, 'verification_after_hours' => $verificationHours,
                'forecast_caveats' => $proof['assessment']['forecast']['caveats'] ?? []] : [])];
        $this->save($fresh, $state); // Durable attempt before the first remote write.
        $trace = app(AgentTrace::class);
        $receipt = ['platform' => 'google', 'action' => 'keyword_expansion', 'origin' => $state['repair']['origin'] ?? 'reach_repair',
            'trial_id' => $state['repair']['started_at'], 'expected' => ['count' => count($candidates),
                'cpc_ceiling_micros' => $live['actual_cpc_ceiling_micros'], 'total_budget_micros' => $live['total_budget_micros'] ?? null]];
        $trace->step('write_intent', 'pending', $receipt, $fresh->id);
        foreach ($candidates as $candidate) {
            try {
                if (($blocked = $this->mutationBlocked($fresh, $live, $state['diagnosis'], [...$state, 'repair_attempts' => []], $bounded)) !== null) {
                    throw new \RuntimeException('Campaign authorization changed: '.$blocked);
                }
                $candidate['set_keyword_bid'] = ($live['bidding_strategy'] ?? null) === BiddingStrategyType::MANUAL_CPC;
                $resource = $this->addKeyword($fresh->customer, $candidate, (int) $live['actual_cpc_ceiling_micros']);
                if (! $resource) {
                    throw new \RuntimeException('Google did not confirm the keyword creation.');
                }
                $metrics = GoogleSearchReachPlanner::historicalMetric($proof['assessment']['historical']['keywords'] ?? [], $candidate['text']);
                $state['repair']['added_keywords'][] = ['text' => $candidate['text'], 'match_type' => $candidate['match_type'],
                    'ad_group_resource' => $candidate['ad_group_resource'], 'resource' => $resource,
                    'selection_reason' => $candidate['selection_reason'], 'historical_metrics' => $metrics,
                    'theme' => $candidate['theme'] ?? null, 'bid_micros' => $candidate['cpc_bid_micros'] ?? null,
                    'historical_checked_at' => $proof['assessment']['historical']['checked_at'] ?? null];
                $this->save($fresh, $state);
            } catch (\Throwable $e) {
                report($e);
                Log::error('Search reach repair did not complete', ['campaign_id' => $fresh->id, 'error' => $e->getMessage()]);
                $state['repair']['errors'][] = ['code' => 'keyword_repair_unverified',
                    'message' => 'A keyword addition could not be verified. Review the live campaign before another repair.'];
                break;
            }
        }
        $after = $this->inspect($fresh, CarbonImmutable::parse($state['repair']['started_at']));
        $state['keyword_bid_status'] = $this->keywordBidStatus($after);
        if (! $after) {
            $trace->step('platform_write', 'unverified', [...$receipt, 'reason' => 'readback_unavailable'], $fresh->id);
            throw new \RuntimeException('Keyword repair read-back is unavailable.');
        }
        foreach ($state['repair']['added_keywords'] as $added) {
            $confirmed = array_filter($after['keywords'] ?? [], fn ($k) => ($k['resource'] ?? $k['resource_name'] ?? null) === $added['resource']
                && ($k['text'] ?? null) === $added['text'] && ($k['match_type'] ?? null) === $added['match_type']
                && in_array($k['status'] ?? null, ['ENABLED', 2], true)
                && (! isset($added['theme']) || (($k['ad_group_resource'] ?? null) === $added['ad_group_resource']
                    && ($k['ad_group_status'] ?? null) === 'ENABLED'
                    && (! isset($added['bid_micros']) || ($k['cpc_bid_micros'] ?? null) === $added['bid_micros']))));
            if (! $confirmed) {
                $state['repair']['errors'][] = ['code' => 'keyword_readback_mismatch', 'message' => 'Google has not confirmed the added keyword as enabled.'];
            }
        }
        $unchanged = $after;
        $addedResources = array_column($state['repair']['added_keywords'], 'resource');
        $unchanged['keywords'] = array_values(array_filter($after['keywords'] ?? [],
            fn ($keyword) => ! in_array($keyword['resource'] ?? $keyword['resource_name'] ?? null, $addedResources, true)));
        if ($this->fingerprint($fresh, $unchanged) !== $state['config_fingerprint']
            || ! $this->totalBudgetMatches($fresh, $after)) {
            $state['repair']['errors'][] = ['code' => 'configuration_changed_after_repair',
                'message' => 'Other live campaign settings changed during keyword creation. Review them before declaring delivery recovered.'];
        }
        $trace->step('platform_write', empty($state['repair']['errors']) && count($addedResources) === count($candidates) ? 'verified' : 'unverified', [
            ...$receipt, 'resource_ids' => $addedResources, 'observed' => ['count' => count($addedResources),
                'cpc_ceiling_micros' => $after['actual_cpc_ceiling_micros'] ?? null, 'total_budget_micros' => $after['total_budget_micros'] ?? null],
            'errors' => $state['repair']['errors']], $fresh->id);
        $state['repair']['readback_reach'] = $this->mutationReach($fresh, $after, $bounded);
        if (! ($state['repair']['readback_reach']['reach_gate']['ready'] ?? false)) {
            $state['repair']['errors'][] = ['code' => 'repair_reach_readback_unverified',
                'message' => 'The actual repaired keyword portfolio did not pass a fresh demand and affordable reach check. Review it before another automatic repair.'];
        }
        $state['config_fingerprint'] = $this->fingerprint($fresh, $after);
        $state['mutation_allowed'] = false;
        $state['verification'] = ['started_at' => $state['repair']['started_at'], ...($after['measurement'] ?? [])];
        $state['status'] = empty($state['repair']['errors']) && $state['repair']['added_keywords'] ? 'verifying' : 'needs_review';
        AgentActivity::record('search_delivery', 'reach_repair_started',
            'Added '.count($state['repair']['added_keywords']).' forecasted relevant keyword(s); waiting for subsequent Google Search traffic.',
            $fresh->customer_id, $fresh->id, ['added_count' => count($state['repair']['added_keywords']),
                'origin' => $state['repair']['origin'] ?? null, 'added_keywords' => $state['repair']['added_keywords'],
                'verified_limits' => $state['verified_limits'], 'errors' => $state['repair']['errors']], $state['status']);

        return $state['status'] === 'needs_review' ? $this->alertAndSave($fresh, $state) : $this->save($fresh, $state);
    }

    private function verify(Campaign $campaign, array $snapshot, array $state): array
    {
        $repairAt = CarbonImmutable::parse($state['repair']['started_at']);
        // Original restart metrics cannot prove that newly added keywords helped.
        $after = $this->inspect($campaign, $repairAt);
        $state['keyword_bid_status'] = $this->keywordBidStatus($after);
        if (! $after || ! isset($after['measurement']['impressions'])) {
            throw new \RuntimeException('Post-repair delivery verification is unavailable.');
        }
        $state['verification'] = ['started_at' => $repairAt->toIso8601String(), ...$after['measurement']];
        if (! is_string($after['measurement']['from'] ?? null)
            || CarbonImmutable::parse($after['measurement']['from'])->lt($repairAt)) {
            throw new \RuntimeException('Post-repair metrics include time before the repair.');
        }
        if (! empty($state['repair']['errors'])) {
            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'partial_repair_unresolved']);
        }
        if (($blocked = $this->servingBlocked($after)) !== null) {
            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => $blocked]);
        }
        if ($this->fingerprint($campaign, $after) !== $state['config_fingerprint']
            || ! $this->totalBudgetMatches($campaign, $after)
            || (isset($state['repair']['total_budget_micros']) && $state['repair']['total_budget_micros'] !== ($after['total_budget_micros'] ?? null))) {
            $state['repair']['errors'][] = ['code' => 'repair_configuration_changed',
                'message' => 'Live serving settings changed during verification. Review the current campaign before resetting this incident.'];

            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'configuration_changed_during_verification']);
        }
        $themeTrial = ($state['repair']['origin'] ?? null) === 'autonomous_theme';
        if ($themeTrial) {
            // Attribution is separate from the complete-hour campaign window.
            // Traffic on incumbents must never be reported as new-theme clicks.
            $state['repair']['keyword_performance'] = app(MeasureKeywordTrial::class, ['customer' => $campaign->customer])
                ->measure($campaign, array_column($state['repair']['added_keywords'], 'resource'),
                    $repairAt, CarbonImmutable::now($after['time_zone']));
        }
        if ($themeTrial) {
            $performance = $state['repair']['keyword_performance'];
            $perKeyword = [];
            foreach ($state['repair']['added_keywords'] as $added) {
                $stats = $performance['by_resource'][$added['resource']] ?? null;
                if (is_array($stats)) {
                    $perKeyword[] = ['resource_id' => $added['resource'], 'keyword' => $added['text'] ?? null,
                        'theme' => $added['theme'] ?? null, ...$stats];
                }
            }
            $performance['by_resource'] = $perKeyword;
            app(AgentTrace::class)->step('trial_outcome', $performance['status'] ?? 'unavailable', [
                'trial_id' => $state['repair']['started_at'], 'performance' => $performance,
                'resource_ids' => array_column($state['repair']['added_keywords'], 'resource'),
            ], $campaign->id);
        }
        $campaignRecovered = (int) $after['measurement']['impressions'] >= (int) config('optimization.search_delivery.min_impressions', 5)
            && (int) ($after['measurement']['clicks'] ?? 0) >= max(1, (int) config('optimization.search_delivery.min_meaningful_clicks', 3));
        if ($campaignRecovered && (! $themeTrial || ($state['repair']['keyword_performance']['clicks'] ?? 0) > 0)) {
            if (($state['status'] ?? null) !== 'recovered') {
                AgentActivity::record('search_delivery', 'reach_recovery_verified',
                    'Google Search traffic was observed after the keyword repair.',
                    $campaign->customer_id, $campaign->id, ['measurement' => $after['measurement'],
                        'keyword_performance' => $state['repair']['keyword_performance'] ?? null]);
            }

            $state['repair']['delivery_verified_at'] ??= now()->toIso8601String();

            return $this->save($campaign, [...$state, 'status' => 'recovered', 'blocked_reason' => null]);
        }
        $verificationHours = max(1, (int) config('optimization.search_delivery.verify_hours', 24));
        if (($state['repair']['purpose'] ?? null) === 'bounded_expansion') {
            $verificationHours = max($verificationHours, min(168, (int) ($state['repair']['verification_after_hours'] ?? $verificationHours)));
            if (! $this->evaluationHorizonFits($campaign, $after, $repairAt->addHours($verificationHours))) {
                return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review',
                    'blocked_reason' => 'insufficient_evaluation_horizon']);
            }
        }
        if ((int) ($after['measurement']['complete_hours'] ?? 0) >= $verificationHours) {
            if ($themeTrial && ($state['repair']['keyword_performance']['status'] ?? null) !== 'measured') {
                return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'keyword_performance_unavailable']);
            }
            if (($state['repair']['purpose'] ?? null) === 'bounded_expansion'
                && is_numeric($after['measurement']['conversions'] ?? null)
                && (float) $after['measurement']['conversions'] === 0.0) {
                return $this->rollbackBoundedExpansion($campaign, $after, $state);
            }

            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'repair_did_not_restore_search_traffic']);
        }

        return $this->save($campaign, [...$state, 'status' => 'verifying', 'blocked_reason' => null]);
    }

    private function rollbackBoundedExpansion(Campaign $campaign, array $snapshot, array $state): array
    {
        $current = $campaign->fresh(['customer']);
        if (! $current || ! $this->rollbackAuthorized($current, $snapshot)) {
            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_not_authorized']);
        }
        $resources = array_column($state['repair']['added_keywords'] ?? [], 'resource');
        $original = $state['repair']['baseline_keyword_resources'] ?? [];
        $customerId = $current->customer->cleanGoogleCustomerId();
        if ($resources === [] || count($resources) > 3 || count(array_unique($resources)) !== count($resources)
            || array_intersect($resources, $original) !== []) {
            return $this->alertAndSave($current, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_scope_unverified']);
        }
        foreach ($resources as $resource) {
            if (! is_string($resource) || ! preg_match('#^customers/'.preg_quote($customerId, '#').'/adGroupCriteria/[0-9]+~[0-9]+$#D', $resource)) {
                return $this->alertAndSave($current, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_scope_unverified']);
            }
            $rows = array_filter($snapshot['keywords'] ?? [], fn ($keyword) => ($keyword['resource_name'] ?? $keyword['resource'] ?? null) === $resource
                && ($keyword['status'] ?? null) === 'ENABLED');
            if (count($rows) !== 1) {
                return $this->alertAndSave($current, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_scope_unverified']);
            }
        }
        $this->pauseNewKeywords($current->customer, $resources, true);
        $live = $this->inspect($current, CarbonImmutable::parse($state['repair']['started_at']));
        $state['keyword_bid_status'] = $this->keywordBidStatus($live);
        $current = $current->fresh(['customer']);
        if (! $current || ! $live || ! $this->rollbackAuthorized($current, $live)
            || $this->fingerprint($current, $live) !== $state['config_fingerprint']) {
            return $this->alertAndSave($campaign, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_settings_changed']);
        }
        $state['keyword_bid_status'] = null;
        $state['repair']['rollback'] = ['started_at' => now()->toIso8601String(), 'status' => 'pending',
            'resources' => $resources, 'automatic_replay_allowed' => false];
        $this->save($current, $state);
        $receipt = ['action' => 'keyword_rollback', 'platform' => 'google', 'trial_id' => $state['repair']['started_at'], 'resource_ids' => $resources];
        app(AgentTrace::class)->step('write_intent', 'pending', $receipt, $current->id);
        $this->pauseNewKeywords($current->customer, $resources, false);
        $after = $this->inspect($current, CarbonImmutable::parse($state['repair']['started_at']));
        $state['keyword_bid_status'] = $this->keywordBidStatus($after);
        $expected = $live;
        foreach ($expected['keywords'] as &$keyword) {
            if (in_array($keyword['resource_name'] ?? $keyword['resource'] ?? null, $resources, true)) {
                $keyword['status'] = 'PAUSED';
            }
        }
        unset($keyword);
        if (! $after || $this->fingerprint($current, $expected) !== $this->fingerprint($current, $after)) {
            app(AgentTrace::class)->step('platform_write', 'unverified', $receipt, $current->id);

            return $this->alertAndSave($current, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rollback_unverified']);
        }
        app(AgentTrace::class)->step('platform_write', 'verified', $receipt, $current->id);
        $state['repair']['rollback']['status'] = 'verified';
        $state['repair']['rollback']['verified_at'] = now()->toIso8601String();
        $state['config_fingerprint'] = $this->fingerprint($current, $after);
        AgentActivity::record('search_delivery', 'bounded_expansion_rolled_back',
            'Paused only the newly researched keywords after the subsequent measurement did not demonstrate useful traffic. Original keywords, budgets and bids were preserved.',
            $current->customer_id, $current->id, ['resources' => $resources, 'measurement' => $state['verification'],
                'keyword_performance' => $state['repair']['keyword_performance'] ?? null]);

        return $this->alertAndSave($current, [...$state, 'status' => 'needs_review', 'blocked_reason' => 'bounded_expansion_rolled_back']);
    }

    private function rollbackAuthorized(Campaign $campaign, array $snapshot): bool
    {
        $cap = $snapshot['actual_cpc_ceiling_micros'] ?? null;
        $budget = $snapshot['daily_budget_micros'] ?? null;

        return $campaign->status === CampaignStatus::Active && ! $campaign->spend_safety_hold && ! $campaign->hasPassedEndDate()
            && $this->totalBudgetMatches($campaign, $snapshot)
            && $campaign->customer?->service_type === 'managed' && ! $campaign->customer->is_sandbox
            && $campaign->customer->google_ads_link_status !== 'revoked'
            && CampaignSpendGuardrails::activeTrial($campaign) === null
            && CampaignSpendGuardrails::automationLimits($campaign) !== null
            && Feature::for($campaign->customer)->active(AutoHealing::class)
            && ($snapshot['status'] ?? null) === 2 && ($snapshot['channel'] ?? null) === AdvertisingChannelType::SEARCH
            && is_int($cap) && CampaignSpendGuardrails::permitsKeywordBid($campaign, $cap)
            && is_int($budget) && CampaignSpendGuardrails::permitsDailyBudget($campaign, $budget);
    }

    private function evaluationHorizonFits(Campaign $campaign, array $snapshot, CarbonImmutable $requiredThrough): bool
    {
        try {
            $timezone = $snapshot['time_zone'];
            $ends = [$campaign->getAttribute('end_date'), $snapshot['end_date'] ?? null];
            foreach ($ends as $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $date = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
                if (! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
                    || CarbonImmutable::parse($date, $timezone)->endOfDay()->lt($requiredThrough)) {
                    return false;
                }
            }
            if (is_string($snapshot['end_date_time'] ?? null) && $snapshot['end_date_time'] !== ''
                && CarbonImmutable::parse($snapshot['end_date_time'], $timezone)->lt($requiredThrough)) {
                return false;
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function fingerprint(Campaign $campaign, array $snapshot): string
    {
        $settings = array_intersect_key($snapshot, array_flip(['status', 'start_date', 'end_date', 'start_date_time', 'end_date_time', 'channel', 'bidding_strategy', 'google_search_enabled', 'search_partners_enabled',
            'daily_budget_micros', 'actual_cpc_ceiling_micros', 'currency_code', 'time_zone', 'keywords', 'approved_ads', 'approved_ad_resources',
            'negative_keywords', 'geo_target_constants', 'excluded_geo_target_constants', 'included_geos', 'excluded_geos', 'language_constants', 'languages', 'ad_schedule',
            'device_bid_modifiers', 'unsupported_targeting', 'positive_geo_target_type', 'negative_geo_target_type', 'targeting_setting',
            'ad_group_targeting_modes', 'audience_criteria']));
        $settings['campaign_resource'] = $campaign->googleAdsResourceName();
        $settings['trial_started_at'] = CampaignSpendGuardrails::activeTrial($campaign)['started_at'] ?? null;
        $settings['keywords'] = array_map(fn ($keyword) => array_intersect_key($keyword,
            array_flip(['resource', 'resource_name', 'text', 'match_type', 'ad_group_resource', 'ad_group_status', 'status', 'cpc_bid_micros'])),
            $snapshot['keywords'] ?? []);
        $sort = function (array $data) use (&$sort): array {
            foreach ($data as &$value) {
                if (is_array($value)) {
                    $value = $sort($value);
                }
            }
            unset($value);
            if (array_is_list($data)) {
                usort($data, fn ($a, $b) => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));
            } else {
                ksort($data);
            }

            return $data;
        };

        return hash('sha256', json_encode($sort($settings), JSON_THROW_ON_ERROR));
    }

    private function save(Campaign $campaign, array $state): array
    {
        return DB::transaction(function () use ($campaign, $state): array {
            $locked = Campaign::withoutCustomerScope()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
            if (! $locked instanceof Campaign) {
                throw new \RuntimeException('The campaign is no longer available while saving delivery evidence.');
            }
            // These namespaces have independent writers and durable write journals.
            // Never erase or roll them back with an earlier delivery snapshot.
            $fresh = $locked->search_delivery_state ?? [];
            foreach (['ai_max_request', 'ai_max_setup', 'ai_max_monitor', 'cost_protection', 'market_research'] as $key) {
                unset($state[$key]);
                if (array_key_exists($key, $fresh)) {
                    $state[$key] = $fresh[$key];
                }
            }
            if (CampaignSpendGuardrails::aiMaxPilot($locked) !== null || CampaignSpendGuardrails::pendingAiMaxRequest($locked) !== null) {
                $pilot = CampaignSpendGuardrails::aiMaxPilot($locked) !== null;
                $state = [...$state, 'status' => $pilot ? 'native_automation' : 'pending_native_automation',
                    'blocked_reason' => $pilot ? 'ai_max_pilot_owns_optimization' : 'ai_max_request_pending', 'mutation_allowed' => false];
            }
            $locked->update(['search_delivery_state' => $state]);
            $campaign->setAttribute('search_delivery_state', $state);

            return $state;
        });
    }

    private function alertAndSave(Campaign $campaign, array $state): array
    {
        $state['mutation_allowed'] = false;
        $this->save($campaign, $state); // Diagnosis survives an email/queue outage.
        $key = hash('sha256', ($state['config_fingerprint'] ?? 'unknown').'|'.($state['evaluation_started_at'] ?? '').'|'.($state['blocked_reason'] ?? $state['status']));
        if (($state['alert_key'] ?? null) !== $key || empty($state['last_alert_at'])
            || CarbonImmutable::parse($state['last_alert_at'])->lte(now()->subHours(24))) {
            $content = GoogleSearchDeliveryAlertContent::forState($state);
            $message = $content['message'];
            try {
                CriticalAgentAlert::deliver('search_reach_watchdog', 'Search delivery needs review: '.$campaign->name,
                    $message, ['campaign_id' => $campaign->id, 'customer_id' => $campaign->customer_id,
                        'campaign_name' => $campaign->name, 'severity' => 'warning', 'dedupe_key' => $key,
                        ...$content, 'action_url' => route('campaigns.show', $campaign)],
                    CriticalAgentAlert::RECIPIENTS_BOTH, $campaign->customer);
                AgentActivity::record('search_delivery', 'reach_needs_review', $message,
                    $campaign->customer_id, $campaign->id, ['blocked_reason' => $state['blocked_reason'] ?? null,
                        'issues' => $state['diagnosis']['issues'] ?? []], $state['status']);
                $state['alert_key'] = $key;
                $state['last_alert_at'] = now()->toIso8601String();
            } catch (\Throwable $e) {
                report($e);
                Log::error('Search delivery alert could not be delivered', ['campaign_id' => $campaign->id, 'error' => $e->getMessage()]);
                $state['errors'][] = ['code' => 'search_delivery_alert_unavailable',
                    'message' => 'The diagnosis was saved, but its notification could not be delivered.'];
            }
        }

        return $this->save($campaign, $state);
    }

    private static function moneyToMicros(mixed $amount): int
    {
        $value = (string) $amount;
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            return 0;
        }
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');

        return ((int) $whole * 100 + (int) str_pad($fraction, 2, '0')) * 10_000;
    }

    protected function inspect(Campaign $campaign, \DateTimeInterface $since): ?array
    {
        return app(InspectSearchDelivery::class, ['customer' => $campaign->customer])->inspect($campaign, $since);
    }

    private function mutationReach(Campaign $campaign, array $snapshot, bool $boundedExpansion = false): array
    {
        $keywords = array_values(array_filter($snapshot['keywords'] ?? [], fn ($keyword) => ($keyword['status'] ?? null) === 'ENABLED'
            && ($keyword['ad_group_status'] ?? null) === 'ENABLED'));
        $assessment = $this->planner->assessMutation($campaign, $snapshot, $keywords);

        return ['assessment' => $assessment, 'reach_gate' => $boundedExpansion
            ? (new GoogleSearchReachGate)->evaluateBoundedExpansion($campaign, $snapshot, $assessment)
            : (new GoogleSearchReachGate)->evaluate($campaign, $snapshot, $assessment)];
    }

    protected function addKeyword(Customer $customer, array $candidate, int $cap): ?string
    {
        return app(SubmitSearchKeyword::class, ['customer' => $customer])->add($candidate, $cap);
    }

    protected function pauseNewKeywords(Customer $customer, array $resources, bool $validateOnly): void
    {
        $service = new class($customer) extends BaseGoogleAdsService
        {
            public function pause(array $resources, bool $validateOnly): void
            {
                $this->ensureClient();
                $operations = array_map(fn ($resource) => new AdGroupCriterionOperation([
                    'update' => new AdGroupCriterion(['resource_name' => $resource, 'status' => 3]),
                    'update_mask' => new FieldMask(['paths' => ['status']]),
                ]), $resources);
                $response = $this->client->getAdGroupCriterionServiceClient()->mutateAdGroupCriteria(new MutateAdGroupCriteriaRequest([
                    'customer_id' => $this->customer->cleanGoogleCustomerId(), 'operations' => $operations,
                    'partial_failure' => false, 'validate_only' => $validateOnly,
                ]), ['retrySettings' => ['retriesEnabled' => false, 'noRetriesRpcTimeoutMillis' => 30000]]);
                if ($response->hasPartialFailureError() || ! $validateOnly && count($response->getResults()) !== count($resources)) {
                    throw new \RuntimeException('Google did not confirm the bounded keyword rollback.');
                }
            }
        };
        $service->pause($resources, $validateOnly);
    }
}
