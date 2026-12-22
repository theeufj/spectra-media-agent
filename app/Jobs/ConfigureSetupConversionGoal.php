<?php

namespace App\Jobs;

use App\Models\Campaign;
use App\Services\Onboarding\SetupConversionGoal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ConfigureSetupConversionGoal implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 180;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Campaign $campaign, public string $requestId) {}

    public function handle(SetupConversionGoal $service): void
    {
        if (! $this->campaign->customer()->advertising()->exists()) {
            return;
        }

        $service->configure($this->campaign, $this->requestId);
    }

    public function failed(?\Throwable $exception): void
    {
        $campaign = $this->campaign->fresh();
        if ($campaign?->customer()->advertising()->exists()) {
            app(SetupConversionGoal::class)->failed($campaign, $this->requestId);
        }
    }
}
