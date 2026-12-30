<?php

use App\Jobs\ArchiveActivityLogs;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Models\AgentActivity;
use App\Models\AgentExecution;
use App\Models\AgentRun;
use App\Models\ExceptionLog;
use App\Models\FeatureUsageDaily;
use App\Models\SignupFunnelJourney;
use App\Models\User;
use App\Notifications\ScheduledJobFailed;
use Illuminate\Support\Facades\Schedule;

/**
 * Notify admin users when a critical scheduled job fails.
 */
if (! function_exists('notifyAdminOnFailure')) {
    function notifyAdminOnFailure(string $jobName): \Closure
    {
        return function () use ($jobName) {
            $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get();
            foreach ($admins as $admin) {
                $admin->notify(new ScheduledJobFailed($jobName, 'Scheduled execution failed'));
            }
        };
    }
}

// DispatchAgentWork also picks up scheduled source imports, delayed reports
// and interrupted site checks. No external requests run in the scheduler.
Schedule::job(new DispatchAgentWork)->everyFiveMinutes()->withoutOverlapping();
Schedule::job(new \App\Jobs\Scheduled\MaintainKnowledgeHub)->dailyAt('03:30')->withoutOverlapping();
// Start the daily 7am Sydney snapshot or recover a missed delivery. Completed days are a no-op.
Schedule::job(new \App\Jobs\Scheduled\MonitorHubSearch)->everyThirtyMinutes()->withoutOverlapping();
Schedule::job(new \App\Jobs\Scheduled\DispatchScheduledPosts)->everyMinute()->withoutOverlapping();

// Maintenance runs separately from the five-minute agent dispatch.
Schedule::command('backup:run --only-db')->dailyAt('02:00')->runInBackground()->withoutOverlapping()->onFailure(notifyAdminOnFailure('backup:run'));
Schedule::command('backup:clean')->dailyAt('02:30')->runInBackground()->withoutOverlapping();
Schedule::command('backup:monitor')->dailyAt('03:00')->runInBackground()->withoutOverlapping();
Schedule::job(new ArchiveActivityLogs)->dailyAt('02:30')->withoutOverlapping();

Schedule::command('queue:prune-failed --hours=336')->daily()->runInBackground()->withoutOverlapping();
Schedule::command('queue:prune-batches --hours=336')->daily()->runInBackground()->withoutOverlapping();
Schedule::command('passport:purge --expired --hours=168')->dailyAt('03:15')->runInBackground()->withoutOverlapping();
Schedule::command('auth:clear-resets')->dailyAt('03:30')->runInBackground()->withoutOverlapping();

// Keep the existing 90-day expiry for old signup journeys. No new journeys are recorded.
$prunable = [ExceptionLog::class, AgentExecution::class, SignupFunnelJourney::class];
if (config('agent_work.legacy') === true) {
    require __DIR__.'/legacy/console.php';
    $prunable = [...$prunable, AgentRun::class, AgentActivity::class, FeatureUsageDaily::class];
}
Schedule::command('model:prune', ['--model' => $prunable])->daily()->runInBackground()->withoutOverlapping();
