<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Services\AgentWork\Outcomes\Proposal;
use Illuminate\Support\Arr;

/** Owner-only projection. Evidence stays on the source work and is rechecked on every read. */
final class WeeklyDecision
{
    public static function present(Customer $business, AgentInvestigation $run, array $reports, array $tasks, ?array $priority): ?array
    {
        $team = collect($tasks)->whereNotIn('status', ['outside_connection', 'not_assigned'])->keyBy('role');
        if ($team->isEmpty() || $team->whereIn('status', ['queued', 'running', 'stale'])->isNotEmpty()) {
            return null;
        }

        $history = $run->weekly_decisions ?? [];
        $record = Arr::last($history);
        $final = $record && $record['choice'] !== 'defer';
        // A finished run remains available to read even when it covers only part of the week.
        $complete = array_filter($reports, fn ($report) => ! $report['incomplete']);
        $missing = $team->first(fn ($task) => $task['status'] !== 'completed' || ! isset($complete[$task['role']]));
        $role = $record['role'] ?? $missing['role'] ?? $priority['role'] ?? $team->keys()->first();
        $task = $team->get($role);
        if (! $task || ($record && $record['work_uuid'] !== $task['work_uuid'])) {
            return null;
        }
        $report = $reports[$role] ?? null;
        $kind = $record['kind'] ?? ($missing ? 'repair' : ($priority ? 'plan' : 'monitor'));

        if ($kind === 'plan') {
            $step = collect($report['actions'] ?? [])->firstWhere('key', $record['key'] ?? $priority['key']);
            if (! $step || (! $final && ($step['status'] !== 'proposed' || $missing))) {
                return null;
            }
            $action = Arr::only($step, ['key', 'action', 'confidence', 'evidence', 'status']) + self::readings($step);
        } elseif ($kind === 'repair') {
            $action = [
                'title' => 'Restore missing evidence',
                'action' => 'Check access and setup for '.$task['name'].', then repeat the investigation before changing marketing activity.',
                'evidence' => $task['name'].' has no complete report. Missing data cannot establish zero activity.',
                'confidence' => 'insufficient',
            ];
        } else {
            $action = [
                'title' => 'Repeat the check next week',
                'action' => 'Review open work and collect the next comparable report.',
                'evidence' => 'There are no new recommendations awaiting a decision.',
                'confidence' => 'limited',
            ];
        }

        $timezone = $business->timezone ?: 'UTC';

        return $action + [
            'kind' => $kind, 'role' => $role, 'work_uuid' => $task['work_uuid'],
            'coverage' => count($complete).' of '.$team->count().' assigned reports available.',
            'period' => $report['period'] ?? null,
            'revision' => $report['revision'] ?? null,
            'week' => $run->created_at->copy()->setTimezone($timezone)->startOfWeek()->toDateString(),
            'today' => now($timezone)->toDateString(),
            'previous' => self::previous($business, $run, $complete),
            'record' => $record ? Arr::only($record, ['choice', 'assignee', 'due', 'at']) : null,
            'selection' => $final ? null : hash('sha256', json_encode([$run->uuid, $tasks, $action, $report['revision'] ?? null, count($history)], JSON_THROW_ON_ERROR)),
        ];
    }

    private static function readings(array $step): array
    {
        $result = Arr::only($step, ['title', 'metric', 'baseline', 'current', 'outcome']);
        if (in_array($step['outcome'], ['improved', 'worsened', 'unchanged'], true)) {
            $before = Proposal::number($step['baseline']);
            $after = Proposal::number($step['current']);
            if ($before !== null && $after !== null) {
                $change = round($after - $before, 8);
                $result['change'] = ($change > 0 ? '+' : '').$change.(str_ends_with($step['current'], '%') ? ' percentage points' : '');
            }
        }

        return $result;
    }

    private static function previous(Customer $business, AgentInvestigation $run, array $reports): array
    {
        $prior = AgentInvestigation::forCustomer($business)
            ->where('requested_by', $run->requested_by)
            // A weekly plan rotates between goals. An ad hoc question has no such link.
            ->when(! $run->marketing_plan_id, fn ($query) => $query->where('goal', $run->goal))
            ->where('marketing_plan_id', $run->marketing_plan_id)->where('plan_revision', $run->plan_revision)
            ->where('agent_connection_id', $run->agent_connection_id)
            ->where('id', '<', $run->id)->whereNotNull('weekly_decisions')->latest('id')->first();
        $record = Arr::last($prior->weekly_decisions ?? []);
        if (! $record) {
            return ['reason' => 'No previous decision for this goal.'];
        }
        if ($record['choice'] !== 'accept') {
            return ['reason' => $record['choice'] === 'defer' ? 'Deferred until '.$record['due'].'.' : 'Declined. No change to measure.'];
        }

        $assignment = Arr::only($record, ['assignee', 'due']);
        $role = $record['role'];
        $before = $prior->delegations[$role] ?? [];
        $after = $run->delegations[$role] ?? [];
        if (! isset($reports[$role]) || Arr::only($before, ['agent_uuid', 'version']) !== Arr::only($after, ['agent_uuid', 'version'])) {
            return $assignment + ['reason' => 'No comparable report with the same agent and permissions.'];
        }
        if ($record['kind'] !== 'plan') {
            return $assignment + ['reason' => 'Evidence is now available. This check does not measure a performance change.'];
        }

        // Only the existing outcome evaluator can mark a change as measured.
        $step = collect($reports[$role]['actions'])->firstWhere('key', $record['key']);
        if (! $step || in_array($step['status'], ['proposed', 'dismissed'], true)) {
            return $assignment + ['reason' => 'The earlier recommendation is no longer being tracked.'];
        }
        $result = $assignment + self::readings($step);
        if ($step['status'] === 'approved') {
            $result['reason'] = 'Accepted. Completion has not been recorded.';
        } elseif ($step['outcome'] === 'awaiting_data') {
            $result['reason'] = $step['manual'] ? 'An owner must confirm this result. No reliable baseline or automatic measure is available.'
                : 'Waiting for a comparable reporting period after completion.';
        }

        return $result;
    }
}
