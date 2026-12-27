<?php

namespace App\Jobs;

use App\Models\MarketingExecution;
use App\Services\AgentWork\Execution\MarketingActions;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ExecuteMarketingAction implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $executionId) {}

    public function handle(MarketingActions $actions): void
    {
        $actions->run($this->customerId, $this->executionId);
    }

    public function failed(?\Throwable $exception): void
    {
        MarketingExecution::forCustomer($this->customerId)->whereKey($this->executionId)->where('status', 'running')
            ->update(['status' => 'unconfirmed', 'finished_at' => now(), 'payload' => null]);
    }

    public static function expire(): void
    {
        MarketingExecution::whereIn('status', ['review', 'queued', 'scheduled'])->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'finished_at' => now(), 'payload' => null]);
        MarketingExecution::where('status', 'running')->where('started_at', '<', now()->subMinutes(5))
            ->update(['status' => 'unconfirmed', 'finished_at' => now(), 'payload' => null]);
    }
}
