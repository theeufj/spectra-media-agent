<?php

namespace Tests\Feature;

use App\Jobs\ArchiveActivityLogs;
use App\Jobs\DraftLearnArticle;
use App\Jobs\GenerateStudioImage;
use App\Jobs\ImportAgentSource;
use App\Jobs\IndexAgentDocument;
use App\Jobs\RunAgentWork;
use App\Jobs\Scheduled\DispatchAgentWork;
use App\Jobs\Scheduled\MaintainKnowledgeHub;
use App\Jobs\Scheduled\MonitorHubSearch;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\ProvisioningPlan;
use Tests\TestCase;

class AgentScheduleTest extends TestCase
{
    public function test_the_application_registers_only_agent_and_audit_commands(): void
    {
        $commands = Artisan::all();
        $application = array_filter($commands, static fn ($command) => str_starts_with($command::class, 'App\\Console\\Commands\\'));
        $this->assertEqualsCanonicalizing([
            'activity:archive', 'agents:bind-gtm', 'agents:bind-search-console',
            'agents:sync-hubspot', 'agents:sync-performance', 'learn:monitor',
            'agents:execution-bind', 'agents:execution-reconcile', 'agents:delivery-health',
        ], array_keys($application));
        foreach (['horizon', 'schedule:work', 'migrate', 'passport:keys', 'passport:purge', 'backup:run'] as $required) {
            $this->assertArrayHasKey($required, $commands);
        }
    }

    public function test_only_agent_dispatch_and_operational_maintenance_are_scheduled(): void
    {
        $jobs = [];
        $commands = [];
        foreach (app(Schedule::class)->events() as $event) {
            $this->assertTrue($event->withoutOverlapping);
            if ($event instanceof CallbackEvent) {
                $jobs[] = $event->getSummaryForDisplay();

                continue;
            }
            $this->assertTrue($event->runInBackground);
            $commands[] = explode(' ', Event::normalizeCommand($event->command))[2];
        }
        $this->assertEqualsCanonicalizing([
            DispatchAgentWork::class, \App\Jobs\Scheduled\DispatchScheduledPosts::class,
            MaintainKnowledgeHub::class, MonitorHubSearch::class, ArchiveActivityLogs::class,
        ], $jobs);
        $monitor = collect(app(Schedule::class)->events())->sole('description', MonitorHubSearch::class);
        $this->assertSame('*/30 * * * *', $monitor->getExpression());
        $maintenance = collect(app(Schedule::class)->events())->sole('description', MaintainKnowledgeHub::class);
        $this->assertSame('30 3 * * *', $maintenance->getExpression());
        $this->assertEqualsCanonicalizing([
            'backup:run', 'backup:clean', 'backup:monitor', 'queue:prune-failed',
            'queue:prune-batches', 'passport:purge', 'auth:clear-resets', 'model:prune',
        ], $commands);
    }

    public function test_the_five_minute_dispatcher_queues_agent_work_on_the_only_supervised_queue(): void
    {
        $queueFake = Queue::fake();
        $dispatcher = collect(app(Schedule::class)->events())->sole('description', DispatchAgentWork::class);
        $this->assertSame('*/5 * * * *', $dispatcher->getExpression());
        $dispatcher->run($this->app);
        Queue::assertPushed(DispatchAgentWork::class, 1);
        Queue::assertCount(1);

        $queue = config('queue.connections.redis.queue');
        $this->assertSame('agents', $queue);
        foreach (['database', 'beanstalkd', 'sqs'] as $driver) {
            $this->assertSame($queue, config("queue.connections.{$driver}.queue"));
        }
        $this->assertSame(['redis:agents' => 60], config('horizon.waits'));
        $plan = ProvisioningPlan::get('agent-test');
        foreach (['production', 'local'] as $environment) {
            $this->assertCount(1, $plan->plan[$environment]);
            $this->assertSame($queue, $plan->optionsFor($environment, 'supervisor-1')->queue);
        }
        foreach ([
            $queueFake->pushed(DispatchAgentWork::class)->sole(),
            new ImportAgentSource(1, 1),
            new RunAgentWork(1, 1, 1),
            new GenerateStudioImage(1, 1),
            new IndexAgentDocument(1, 1, 1),
            new MaintainKnowledgeHub,
            new MonitorHubSearch,
            new DraftLearnArticle(1, 1),
            new ArchiveActivityLogs,
        ] as $job) {
            $this->assertSame($queue, $job->queue ?? $queue, $job::class);
        }
    }
}
