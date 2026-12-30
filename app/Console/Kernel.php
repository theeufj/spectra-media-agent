<?php

namespace App\Console;

use App\Console\Commands\ArchiveActivityLogsCommand;
use App\Console\Commands\BindAgentGtm;
use App\Console\Commands\BindAgentSearchConsole;
use App\Console\Commands\BindMarketingDestination;
use App\Console\Commands\CheckAgentDelivery;
use App\Console\Commands\EnableHubSearch;
use App\Console\Commands\ReconcileMarketingAction;
use App\Console\Commands\SyncAgentHubSpot;
use App\Console\Commands\SyncAgentPerformance;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

final class Kernel extends ConsoleKernel
{
    protected function commands(): void
    {
        if (config('agent_work.legacy') !== true) {
            // A new class in the retired commands directory must never silently
            // expose a billing or campaign operation on an agent worker.
            $this->commandPaths = [];
            $this->addCommands([
                ArchiveActivityLogsCommand::class,
                BindAgentGtm::class,
                BindAgentSearchConsole::class,
                BindMarketingDestination::class,
                CheckAgentDelivery::class,
                EnableHubSearch::class,
                ReconcileMarketingAction::class,
                SyncAgentHubSpot::class,
                SyncAgentPerformance::class,
            ]);
        }

        // Laravel leaves discovery to custom kernels. Keep console route files
        // (including the schedule) in both profiles.
        $this->discoverCommands();
    }
}
