<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\Agents\ExecutionContext;
use App\Services\Agents\ExecutionResult;
use App\Services\Agents\FacebookAdsExecutionAgent;
use App\Services\Agents\GoogleAdsExecutionAgent;
use App\Services\Agents\LinkedInAdsExecutionAgent;
use App\Services\Agents\MicrosoftAdsExecutionAgent;
use App\Services\Campaigns\CampaignMarketResearchWorkflow;
use App\Services\Deployment\CampaignLaunchIntent;
use App\Services\Deployment\DeploymentStrategy;
use App\Services\Deployment\FacebookAdsDeploymentStrategy;
use App\Services\Deployment\GoogleAdsDeploymentStrategy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class DeploymentService
{
    /**
     * Deploy a campaign strategy using either execution agents (new) or deployment strategies (legacy).
     *
     * @param  Campaign  $campaign  The campaign to deploy
     * @param  Strategy  $strategy  The strategy to deploy
     * @param  Customer  $customer  The customer/account owner
     * @param  bool  $useAgents  Whether to use new execution agents (default: true)
     * @return array Result array with 'success' boolean and optional 'result' or 'error'
     */
    public static function deploy(
        Campaign $campaign,
        Strategy $strategy,
        Customer $customer,
        bool $useAgents = true
    ): array {
        // Both execution paths share this boundary. Queuing a job, calling the
        // service directly or choosing the legacy adapter cannot approve an
        // unresearched new strategy. Existing platform repairs keep their
        // independent live safety checks and do not acquire a new spend grant.
        $current = $campaign->fresh();
        $target = $strategy->fresh();
        if (! $current || ! $target || $target->campaign_id !== $current->id
            || $current->customer_id !== $customer->id) {
            return ['success' => false, 'error' => 'The strategy and advertising account do not belong to this campaign.'];
        }
        if ($target->launch_intent !== null && ! app(CampaignLaunchIntent::class)->canPublish($target)) {
            $message = 'The approved campaign, selected ads, platform account or funding changed. Review the campaign again before launching.';
            $target->update(['deployment_status' => 'failed', 'deployment_error' => $message]);

            return ['success' => false, 'error' => $message];
        }
        $target->setRelation('campaign', $current);
        if ($target->requiresInitialMarketResearch()) {
            try {
                app(CampaignMarketResearchWorkflow::class)->assertApproved($current);
            } catch (ValidationException $e) {
                return ['success' => false, 'error' => $e->validator->errors()->first(), 'requires_market_research' => true];
            }
        }
        $campaign = $current;
        $strategy = $target;
        $customer = $current->customer;

        // Check feature flag from environment
        $useAgentsFlag = config('app.use_execution_agents', true);
        $useAgents = $useAgents && $useAgentsFlag;

        Log::info('DeploymentService: Deploying strategy', [
            'campaign_id' => $campaign->id,
            'strategy_id' => $strategy->id,
            'platform' => $strategy->platform,
            'use_agents' => $useAgents,
        ]);

        if ($useAgents) {
            return self::deployWithAgent($campaign, $strategy, $customer);
        } else {
            return self::deployWithStrategy($campaign, $strategy, $customer);
        }
    }

    /**
     * Deploy using new AI-powered execution agents.
     */
    protected static function deployWithAgent(
        Campaign $campaign,
        Strategy $strategy,
        Customer $customer
    ): array {
        try {
            $agent = self::getAgent($strategy->platform, $customer);

            if (! $agent) {
                Log::warning("No execution agent found for platform: {$strategy->platform}");

                return [
                    'success' => false,
                    'error' => "No execution agent available for platform: {$strategy->platform}",
                ];
            }

            // Create execution context
            $context = ExecutionContext::create($strategy, $campaign, $customer);

            // Mark strategy as deploying
            $strategy->deployment_status = 'deploying';
            $strategy->save();

            // Execute with agent
            $result = $agent->execute($context);

            self::persistAgentResult($strategy, $result);

            if ($result->success) {
                Log::info('DeploymentService: Successfully deployed with agent', [
                    'campaign_id' => $campaign->id,
                    'strategy_id' => $strategy->id,
                    'platform' => $strategy->platform,
                    'execution_time' => $result->executionTime,
                    'platform_ids' => count($result->platformIds),
                ]);

                return [
                    'success' => true,
                    'result' => $result,
                ];
            } else {
                Log::error('DeploymentService: Agent deployment failed', [
                    'campaign_id' => $campaign->id,
                    'strategy_id' => $strategy->id,
                    'platform' => $strategy->platform,
                    'errors' => $result->errorMessage(),
                ]);

                return [
                    'success' => false,
                    'error' => $result->errorMessage(', '),
                    'result' => $result,
                ];
            }

        } catch (\Throwable $e) {
            // Catch Throwable, not Exception: a TypeError or ArgumentCountError in
            // an execution agent is exactly the kind of fault that used to sail
            // past this handler and strand the row.
            //
            // The strategy is already marked 'deploying' by this point. Leaving it
            // there makes the state terminal — VerifyDeployment only looks at
            // 'deployed', and the idempotency guard refuses to redeploy anything
            // still 'deploying'. Mark it failed so it can be retried.
            //
            // This cannot cover a worker killed mid-execute (no catch runs at all);
            // ReconcileStuckDeployments sweeps up that case.
            $strategy->deployment_status = 'failed';
            $strategy->deployment_error = $e->getMessage();
            $strategy->save();

            report($e);
            Log::error('DeploymentService: Exception during agent deployment: '.$e->getMessage(), [
                'campaign_id' => $campaign->id,
                'strategy_id' => $strategy->id,
                'platform' => $strategy->platform,
                'exception' => $e,
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /** Preserve readiness written by a repair or verifier during deployment. */
    protected static function persistAgentResult(Strategy $strategy, ExecutionResult $result): void
    {
        DB::transaction(function () use ($strategy, $result) {
            $locked = Strategy::whereKey($strategy->id)->lockForUpdate()->firstOrFail();
            $metadata = array_replace($locked->execution_result['metadata'] ?? [], $result->metadata);
            if (isset($locked->execution_result['metadata']['conversion_goal_readiness'])) {
                $metadata['conversion_goal_readiness'] = self::mergeGoalReadiness(
                    $locked->execution_result['metadata']['conversion_goal_readiness'],
                    $result->metadata['conversion_goal_readiness'] ?? [],
                );
            }
            $locked->forceFill([
                'execution_plan' => $result->plan?->toArray(),
                'execution_result' => [
                    'success' => $result->success,
                    'platform_ids' => $result->platformIds,
                    'execution_time' => $result->executionTime,
                    'errors' => $result->errors,
                    'warnings' => $result->warnings,
                    'metadata' => $metadata,
                    'executed_at' => now()->toIso8601String(),
                ],
                'execution_time' => $result->executionTime,
                'execution_errors' => $result->errors,
                'deployment_status' => $result->success ? 'deployed' : 'failed',
                'deployment_error' => $result->success ? null : $result->errorMessage(),
                'deployed_at' => $result->success ? now() : null,
            ])->save();
        });
        $strategy->refresh();
    }

    private static function mergeGoalReadiness(array $current, array $incoming): array
    {
        $currentTime = isset($current['checked_at']) && is_string($current['checked_at'])
            ? strtotime($current['checked_at']) : false;
        $incomingTime = isset($incoming['checked_at']) && is_string($incoming['checked_at'])
            ? strtotime($incoming['checked_at']) : false;

        // The locked row may contain a check completed while execution was in
        // flight. On equal timestamps, that latest persisted writer also wins.
        if ($currentTime !== false && ($incomingTime === false || $incomingTime <= $currentTime)) {
            return $current;
        }

        return array_replace($current, $incoming);
    }

    /**
     * Deploy using legacy deployment strategies.
     */
    protected static function deployWithStrategy(
        Campaign $campaign,
        Strategy $strategy,
        Customer $customer
    ): array {
        try {
            $deploymentStrategy = self::getStrategy($strategy->platform, $customer);

            if (! $deploymentStrategy) {
                Log::warning("No deployment strategy found for platform: {$strategy->platform}");

                return [
                    'success' => false,
                    'error' => "No deployment strategy available for platform: {$strategy->platform}",
                ];
            }

            $success = $deploymentStrategy->deploy($campaign, $strategy);

            if ($success) {
                Log::info('DeploymentService: Successfully deployed with legacy strategy', [
                    'campaign_id' => $campaign->id,
                    'strategy_id' => $strategy->id,
                    'platform' => $strategy->platform,
                ]);

                return ['success' => true];
            } else {
                Log::error('DeploymentService: Legacy strategy deployment failed', [
                    'campaign_id' => $campaign->id,
                    'strategy_id' => $strategy->id,
                    'platform' => $strategy->platform,
                ]);

                return [
                    'success' => false,
                    'error' => $strategy->deployment_error ?: "Deployment failed for {$strategy->platform}",
                ];
            }

        } catch (\Throwable $e) {
            report($e);
            Log::error('DeploymentService: Exception during legacy deployment: '.$e->getMessage(), [
                'campaign_id' => $campaign->id,
                'strategy_id' => $strategy->id,
                'platform' => $strategy->platform,
                'exception' => $e,
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get execution agent for platform.
     *
     * @param  string  $platform  Platform name
     * @param  Customer  $customer  Customer/account owner
     * @return GoogleAdsExecutionAgent|FacebookAdsExecutionAgent|null
     */
    protected static function getAgent(string $platform, Customer $customer): mixed
    {
        return match (self::normalizePlatform($platform)) {
            'google' => new GoogleAdsExecutionAgent($customer),
            'facebook' => new FacebookAdsExecutionAgent($customer),
            'microsoft' => new MicrosoftAdsExecutionAgent($customer),
            'linkedin' => new LinkedInAdsExecutionAgent($customer),
            default => null
        };
    }

    /**
     * Factory method to get the correct deployment strategy for a given platform (legacy).
     *
     * @param  string  $platform  The name of the platform (e.g., 'Google Ads (SEM)', 'Facebook Ads').
     * @param  Customer  $customer  The customer object containing the necessary credentials.
     */
    protected static function getStrategy(string $platform, Customer $customer): ?DeploymentStrategy
    {
        return match (self::normalizePlatform($platform)) {
            'google' => app(GoogleAdsDeploymentStrategy::class, ['customer' => $customer]),
            'facebook' => app(FacebookAdsDeploymentStrategy::class, ['customer' => $customer]),
            default => null
        };
    }

    public static function normalizePlatform(string $platform): string
    {
        $normalized = strtolower(trim($platform));

        if (str_contains($normalized, 'google') || in_array($normalized, ['pmax', 'performance_max', 'performance max'], true)) {
            return 'google';
        }

        if (str_contains($normalized, 'facebook') || str_contains($normalized, 'meta') || str_contains($normalized, 'instagram')) {
            return 'facebook';
        }

        if (str_contains($normalized, 'microsoft') || str_contains($normalized, 'bing')) {
            return 'microsoft';
        }

        if (str_contains($normalized, 'linkedin')) {
            return 'linkedin';
        }

        return $normalized;
    }
}
