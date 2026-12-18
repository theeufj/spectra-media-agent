<?php

namespace App\Services\Agents;

use App\Contracts\Ads\AdsServiceFactory;
use App\Contracts\Ads\FacebookAdManager;
use App\Enums\CampaignStatus;
use App\Features\AutoHealing;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Services\Agents\Concerns\ParsesLlmJson;
use App\Services\Agents\Traits\RetryableApiOperation;
use App\Services\Campaigns\CampaignBudgetService;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\GoogleAds\CommonServices\GetCampaignPerformance;
use App\Support\GoogleAdPolicy;
use Google\Ads\GoogleAds\V26\Enums\CampaignPrimaryStatusReasonEnum\CampaignPrimaryStatusReason;
use Google\Ads\GoogleAds\V26\Enums\PolicyApprovalStatusEnum\PolicyApprovalStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

/**
 * SelfHealingAgent
 *
 * Automated agent for detecting and fixing ad issues across platforms.
 *
 * Supported Platforms:
 * - Google Ads: Disapproved ads, budget issues, delivery problems
 * - Facebook Ads: Ad disapprovals, account restrictions, creative issues
 *
 * Features:
 * - Policy diagnostics and review of replacement ads
 * - Automatic budget reallocation
 * - Delivery issue detection and remediation
 * - Cross-platform healing coordination
 * - Retry logic with exponential backoff
 */
class SelfHealingAgent
{
    use ParsesLlmJson;
    use RetryableApiOperation;

    protected array $config;

    protected string $platform = 'self_healing';

    public function __construct(?AdsServiceFactory $ads = null)
    {
        $this->ads = $ads;
        $this->config = config('budget_rules.self_healing', []);
    }

    /**
     * Declared rather than promoted, with a default, so partial mocks that
     * bypass the constructor leave it null instead of uninitialised.
     */
    private ?AdsServiceFactory $ads = null;

    /**
     * Whether this run may change anything on the ad platforms.
     *
     * Set per campaign from the AutoHealing flag at the top of heal(). It used
     * to be a local that only reached a log line and a result key, so a customer
     * who turned auto-healing off still got ads rewritten, budgets raised and
     * campaigns re-enabled — while the response told them diagnostics only.
     */
    private bool $autoHealingEnabled = true;

    /** Platform services for this run — synthetic for sandbox customers. */
    private function ads(): AdsServiceFactory
    {
        return $this->ads ??= app(AdsServiceFactory::class);
    }

    /**
     * Run self-healing checks on a campaign.
     * Automatically detects platform and runs appropriate healing.
     *
     * @return array Results of healing actions
     */
    public function heal(Campaign $campaign): array
    {
        $results = [
            'campaign_id' => $campaign->id,
            'platform' => null,
            'actions_taken' => [],
            'warnings' => [],
            'errors' => [],
            'healed_at' => now()->toIso8601String(),
        ];

        if (! $campaign->customer) {
            $results['errors'][] = 'Campaign has no associated customer';

            return $results;
        }

        $customer = $campaign->customer;

        // Check feature flag - if disabled, only run diagnostics (no mutations).
        // Every mutating branch below reads $this->autoHealingEnabled.
        $controlled = CampaignSpendGuardrails::automaticChangesSuspended($campaign) || $campaign->status === CampaignStatus::Paused;
        $this->autoHealingEnabled = ! $controlled && Feature::for($customer)->active(AutoHealing::class);
        if ($controlled) {
            $results['read_only_reason'] = 'Approved bounded trial or pause hold: diagnostics continue; automatic repairs are held for review.';
        }
        if (! $this->autoHealingEnabled) {
            $results['feature_flag'] = 'auto_healing disabled - diagnostics only';
            Log::info("SelfHealingAgent: auto_healing feature disabled for customer {$customer->id}, running diagnostics only");
        }
        $results['auto_healing_enabled'] = $this->autoHealingEnabled;

        // Heal Google Ads campaign
        if ($campaign->google_ads_campaign_id && $customer->google_ads_customer_id && EnabledPlatform::isEnabled('google')) {
            $results['platform'] = 'google_ads';
            $this->healGoogleAdsCampaign($campaign, $customer, $results);
        }

        // Heal Facebook Ads campaign
        if ($campaign->facebook_ads_campaign_id && $customer->facebook_ads_account_id && EnabledPlatform::isEnabled('facebook')) {
            $results['platform'] = $results['platform']
                ? 'multi_platform'
                : 'facebook_ads';
            $this->healFacebookAdsCampaign($campaign, $customer, $results);
        }

        // Heal Microsoft Ads campaign
        if ($campaign->microsoft_ads_campaign_id && $customer->microsoft_ads_account_id && EnabledPlatform::isEnabled('microsoft')) {
            $results['platform'] = $results['platform']
                ? 'multi_platform'
                : 'microsoft_ads';
            $this->healMicrosoftAdsCampaign($campaign, $customer, $results);
        }

        // Heal LinkedIn Ads campaign
        if ($campaign->linkedin_campaign_id && $customer->linkedin_ads_account_id && EnabledPlatform::isEnabled('linkedin')) {
            $results['platform'] = $results['platform']
                ? 'multi_platform'
                : 'linkedin_ads';
            $this->healLinkedInAdsCampaign($campaign, $customer, $results);
        }

        // Escalation is useful work, but it is not a successful repair.
        foreach ($results['actions_taken'] as $action) {
            if (empty($action['verified'])) {
                $results['warnings'][] = $action;
            }
        }

        // Log summary
        Log::info("SelfHealingAgent: Completed healing for campaign {$campaign->id}", [
            'actions_count' => count($results['actions_taken']),
            'warnings_count' => count($results['warnings']),
            'errors_count' => count($results['errors']),
        ]);

        // Cache the results for monitoring
        Cache::put(
            "self_healing:campaign:{$campaign->id}",
            $results,
            now()->addHours(24)
        );

        return $results;
    }

