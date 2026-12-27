<?php

namespace App\Jobs;

use App\Models\AgentInvestigation;
use App\Services\AgentWork\Execution\PlanBudgetGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CheckPlanBudget implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $investigationId) {}

    public function handle(PlanBudgetGuard $guard): void
    {
        $guard->check($this->customerId, $this->investigationId);
    }

    public function failed(?\Throwable $exception): void
    {
        AgentInvestigation::forCustomer($this->customerId)->whereKey($this->investigationId)
            ->whereIn('budget_result', ['checking', 'reading'])->update(['budget_result' => 'blocked']);
    }
}
