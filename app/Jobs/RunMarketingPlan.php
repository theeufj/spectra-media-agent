<?php

namespace App\Jobs;

use App\Models\MarketingPlan;
use App\Services\AgentWork\Marketing\MarketingPlans;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RunMarketingPlan implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(public int $customerId, public int $planId, public int $revision) {}

    public static function dispatchDue(): void
    {
        MarketingPlan::where('status', 'active')->where(fn ($q) => $q->where('next_at', '<=', now())
            ->orWhereHas('runs', fn ($runs) => $runs->whereColumn('agent_investigations.plan_revision', 'marketing_plans.revision')
                ->whereColumn('agent_investigations.customer_id', 'marketing_plans.customer_id')
                ->where(fn ($run) => $run->whereNull('content_results')->orWhere('automation_status', 'waiting'))))
            ->eachById(function (MarketingPlan $plan) {
                try {
                    self::dispatch($plan->customer_id, $plan->id, $plan->revision);
                } catch (Throwable $error) {
                    report($error);
                }
            });
    }

    public function handle(MarketingPlans $plans): void
    {
        $plans->tick($this->customerId, $this->planId, $this->revision);
    }
}
