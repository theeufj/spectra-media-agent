<?php

namespace App\Jobs\Scheduled;

use App\Jobs\ExecuteMarketingAction;
use App\Models\MarketingExecution;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class DispatchScheduledPosts implements ShouldQueue
{
    use Queueable;

    public int $timeout = 50;

    // The next minute's sweep can pick up anything not yet claimed.
    public int $tries = 1;

    public function handle(): void
    {
        if (! config('agent_work.enabled')) {
            return;
        }

        // The worker claims a scheduled post under lock. Redelivery is safe until that claim.
        MarketingExecution::where('status', 'scheduled')->whereNotNull('content_post_id')
            ->whereNotNull('approved_at')->where('publish_at', '<=', now())->where('expires_at', '>', now())
            ->select(['id', 'customer_id'])->eachById(function (MarketingExecution $action) {
                try {
                    ExecuteMarketingAction::dispatch($action->customer_id, $action->id);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }
}