    public static function verifiedRepairs(array $results): array
    {
        return array_values(array_filter($results['actions_taken'] ?? [], static fn ($action) => ($action['verified'] ?? false) === true));
    }

    protected function healGoogleAdsCampaign(Campaign $campaign, Customer $customer, array &$results): void
    {
        $customerId = $customer->cleanGoogleCustomerId();
        $campaignResourceName = $campaign->google_ads_campaign_id;

        if (! str_starts_with($campaignResourceName, 'customers/')) {
            $campaignResourceName = "customers/{$customerId}/campaigns/{$campaignResourceName}";
        }

        // 1. Check for disapproved ads
        $this->healGoogleDisapprovedAds($customer, $customerId, $campaignResourceName, $results, $campaign);

        if (in_array('google_destination_unresolved', array_column($results['warnings'], 'type'), true)) {
            return;
        }

        // 2. Check for budget exhaustion
        $this->checkGoogleBudgetHealth($customer, $campaign, $customerId, $campaignResourceName, $results);

        // 3. Check for delivery issues
        $this->checkGoogleDeliveryHealth($customer, $campaign, $customerId, $campaignResourceName, $results);
    }

    /**
     * Heal Facebook Ads campaign issues.
     */
    protected function healFacebookAdsCampaign(Campaign $campaign, Customer $customer, array &$results): void
    {
        $accountId = str_replace('act_', '', $customer->facebook_ads_account_id);

        // 1. Check for disapproved ads
        $this->healFacebookDisapprovedAds($campaign, $customer, $results);

        // 2. Check for budget and delivery issues
        $this->checkFacebookDeliveryHealth($campaign, $customer, $results);

        // 3. Check for creative issues
        $this->checkFacebookCreativeHealth($campaign, $customer, $results);
    }

