<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Services\Agents\PerformanceAnomalyAlertAgent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Runs PerformanceAnomalyAlertAgent across all active customers every 4 hours.
 * Scheduled via app/Console/Kernel.php.
 *
 * Detects intra-day anomalies (CTR drops, CPC spikes, CVR drops, zero delivery)
 * and sends CriticalAgentAlerts with AI-generated explanations before the full
 * day's budget is wasted.
 */
class RunPerformanceAnomalyCheck implements ShouldQueue
{
    use \App\Jobs\Concerns\RecordsAgentRun, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 600; // 10 minutes

    public function handle(PerformanceAnomalyAlertAgent $agent): void
    {
        Log::info('RunPerformanceAnomalyCheck: Starting anomaly check');
        $runStart = $this->startRun();

        $customers = Customer::whereHas('campaigns', fn ($q) => $q->withDeployedPlatforms())->advertising()->get();

        $totalAlerts = 0;
        $errors = 0;

        foreach ($customers as $customer) {
            try {
                $alerts = $agent->runForCustomer($customer);
                $totalAlerts += count($alerts);
            } catch (\Throwable $e) {
                report($e);
                $errors++;
                Log::error("RunPerformanceAnomalyCheck: Error for customer {$customer->id}: ".$e->getMessage());
            }
        }

        Log::info('RunPerformanceAnomalyCheck: Completed', [
            'customers_checked' => $customers->count(),
            'alerts_sent' => $totalAlerts,
        ]);

        $this->finishRun($runStart, actions: $totalAlerts, errors: $errors, scope: $customers->count().' customers');
    }

    public function failed(\Throwable $e): void
    {
        Log::error('RunPerformanceAnomalyCheck: Job failed: '.$e->getMessage());
        $this->recordRunFailure($e);
    }
}
