<?php

namespace App\Jobs\Scheduled;

use App\Services\Learn\HubSearchMonitor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

final class MonitorHubSearch implements ShouldQueue
{
    use Queueable;

    public int $timeout = 75;

    public int $tries = 2;

    public int $backoff = 100;

    public function handle(HubSearchMonitor $monitor): void
    {
        if (config('agent_work.enabled') && ! config('agent_work.legacy')
            && Cache::lock('learn:search:collect', 90)->get(fn () => $monitor->advance())) {
            self::dispatch()->delay(now()->addSeconds(2));
        }
    }
}