    /**
     * Find and fix disapproved Google Ads.
     *
     * $campaign trails $results so the existing positional callers keep working;
     * it is the campaign that owns these ads, and the healer needs it for the
     * landing page, the escalation history and the approval follow-up.
     */
    protected function healGoogleDisapprovedAds(Customer $customer, string $customerId, string $campaignResourceName, array &$results, Campaign $campaign): void
    {
        try {
            $ads = $this->executeWithRetry(
                operation: function () use ($customer, $customerId, $campaignResourceName) {
                    $getAdStatus = $this->ads()->adStatus($customer);

                    return ($getAdStatus)($customerId, $campaignResourceName);
                },
                operationName: 'get_google_ad_status',
                context: ['customer_id' => $customerId, 'campaign' => $campaignResourceName]
            );

            foreach ($ads as $ad) {
                // Check if ad is disapproved
                if ($ad['approval_status'] === PolicyApprovalStatus::DISAPPROVED) {
                    $this->handleGoogleDisapprovedAd($campaign, $customer, $customerId, $ad, $results);
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'Failed to check Google ad status: '.$e->getMessage();
            Log::error('SelfHealingAgent: Failed to check Google ad status', [
                'campaign' => $campaignResourceName,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Surface a disapproved Google ad for replacement review.
     */
    protected function handleGoogleDisapprovedAd(Campaign $campaign, Customer $customer, string $customerId, array $ad, array &$results): void
    {
        if (GoogleAdPolicy::isDestinationIssue($ad)) {
            $details = GoogleAdPolicy::details($ad);
            $message = 'Google ad destination requires attention: '.GoogleAdPolicy::summarize($ad).'. Ad copy has not been rewritten or resubmitted.';
            $results['warnings'][] = $details + [
                'type' => 'google_destination_unresolved',
                'platform' => 'google_ads',
                'severity' => 'high',
                'message' => $message,
                'action_required' => 'Restore access to the affected landing page, then recheck Google policy approval.',
            ];
            $fingerprint = hash('sha256', json_encode($details, JSON_THROW_ON_ERROR));
            $alreadyRecorded = AgentActivity::where('campaign_id', $campaign->id)
                ->where('action', 'google_destination_unresolved')
                ->where('details->policy_fingerprint', $fingerprint)
                ->where('created_at', '>=', now()->subDay())->exists();
            if (! $alreadyRecorded) {
                AgentActivity::record('self_healing', 'google_destination_unresolved', $message,
                    $customer->id, $campaign->id, $details + ['policy_fingerprint' => $fingerprint], 'needs_review');
            }

            return;
        }

        $maxAttempts = (int) ($this->config['max_fix_attempts'] ?? 3);

        // Get the policy violation reason
        $policyTopics = $ad['policy_topics'] ?? [];
        $violationReason = ! empty($policyTopics)
            ? implode(', ', array_column($policyTopics, 'topic'))
            : 'Unknown policy violation';
        $primaryTopic = trim(explode(',', $violationReason)[0]);

        // Check for recurring violation — if the same violation type was already
        // regenerated $maxAttempts times without sticking, escalate instead of
        // burning another Gemini call. Counted from AgentActivity: the
        // campaigns.healing_actions attribute this used to read is cast but has no
        // column behind it, so every read came back null and this never fired.
        $pastAttempts = $this->googleRegenerationCount($campaign, $primaryTopic);
        if ($pastAttempts >= $maxAttempts) {
            Log::warning('SelfHealingAgent: Recurring violation detected — escalating instead of regenerating', [
                'violation' => $violationReason,
                'past_count' => $pastAttempts,
                'campaign_id' => $campaign->id,
            ]);
            $results['actions_taken'][] = [
                'type' => 'escalated_recurring_violation',
                'platform' => 'google_ads',
                'reason' => $violationReason,
                'message' => "Same violation appeared {$pastAttempts} times. Manual review required.",
            ];
            $customer->users()->each(fn ($user) => $user->notify(
                new \App\Notifications\CriticalAgentAlert(
                    'self_healing',
                    'Recurring Google ad policy violation',
                    "Recurring policy violation on Google Ads: {$violationReason}. Auto-healing disabled — manual review required.",
                    ['ad' => $ad['resource_name'], 'customer_id' => $customer->id, 'campaign_id' => $campaign->id]
                )
            ));

            return;
        }

        $results['warnings'][] = [
            'type' => 'disapproved_ad',
            'platform' => 'google_ads',
            'message' => "Google rejected ad {$ad['resource_name']} ({$violationReason}). Review corrected creative before replacing it.",
            'severity' => 'high',
        ];
    }

    /**
     * How many times this agent has already rebuilt an ad on this campaign for
     * the same policy topic, inside the window a repeat still counts as the same
     * fight (30 days). The activity feed is the record — nothing on the campaign
     * row persists healing actions.
     */
    protected function googleRegenerationCount(Campaign $campaign, string $violationTopic): int
    {
        if ($violationTopic === '' || ! $campaign->exists) {
            return 0;
        }

        return AgentActivity::where('campaign_id', $campaign->id)
            ->where('agent_type', 'self_healing')
            ->where('action', 'google_ad_regenerated')
            ->where('details->violation_topic', $violationTopic)
            ->where('created_at', '>=', now()->subDays(30))
            ->count();
    }

    /**
     * Check and monitor Google budget health.
     */
    protected function checkGoogleBudgetHealth(Customer $customer, Campaign $campaign, string $customerId, string $campaignResourceName, array &$results): void
    {
        try {
            $metrics = $this->executeWithRetry(
                operation: function () use ($customer, $customerId, $campaignResourceName) {
                    $getPerformance = new GetCampaignPerformance($customer);

                    return ($getPerformance)($customerId, $campaignResourceName, 'TODAY');
                },
                operationName: 'get_google_campaign_performance',
                context: ['campaign' => $campaignResourceName]
            );

            if (! $metrics) {
                return;
            }

            $dailyBudget = $campaign->daily_budget ?? 0;
            $spentToday = ($metrics['cost_micros'] ?? 0) / 1000000;
            $hourOfDay = (int) now()->format('H');

            // If we've spent more than 80% of budget before noon, we might be pacing too fast
            if ($hourOfDay < 12 && $spentToday > ($dailyBudget * 0.8)) {
                Log::warning('SelfHealingAgent: Google campaign is pacing fast', [
                    'campaign_id' => $campaign->id,
                    'spent' => $spentToday,
                    'budget' => $dailyBudget,
                    'hour' => $hourOfDay,
                ]);

                $results['warnings'][] = [
                    'type' => 'budget_pacing',
                    'platform' => 'google_ads',
                    'message' => "Campaign spent \${$spentToday} of \${$dailyBudget} budget by hour {$hourOfDay}",
                    'severity' => 'medium',
                ];
            }

        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'Failed to check Google budget health: '.$e->getMessage();
        }
    }

    /**
     * Check Google delivery health for issues like limited serving status.
     */
    protected function checkGoogleDeliveryHealth(Customer $customer, Campaign $campaign, string $customerId, string $campaignResourceName, array &$results): void
    {
        // GAQL filters on the numeric id. Every Google executor stores the full
        // resource name in google_ads_campaign_id, so feeding the column straight
        // in produced "campaign.id = customers/123/campaigns/456" — rejected by
        // Google on every run, swallowed below, and an empty warnings list reads
        // as a healthy campaign.
        $campaignId = $campaign->googleCampaignNumericId();
        if (! $campaignId) {
            Log::debug('SelfHealingAgent: Skipping Google delivery check — no numeric campaign id', [
                'campaign_id' => $campaign->id,
                'stored_id' => $campaign->google_ads_campaign_id,
            ]);

            return;
        }

        try {
            $service = new class($customer) extends \App\Services\GoogleAds\BaseGoogleAdsService
            {
                public function getCampaignDeliveryStatus(string $customerId, string $campaignId): ?array
                {
                    $this->ensureClient();

                    $query = 'SELECT '.
                        'campaign.id, '.
                        'campaign.status, '.
                        'campaign.serving_status, '.
                        'campaign.bidding_strategy_type, '.
                        'campaign.primary_status, '.
                        'campaign.primary_status_reasons '.
                        'FROM campaign '.
                        "WHERE campaign.id = {$campaignId}";

                    $response = $this->searchQuery($customerId, $query);
                    foreach ($response->getIterator() as $row) {
                        $c = $row->getCampaign();

                        return [
                            'status' => $c->getStatus(),
                            'serving_status' => $c->getServingStatus(),
                            'bidding_strategy_type' => $c->getBiddingStrategyType(),
                            'primary_status' => $c->getPrimaryStatus(),
                            'primary_status_reasons' => iterator_to_array($c->getPrimaryStatusReasons()),
                        ];
                    }

                    return null;
                }
            };

            $status = $service->getCampaignDeliveryStatus($customerId, $campaignId);

            if (! $status) {
                return;
            }

            // Check serving status (2 = SERVING, 3 = NONE, 4 = ENDED, 5 = PENDING, 6 = SUSPENDED)
            $servingStatus = $status['serving_status'] ?? 0;
            if ($servingStatus === 3) {
                $results['warnings'][] = [
                    'type' => 'not_serving',
                    'platform' => 'google_ads',
                    'message' => 'Campaign is not serving',
                    'severity' => 'high',
                ];
            } elseif ($servingStatus === 6) {
                $results['warnings'][] = [
                    'type' => 'suspended',
                    'platform' => 'google_ads',
                    'message' => 'Campaign is suspended by Google',
                    'severity' => 'critical',
                ];
            }

            // Check primary status reasons for common issues
            $reasons = $status['primary_status_reasons'] ?? [];
            foreach ($reasons as $reason) {
                if ($reason === CampaignPrimaryStatusReason::BUDGET_CONSTRAINED) {
                    $results['warnings'][] = [
                        'type' => 'limited_by_budget',
                        'platform' => 'google_ads',
                        'message' => 'Campaign is limited by budget — consider increasing the daily budget',
                        'severity' => 'medium',
                    ];
                } elseif ($reason === CampaignPrimaryStatusReason::BIDDING_STRATEGY_LEARNING) {
                    $results['warnings'][] = [
                        'type' => 'bid_strategy_learning',
                        'platform' => 'google_ads',
                        'message' => 'Smart Bidding strategy is still in the learning phase',
                        'severity' => 'low',
                    ];
                }
            }

        } catch (\Throwable $e) {
            report($e);
            Log::debug('SelfHealingAgent: Could not check Google delivery health', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Find and fix disapproved Facebook ads.
     */
    protected function healFacebookDisapprovedAds(Campaign $campaign, Customer $customer, array &$results): void
    {
        try {
            $adService = $this->ads()->facebookAds($customer);

            // Get all ad sets for this campaign
            $response = $this->executeWithRetry(
                operation: function () use ($adService, $campaign) {
                    return $this->getFacebookAdsForCampaign($adService, $campaign);
                },
                operationName: 'get_facebook_ads',
                context: ['campaign_id' => $campaign->facebook_ads_campaign_id]
            );

            if (! $response) {
                return;
            }

            foreach ($response as $ad) {
                // Check for disapproved/rejected status
                $effectiveStatus = $ad['effective_status'] ?? '';
                $reviewStatus = $ad['review_feedback'] ?? [];

                if ($effectiveStatus === 'DISAPPROVED' || ! empty($reviewStatus)) {
                    $this->handleFacebookDisapprovedAd($campaign, $customer, $ad, $results);
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'Failed to check Facebook ad status: '.$e->getMessage();
            Log::error('SelfHealingAgent: Failed to check Facebook ad status', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Get all ads for a Facebook campaign by fetching ad sets then ads.
     */
    protected function getFacebookAdsForCampaign(FacebookAdManager $adService, Campaign $campaign): array
    {
        $customer = $campaign->customer;
        $adSetService = $this->ads()->facebookAds($customer);

        $adSets = $adSetService->listAdSets($campaign->facebook_ads_campaign_id);
        if (empty($adSets['data'])) {
            return [];
        }

        $allAds = [];
        foreach ($adSets['data'] as $adSet) {
            $ads = $adService->listAds($adSet['id']);
            if (! empty($ads['data'])) {
                foreach ($ads['data'] as $ad) {
                    $ad['adset_id'] = $adSet['id'];
                    $allAds[] = $ad;
                }
            }
        }

        return $allAds;
    }

    /**
     * Surface a disapproved Meta ad for replacement review.
     */
    protected function handleFacebookDisapprovedAd(Campaign $campaign, Customer $customer, array $ad, array &$results): void
    {
        // Extract rejection reason
        $reviewFeedback = $ad['review_feedback'] ?? [];
        $violationReason = is_array($reviewFeedback)
            ? implode(', ', array_values($reviewFeedback))
            : ($reviewFeedback ?: 'Unknown policy violation');

        $results['warnings'][] = [
            'type' => 'disapproved_ad',
            'platform' => 'facebook_ads',
            'message' => 'Meta rejected ad '.($ad['id'] ?? 'unknown')." ({$violationReason}). Review corrected creative before replacing it.",
            'severity' => 'high',
        ];
    }

    /**
     * Check Facebook delivery health.
     */
    protected function checkFacebookDeliveryHealth(Campaign $campaign, Customer $customer, array &$results): void
    {
        try {
            $insightService = $this->ads()->facebookInsights($customer);

            // Get today's insights
            $localTime = now($customer->timezone ?: config('app.timezone'));
            $dateToday = $localTime->toDateString();
            $insights = $insightService->getCampaignInsights(
                $campaign->facebook_ads_campaign_id,
                $dateToday,
                $dateToday
            );

            if ($insights === null) {
                return;
            }
            $data = $insights[0] ?? [];
            $impressions = $data['impressions'] ?? 0;
            $spend = $data['spend'] ?? 0;

            // Check for delivery issues
            $dailyBudget = $campaign->daily_budget ?? 0;
            $hourOfDay = $localTime->hour;

            // No impressions by mid-day
            if ($hourOfDay > 12 && $impressions == 0 && $campaign->status === CampaignStatus::Active) {
                $results['warnings'][] = [
                    'type' => 'no_delivery',
                    'platform' => 'facebook_ads',
                    'message' => 'Campaign has 0 impressions today despite being active',
                    'severity' => 'high',
                ];
            }

            // Fast pacing
            if ($hourOfDay < 12 && $dailyBudget > 0 && $spend > ($dailyBudget * 0.8)) {
                $results['warnings'][] = [
                    'type' => 'budget_pacing',
                    'platform' => 'facebook_ads',
                    'message' => "Campaign spent \${$spend} of \${$dailyBudget} budget by hour {$hourOfDay}",
                    'severity' => 'medium',
                ];
            }

        } catch (\Throwable $e) {
            report($e);
            // Silently log - insights might not be available
            Log::debug('SelfHealingAgent: Could not check Facebook delivery health', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Check Facebook creative health for fatigue and performance issues.
     */
    protected function checkFacebookCreativeHealth(Campaign $campaign, Customer $customer, array &$results): void
    {
        try {
            // Check for frequency fatigue (high frequency = creative fatigue)
            $insightService = $this->ads()->facebookInsights($customer);

            $periodEnd = now($customer->timezone ?: config('app.timezone'));
            $dateEnd = $periodEnd->toDateString();
            $dateStart = $periodEnd->copy()->subDays(6)->toDateString();

            $insights = $insightService->getCampaignInsights(
                $campaign->facebook_ads_campaign_id,
                $dateStart,
                $dateEnd,
                daily: false,
            );

            $data = $insights[0] ?? [];
            $frequency = $data['frequency'] ?? 0;
            $ctr = ($data['impressions'] ?? 0) > 0 ? 100 * ($data['inline_link_clicks'] ?? 0) / $data['impressions'] : 0;

            // High frequency indicates creative fatigue
            if ($frequency > 4) {
                $results['warnings'][] = [
                    'type' => 'creative_fatigue',
                    'platform' => 'facebook_ads',
                    'message' => "High ad frequency ({$frequency}) indicates creative fatigue",
                    'severity' => 'medium',
                    'recommendation' => 'Consider refreshing ad creatives or expanding audience',
                ];
            }

            // Low CTR might indicate creative issues
            if ($frequency > 2 && $ctr < 0.5) {
                $results['warnings'][] = [
                    'type' => 'low_engagement',
                    'platform' => 'facebook_ads',
                    'message' => "Low CTR ({$ctr}%) with frequency {$frequency}",
                    'severity' => 'medium',
                    'recommendation' => 'Test new creative variations',
                ];
            }

        } catch (\Throwable $e) {
            report($e);
            Log::debug('SelfHealingAgent: Could not check Facebook creative health', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Run bulk healing for all active campaigns of a customer.
     */
    public function healAllCampaigns(Customer $customer): array
    {
        $campaigns = $this->getActiveCampaigns($customer);

        $allResults = [
            'customer_id' => $customer->id,
            'campaigns_checked' => $campaigns->count(),
            'campaigns_healed' => 0,
            'total_actions' => 0,
            'total_warnings' => 0,
            'total_errors' => 0,
            'results' => [],
        ];

        foreach ($campaigns as $campaign) {
            $result = $this->heal($campaign);
            $allResults['results'][$campaign->id] = $result;

            if (self::verifiedRepairs($result) !== []) {
                $allResults['campaigns_healed']++;
                $allResults['total_actions'] += count(self::verifiedRepairs($result));
            }
            $allResults['total_warnings'] += count($result['warnings'] ?? []);
            $allResults['total_errors'] += count($result['errors']);
        }

        return $allResults;
    }

    /**
     * Get active campaigns for a customer.
     */
    protected function getActiveCampaigns(Customer $customer)
    {
        return Campaign::where('customer_id', $customer->id)
            ->where('status', 'active')
            ->get();
    }

    /**
     * Heal Microsoft Ads campaign issues.
     * Checks for delivery problems and performance anomalies in stored data.
     */
    protected function healMicrosoftAdsCampaign(Campaign $campaign, Customer $customer, array &$results): void
    {
        try {
            // Check for zero-impression campaigns (delivery failure)
            $recentData = \App\Models\MicrosoftAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', '>=', now()->subDays(3)->toDateString())
                ->get();

            if ($recentData->isNotEmpty() && $recentData->sum('impressions') === 0) {
                $results['warnings'][] = [
                    'type' => 'zero_delivery',
                    'platform' => 'microsoft_ads',
                    'message' => 'Microsoft Ads campaign has zero impressions in last 3 days',
                    'suggestion' => 'Check campaign status, budget, and targeting settings in Microsoft Ads',
                ];

                // Try to check and fix campaign status
                try {
                    $service = app(\App\Services\MicrosoftAds\CampaignService::class, ['customer' => $customer]);
                    $status = $service->getCampaignStatus($campaign->microsoft_ads_campaign_id);

                    if (! $this->autoHealingEnabled) {
                        // Diagnostics-only mode: report the state, raise no budget
                        // and re-enable nothing.
                        $results['warnings'][] = [
                            'type' => 'delivery_remediation_skipped',
                            'platform' => 'microsoft_ads',
                            'message' => 'Campaign status is '.($status ?: 'unknown').' — auto-healing is off for this customer, so no budget or status change was made',
                            'severity' => 'medium',
                        ];
                    } elseif ($status && strtolower($status) === 'budgetpaused') {
                        $this->bumpMicrosoftBudget($campaign, $customer, $service, $results);
                    } elseif ($status && strtolower($status) === 'paused') {
                        // Re-enable paused campaign
                        $resumed = ManagedCampaignStatus::resumeMicrosoft($campaign, $service);
                        if ($resumed) {
                            $results['actions_taken'][] = [
                                'type' => 'campaign_resumed',
                                'platform' => 'microsoft_ads',
                                'message' => 'Microsoft confirmed the campaign is active.',
                                'verified' => true,
                            ];
                        } else {
                            $results['warnings'][] = ['type' => 'resume_unconfirmed', 'platform' => 'microsoft_ads'];
                        }
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $results['errors'][] = 'Microsoft campaign remediation could not be confirmed.';
                    Log::debug('SelfHealingAgent: Could not remediate Microsoft campaign: '.$e->getMessage());
                }
            }

            // Check for sudden performance drops
            $last7Days = \App\Models\MicrosoftAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', '>=', now()->subDays(7)->toDateString())
                ->sum('clicks');

            $prev7Days = \App\Models\MicrosoftAdsPerformanceData::where('campaign_id', $campaign->id)
                ->whereBetween('date', [now()->subDays(14)->toDateString(), now()->subDays(7)->toDateString()])
                ->sum('clicks');

            if ($prev7Days > 20 && $last7Days < $prev7Days * 0.5) {
                $results['warnings'][] = [
                    'type' => 'performance_drop',
                    'platform' => 'microsoft_ads',
                    'message' => 'Microsoft Ads clicks dropped >50% week over week',
                    'details' => "Previous week: {$prev7Days} clicks, This week: {$last7Days} clicks",
                ];

                // Use Gemini to suggest ad copy improvements
                try {
                    $gemini = app(\App\Services\GeminiService::class);
                    $response = $gemini->generateContent(
                        config('ai.models.default'),
                        "A Microsoft Ads campaign for '{$customer->name}' ({$customer->business_type}) experienced a >50% click drop. ".
                        "Previous week: {$prev7Days} clicks, this week: {$last7Days} clicks. ".
                        "Suggest 3 specific, actionable fixes (targeting, bid strategy, ad copy) in a JSON array with 'action' and 'reason' keys."
                    );
                    $results['ai_suggestions'][] = [
                        'type' => 'performance_recovery',
                        'platform' => 'microsoft_ads',
                        'suggestions' => $this->parseJson($response['text'] ?? ''),
                    ];
                } catch (\Throwable $e) {
                    report($e);
                    Log::debug('SelfHealingAgent: Gemini suggestion failed: '.$e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'Microsoft Ads healing failed: '.$e->getMessage();
            Log::error('SelfHealingAgent: Microsoft Ads healing error', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Lift a budget-paused Microsoft campaign's daily budget by 20%, inside the
     * ceilings that stop the lift running away.
     *
     * Each bump reads the value the previous bump wrote, and this check runs every
     * four hours plus again at 04:00 — uncapped, that compounds a $50 budget past
     * $170 in a day with nobody approving a cent of it, and the hourly budget agent
     * then pushes the inflated figure to the live Google and Facebook campaigns on
     * the same row. Two ceilings: a bounded number of bumps per campaign (counted
     * from the activity feed, since nothing on the campaign row records them), and
     * the prepaid credit actually on hand — a daily budget larger than the balance
     * commits money that has not been collected.
     */
    protected function bumpMicrosoftBudget(Campaign $campaign, Customer $customer, \App\Services\MicrosoftAds\CampaignService $service, array &$results): void
    {
        $currentBudget = (float) ($campaign->daily_budget ?? 0);

        if ($currentBudget <= 0) {
            $results['warnings'][] = [
                'type' => 'budget_alert',
                'platform' => 'microsoft_ads',
                'message' => 'Campaign is budget-paused - may need budget increase',
            ];

            return;
        }

        $maxBumps = (int) ($this->config['max_fix_attempts'] ?? 3);
        $pastBumps = AgentActivity::where('campaign_id', $campaign->id)
            ->where('agent_type', 'self_healing')
            ->where('action', 'microsoft_budget_increase')
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        if ($pastBumps >= $maxBumps) {
            $results['warnings'][] = [
                'type' => 'budget_bump_exhausted',
                'platform' => 'microsoft_ads',
                'message' => "Campaign is still budget-paused after {$pastBumps} automatic budget increases — the budget needs a human decision",
                'severity' => 'high',
            ];

            return;
        }

        $newBudget = round($currentBudget * 1.2, 2);
        /** @var \App\Models\AdSpendCredit|null $credit */
        $credit = $customer->adSpendCredit()->first();

        if ($credit && $newBudget > (float) $credit->current_balance) {
            $results['warnings'][] = [
                'type' => 'budget_bump_blocked',
                'platform' => 'microsoft_ads',
                'message' => "Not raising the daily budget to \${$newBudget}: only \${$credit->current_balance} of prepaid credit remains",
                'severity' => 'high',
            ];

            return;
        }

        $id = $campaign->microsoft_ads_campaign_id;
        $read = static function () use ($service, $id) {
            $row = $service->getCampaign($id)['Campaigns']['Campaign'] ?? [];
            $row = array_is_list($row) ? ($row[0] ?? []) : $row;

            return (string) ($row['Id'] ?? '') === $id ? CampaignSpendGuardrails::moneyToMicros($row['DailyBudget'] ?? null) : null;
        };
        $target = CampaignSpendGuardrails::moneyToMicros($newBudget);
        $previous = $read();
        if ($previous !== CampaignSpendGuardrails::moneyToMicros($currentBudget)
            || ! $this->permitsHealingBudget($campaign, 'microsoft', $target)) {
            $results['warnings'][] = ['type' => 'budget_bump_blocked', 'platform' => 'microsoft_ads', 'message' => 'Review the verified allocation and spending limits before raising this budget.'];

            return;
        }
        if (! PlatformWrite::confirm($campaign, 'microsoft', $id, 'daily_budget_micros', $target, $previous,
            fn () => $service->updateBudget($id, $newBudget), $read, 'budget_paused')) {
            $results['errors'][] = 'Microsoft budget increase could not be verified.';

            return;
        }

        $results['actions_taken'][] = [
            'type' => 'budget_increase',
            'platform' => 'microsoft_ads',
            'verified' => true,
            'message' => "Increased daily budget from \${$currentBudget} to \${$newBudget} to restore delivery",
        ];
        $campaign->update(['daily_budget' => $newBudget]);

        // The attempt count above is read back from these rows.
        AgentActivity::record(
            'self_healing',
            'microsoft_budget_increase',
            "Raised the Microsoft Ads daily budget from \${$currentBudget} to \${$newBudget} to clear a budget pause",
            $customer->id,
            $campaign->id,
            ['from' => $currentBudget, 'to' => $newBudget, 'attempt' => $pastBumps + 1]
        );
    }

    /** Never spend another platform's allocation to restore delivery. */
    private function permitsHealingBudget(Campaign $campaign, string $platform, int $micros): bool
    {
        $current = $campaign->fresh(['customer', 'strategies']);
        $field = $platform === 'linkedin' ? 'linkedin_campaign_id' : 'microsoft_ads_campaign_id';
        $account = $platform.'_ads_account_id';

        return $current && $current->customer_id === $campaign->customer_id
            && $current->$field === $campaign->$field && $current->customer?->$account === $campaign->customer?->$account
            && ! $current->google_ads_campaign_id && ! $current->facebook_ads_campaign_id
            && ! ($current->microsoft_ads_campaign_id && $current->linkedin_campaign_id)
            && $current->strategies->count() <= 1 && (float) ($current->billing_budget_multiplier ?? 1) === 1.0
            && ! app(CampaignBudgetService::class)->automaticHoldReason($current)
            && CampaignSpendGuardrails::permitsDailyBudget($current, $micros)
            && $micros <= CampaignSpendGuardrails::moneyToMicros($current->approved_daily_budget)
            && ($current->customer->isSelfFundedAds() || $micros <= CampaignSpendGuardrails::moneyToMicros($current->customer->adSpendCredit()->first()?->current_balance));
    }

    /**
     * Heal LinkedIn Ads campaign issues.
     * Checks for delivery problems and performance anomalies in stored data.
     */
    protected function healLinkedInAdsCampaign(Campaign $campaign, Customer $customer, array &$results): void
    {
        try {
            // Check for zero-impression campaigns
            $recentData = \App\Models\LinkedInAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', '>=', now()->subDays(3)->toDateString())
                ->get();

            if ($recentData->isNotEmpty() && $recentData->sum('impressions') === 0) {
                $results['warnings'][] = [
                    'type' => 'zero_delivery',
                    'platform' => 'linkedin_ads',
                    'message' => 'LinkedIn Ads campaign has zero impressions in last 3 days',
                    'suggestion' => 'Check campaign status, budget, and audience targeting on LinkedIn',
                ];

                // Try to check and fix campaign status
                try {
                    $service = app(\App\Services\LinkedInAds\CampaignService::class, ['customer' => $customer]);
                    // `linkedin_campaign_id`, not `linkedin_ads_campaign_id`:
                    // LinkedIn is the one platform that does not carry the
                    // `_ads_` infix. Reading the wrong name gave null, so the
                    // healer silently gave up on every LinkedIn campaign
                    // instead of restarting the paused ones it had just
                    // diagnosed as serving zero impressions.
                    $linkedInCampaignId = preg_replace('/^urn:li:sponsoredCampaign:/', '', $campaign->linkedin_campaign_id);

                    if ($linkedInCampaignId) {
                        $campaignData = $service->getCampaign($linkedInCampaignId);
                        $status = $campaignData['status'] ?? null;

                        if ($status === 'PAUSED') {
                            // Diagnostics-only mode reports the pause instead of lifting it.
                            if (! $this->autoHealingEnabled) {
                                $results['warnings'][] = [
                                    'type' => 'campaign_paused',
                                    'platform' => 'linkedin_ads',
                                    'message' => 'LinkedIn campaign is paused — auto-healing is off for this customer, so it was left paused',
                                    'severity' => 'high',
                                ];
                            } elseif (ManagedCampaignStatus::linkedIn($campaign, $service, 'ACTIVE', 'zero_delivery')) {
                                $results['actions_taken'][] = [
                                    'type' => 'campaign_resumed',
                                    'platform' => 'linkedin_ads',
                                    'message' => 'LinkedIn confirmed the campaign is active.',
                                    'verified' => true,
                                ];
                            } else {
                                $results['warnings'][] = ['type' => 'resume_unconfirmed', 'platform' => 'linkedin_ads'];
                            }
                        } elseif ($status === 'DRAFT') {
                            $results['warnings'][] = [
                                'type' => 'campaign_draft',
                                'platform' => 'linkedin_ads',
                                'message' => 'LinkedIn campaign is still in DRAFT status — needs manual launch',
                            ];
                        }

                        // Check budget adequacy (a write, so it obeys the flag too)
                        $dailyBudget = $campaignData['dailyBudget']['amount'] ?? null;
                        if ($this->autoHealingEnabled && $status === 'ACTIVE' && $dailyBudget && floatval($dailyBudget) < 10) {
                            $newBudget = round(floatval($dailyBudget) * 1.5, 2);
                            $micros = CampaignSpendGuardrails::moneyToMicros($newBudget);
                            $account = 'urn:li:sponsoredAccount:'.preg_replace('/^urn:li:sponsoredAccount:/', '', $customer->linkedin_ads_account_id);
                            $currency = config('linkedinads.defaults.currency', 'USD');
                            $amount = static function (?array $row) use ($linkedInCampaignId, $account, $currency) {
                                return ($row['account'] ?? null) === $account && ($row['dailyBudget']['currencyCode'] ?? null) === $currency
                                    && preg_replace('/^urn:li:sponsoredCampaign:/', '', (string) ($row['id'] ?? '')) === $linkedInCampaignId
                                    ? CampaignSpendGuardrails::moneyToMicros($row['dailyBudget']['amount'] ?? null) : null;
                            };
                            if (! $amount($campaignData) || ! $this->permitsHealingBudget($campaign, 'linkedin', $micros)
                                || $micros > CampaignSpendGuardrails::moneyToMicros($campaign->daily_budget)) {
                                $results['warnings'][] = ['type' => 'budget_bump_blocked', 'platform' => 'linkedin_ads'];
                            } elseif (PlatformWrite::confirm($campaign, 'linkedin', $linkedInCampaignId, 'daily_budget_micros', $micros, $amount($campaignData),
                                fn () => $service->updateBudget($linkedInCampaignId, $newBudget) !== null,
                                fn () => $amount($service->getCampaign($linkedInCampaignId)), 'zero_delivery')) {
                                $results['actions_taken'][] = [
                                    'type' => 'budget_increase', 'platform' => 'linkedin_ads', 'verified' => true,
                                    'message' => "LinkedIn confirmed the daily budget changed from {$dailyBudget} to {$newBudget} {$currency}.",
                                ];
                            } else {
                                $results['errors'][] = 'LinkedIn budget increase could not be verified.';
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $results['errors'][] = 'LinkedIn campaign remediation could not be confirmed.';
                    Log::debug('SelfHealingAgent: Could not remediate LinkedIn campaign: '.$e->getMessage());
                }
            }

            // Check for sudden performance drops
            $last7Days = \App\Models\LinkedInAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', '>=', now()->subDays(7)->toDateString())
                ->sum('clicks');

            $prev7Days = \App\Models\LinkedInAdsPerformanceData::where('campaign_id', $campaign->id)
                ->whereBetween('date', [now()->subDays(14)->toDateString(), now()->subDays(7)->toDateString()])
                ->sum('clicks');

            if ($prev7Days > 10 && $last7Days < $prev7Days * 0.5) {
                $results['warnings'][] = [
                    'type' => 'performance_drop',
                    'platform' => 'linkedin_ads',
                    'message' => 'LinkedIn Ads clicks dropped >50% week over week',
                    'details' => "Previous week: {$prev7Days} clicks, This week: {$last7Days} clicks",
                ];

                // Use Gemini to suggest recovery actions
                try {
                    $gemini = app(\App\Services\GeminiService::class);
                    $response = $gemini->generateContent(
                        config('ai.models.default'),
                        "A LinkedIn Ads campaign for '{$customer->name}' ({$customer->business_type}) experienced a >50% click drop. ".
                        "Previous week: {$prev7Days} clicks, this week: {$last7Days} clicks. ".
                        "Suggest 3 specific, actionable fixes (audience targeting, bid strategy, ad creative) in a JSON array with 'action' and 'reason' keys."
                    );
                    $results['ai_suggestions'][] = [
                        'type' => 'performance_recovery',
                        'platform' => 'linkedin_ads',
                        'suggestions' => $this->parseJson($response['text'] ?? ''),
                    ];
                } catch (\Throwable $e) {
                    report($e);
                    Log::debug('SelfHealingAgent: Gemini suggestion failed: '.$e->getMessage());
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'LinkedIn Ads healing failed: '.$e->getMessage();
            Log::error('SelfHealingAgent: LinkedIn Ads healing error', ['error' => $e->getMessage()]);
        }
    }
}
