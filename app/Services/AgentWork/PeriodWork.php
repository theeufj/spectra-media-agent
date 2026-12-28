<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\User;
use App\Services\Agents\AgentIssue;

/** Every transition runs inside AgentWork's transaction with the hire locked. */
final readonly class PeriodWork
{
    public function __construct(private ConnectedInputs $inputs) {}

    public function request(AgentHire $hire, WorkPeriod $period, string $action, string $target, string $mode, string $key, ?User $actor, bool $retryReport = false): ?AgentWorkItem
    {
        $existing = $hire->workItems()->where('period_end', $period->end)->where('period_start', $period->start);
        $open = (clone $existing)->whereIn('status', AgentWorkItem::OPEN_STATUSES)->where('deadline_at', '>', now())->first();
        if ($open) {
            return $actor ? $open : null;
        }
        $manifest = $this->inputs->versions($hire, $period);
        $published = $existing->where('is_current', true)->first();
        // Support may explicitly replace a report that closed with missing evidence.
        // Open work, source locks and approval checks still apply to that replacement.
        if (! $retryReport && $published && $published->scope_version === $hire->scope_version && is_array($manifest) && $published->source_versions == $manifest) {
            if ($published->needs_refresh) {
                $published->needs_refresh = false;
                $published->save();
            }

            return $actor ? $published : null;
        }

        $item = $hire->workItems()->make($period->attributes() + [
            'customer_id' => $hire->customer_id, 'scope_version' => $hire->scope_version,
            'trigger' => $actor ? 'manual' : 'scheduled', 'request_key' => $key,
            'action' => $action, 'target' => $target, 'deadline_at' => now()->addWeek(),
        ]);
        $this->prepare($item, $manifest, $mode);
        $item->record('requested', $actor, ['mode' => $mode, 'period' => $item->periodLabel()]);
        $item->record($item->failure ? $item->status : 'collected', null, $item->failure ?? []);

        return $item;
    }

    private function prepare(AgentWorkItem $item, array|AgentIssue $manifest, string $mode): void
    {
        if ($manifest instanceof AgentIssue) {
            $item->failure = $manifest->toArray();
            $item->status = $manifest->code === 'missing_days' ? 'waiting_for_data' : 'failed';
            if ($item->status === 'failed') {
                $item->finished_at = now();
            }
        } else {
            $item->source_versions = $manifest;
            $item->failure = null;
            $item->status = $mode === 'approval' ? 'awaiting_approval' : 'queued';
        }
        $item->save();
    }

    public function retry(AgentHire $hire, AgentWorkItem $item, string $mode): ?AgentWorkItem
    {
        $period = WorkPeriod::closed($hire, $item->period_end);
        if ($item->status === 'waiting_for_data') {
            $this->prepare($item, $this->inputs->versions($hire, $period), $mode);
            if ($item->status !== 'waiting_for_data') {
                $item->record($item->failure ? 'failed' : 'collected', null, $item->failure ?? []);
            }

            return $item;
        }

        // A rejected, expired or failed correction must not keep asking for
        // authorisation. An operator can explicitly request another attempt.
        if (! $item->is_current || ! $item->needs_refresh || $hire->recurrence === 'manual'
            || $hire->workItems()->where('id', '>', $item->id)->where('period_start', $item->period_start)
                ->where('period_end', $item->period_end)->exists()) {
            return null;
        }

        return $this->request($hire, $period, $item->action, $item->target, $mode, 'correct:'.$item->id, null);
    }

    /**
     * A source changed during review or execution. Retire the old UUID so an
     * earlier approval link cannot authorise the new figures. The dispatcher
     * picks up any replacement queued here, even if the worker dies.
     */
    public function unchanged(AgentHire $hire, AgentWorkItem $item, string $mode): bool
    {
        $period = WorkPeriod::closed($hire, $item->period_end);
        $latest = $this->inputs->versions($hire, $period);
        if (is_array($latest) && $latest == $item->source_versions) {
            return true;
        }

        $item->status = 'cancelled';
        $item->finished_at = now();
        $item->save();
        $item->record('cancelled', null, ['reason' => 'sources_changed']);
        $this->request($hire, $period, $item->action, $item->target, $mode, 'replace:'.$item->id, null);

        return false;
    }

    public function publish(AgentHire $hire, AgentWorkItem $item, array $report): array
    {
        $previous = $hire->workItems()->where('is_current', true)->where('period_start', $item->period_start)
            ->where('period_end', $item->period_end)->lockForUpdate()->first();
        $item->revision = ($previous->revision ?? 0) + 1;
        $item->is_current = true;
        if ($previous) {
            $previous->is_current = $previous->needs_refresh = false;
            $previous->save();
            $previous->record('superseded', null, ['revision' => $item->revision]);
            $before = $previous->events()->where('event', 'completed')->first()?->evidence['metrics'] ?? [];
            $values = array_column($before, 'value', 'label');
            $changes = [];
            foreach ($report['metrics'] as $metric) {
                $old = $values[$metric['label']] ?? null;
                if ($old !== null && $old !== $metric['value']) {
                    $changes[] = $metric['label'].' moved from '.$old.' to '.$metric['value'].'.';
                }
            }
            array_unshift($report['findings'], [
                'severity' => 'info', 'title' => 'Replaces version '.$previous->revision,
                'detail' => $changes ? implode(' ', $changes) : 'The inputs changed. The headline figures are unchanged.',
                'recommendation' => 'Use this version for the period and replace any saved copies.',
            ]);
        }
        $item->record('verified', null, ['revision' => $item->revision]);

        return $report;
    }
}
