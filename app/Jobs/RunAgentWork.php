<?php

namespace App\Jobs;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Pages\SiteMonitor;
use App\Services\AgentWork\Pages\TagChange;
use App\Services\AgentWork\RunnableAgent;
use App\Services\AgentWork\ToolReport;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class RunAgentWork implements ShouldQueue
{
    use Queueable;

    public int $timeout = 80;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public int $customerId, public int $hireId, public int $itemId) {}

    public static function enqueue(AgentWorkItem $item): void
    {
        if ($item->status === 'queued') {
            self::dispatch($item->customer_id, $item->agent_hire_id, $item->id)->afterCommit();
        }
    }

    public function handle(AgentWork $work, AgentCatalogue $catalogue): void
    {
        $item = $work->claim($this->customerId, $this->hireId, $this->itemId);
        if (! $item) {
            return;
        }
        try {
            $hire = AgentHire::forCustomer($this->customerId)->where('scope_version', $item->scope_version)->find($this->hireId);
            if (! $hire) {
                return;
            }
            if ($item->action === 'publish_tag') {
                app(TagChange::class)->execute($hire, $item, $work);

                return;
            }
            if ($hire->monitored()) {
                app(SiteMonitor::class)->advance($hire, $item, $work);

                return;
            }
            $agent = $catalogue->role($hire->role);
            if (! $agent instanceof RunnableAgent) {
                throw new WorkUnavailable('unavailable', 'This role cannot run yet.');
            }
            $report = ! empty($hire->settings['invited'])
                ? app(ToolReport::class)->run($agent, $hire, $item)
                : $agent->run($hire, $item);
            $work->complete($item, static function (AgentWorkItem $current) use ($hire, $report, $item) {
                $current->setAttribute('input_coverage', $item->getAttribute('input_coverage'));
                if (! empty($report['knowledge_sources']) && ! app(BusinessKnowledge::class)->current($hire, $report['knowledge_sources'])) {
                    throw new WorkUnavailable('knowledge_changed', 'A source changed during this run. Review your business knowledge and retry.');
                }

                return $report;
            });
        } catch (WorkUnavailable $e) {
            $work->fail($item, new AgentIssue($e->issueCode, $e->getMessage()), $e->temporaryRead);
        } catch (Throwable $e) {
            $work->fail($item, $item->action === 'publish_tag'
                ? new AgentIssue('gtm_unverified', 'The outcome of this change is unknown. Review the live container before any further action.')
                : new AgentIssue('run_failed', 'The report could not be completed. Our team can retry this check.'));
            throw $e;
        }
    }
}
