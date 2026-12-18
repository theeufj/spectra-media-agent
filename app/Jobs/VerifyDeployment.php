<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\Deployment\DeploymentVerifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Runs after deployment to verify that platform objects actually exist,
 * then transitions deployment_status from 'deployed' → 'verified'.
 *
 * Dispatched by DeployCampaign after a successful deployment.
 * Delayed by 60 seconds to allow platform propagation.
 */
class VerifyDeployment implements ShouldQueue
{
    /**
     * A soft-deleted customer/campaign mid-queue means the work is moot —
     * discard quietly instead of filling failed_jobs with ModelNotFound.
     */
    public $deleteWhenMissingModels = true;

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = [60, 120, 300]; // retry after 1m, 2m, 5m

    private DeploymentVerifier $verifier;

    public function __construct(
        protected Campaign $campaign
    ) {}

    public function handle(DeploymentVerifier $verifier): void
    {
        $this->verifier = $verifier;

        $strategies = $this->campaign->strategies()
            ->whereIn('deployment_status', ['deployed', 'deploy_unverified'])
            ->get();

        if ($strategies->isEmpty()) {
            Log::info("VerifyDeployment: No deployed strategies to verify for campaign {$this->campaign->id}");

            return;
        }

        $customer = $this->campaign->customer;

        $unverified = [];

        $trace = app(\App\Services\Observatory\AgentTrace::class);
        foreach ($strategies as $strategy) {
            $receipt = ['platform' => $strategy->platform, 'strategy_id' => $strategy->id, 'action' => 'deployment'];
            try {
                // "Can't verify this platform" is not "unverified".
                // ReconcileStuckDeployments checks supports() for exactly this
                // reason; skipping it here downgraded every successful
                // Microsoft/LinkedIn deploy to ⚠️ deploy_unverified 60 seconds
                // after it went live.
                if (! $this->verifier->supports($strategy->platform)) {
                    $trace->step('platform_write', 'unverified', [...$receipt, 'reason' => 'verification_disabled_or_unsupported'], $this->campaign->id);
                    Log::info("VerifyDeployment: Strategy {$strategy->id} ({$strategy->platform}) has no verification path — leaving as deployed");

                    continue;
                }

                $verified = $this->verifier->verify($strategy, $customer);

                $trace->step('platform_write', $verified ? 'verified' : 'unverified', $receipt, $this->campaign->id);
                $strategy->update([
                    'deployment_status' => $verified ? 'verified' : 'deploy_unverified',
                ]);

                if (! $verified) {
                    $unverified[] = $strategy->platform;
                }

                Log::info("VerifyDeployment: Strategy {$strategy->id} ({$strategy->platform}): ".($verified ? 'verified' : 'unverified'));
            } catch (\Throwable $e) {
                // Surface in the admin exception dashboard; the batch continues.
                $trace->step('deployment_check', 'failed', [...$receipt, 'error_type' => class_basename($e)], $this->campaign->id);
                report($e);
                Log::error("VerifyDeployment: Failed to verify strategy {$strategy->id}: ".$e->getMessage());
            }
        }

        // A supported platform whose objects can't be found is a real problem
        // the user was told nothing about — the deploy had already reported
        // success by the time this ran.
        if (! empty($unverified) && $customer) {
            foreach ($customer->users as $user) {
                $user->notify(new \App\Notifications\DeploymentFailed(
                    $this->campaign,
                    'We could not verify that your campaign on '.implode(', ', $unverified).' matches its reviewed settings. Review the deployment status for the reported differences, or contact support.'
                ));
            }
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('VerifyDeployment failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
