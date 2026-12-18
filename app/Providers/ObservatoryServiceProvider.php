<?php

namespace App\Providers;

use App\Models\AgentActivity;
use App\Models\AgentRun;
use App\Models\AiCost;
use App\Models\ExceptionLog;
use App\Services\Observatory\AgentTrace;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class ObservatoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(AgentTrace::class);
    }

    public function boot(): void
    {
        // Register once per application boot. The callback resolves the current worker scope.
        Queue::createPayloadUsing(static function ($connection, $queue, $payload) {
            $job = $payload['data']['command'] ?? null;
            if (! is_object($job) || ! str_starts_with($job::class, 'App\\Jobs\\')) {
                return [];
            }

            return ['observatory' => app(AgentTrace::class)->envelope($job)];
        });
        Event::listen(ScheduledTaskStarting::class, static function () {
            app(AgentTrace::class)->scheduled = true;
        });
        Event::listen([ScheduledTaskFinished::class, ScheduledTaskFailed::class], static function () {
            app(AgentTrace::class)->scheduled = false;
        });
        Event::listen(JobProcessing::class, static function (JobProcessing $event) {
            $job = $event->job;
            $payload = $job->payload();
            $name = $payload['data']['commandName'] ?? '';
            if (is_string($name) && str_starts_with($name, 'App\\Jobs\\') && $job->uuid()) {
                app(AgentTrace::class)->begin($name, $payload['observatory'] ?? [], $job->uuid(), $job->attempts());
            }
        });
        Event::listen(JobExceptionOccurred::class, static function (JobExceptionOccurred $event) {
            $trace = app(AgentTrace::class);
            if ($event->job->uuid() && ($trace->current()['queue_id'] ?? null) === $event->job->uuid()) {
                $trace->step('queue_exception', 'failed', ['error_type' => class_basename($event->exception)]);
            }
        });
        Event::listen(JobAttempted::class, static function (JobAttempted $event) {
            if ($event->job->uuid()) {
                app(AgentTrace::class)->finish($event->job->uuid(), ! $event->successful() ? 'failed' : ($event->job->isReleased() ? 'released' : null));
            }
        });

        foreach ([AgentRun::class, AgentActivity::class, AiCost::class, ExceptionLog::class] as $model) {
            $model::creating(static fn ($model) => app(AgentTrace::class)->link($model));
            $model::created(static fn ($model) => app(AgentTrace::class)->receipt($model));
        }
    }
}
