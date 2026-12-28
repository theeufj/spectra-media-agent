<?php

namespace App\Services\AgentWork\Mcp;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Read projections for already authorised assignments. Never serialise a workspace model to a connector. */
final readonly class AgentReader
{
    private const WORK_FIELDS = [
        'id', 'customer_id', 'scope_version', 'uuid', 'action', 'status', 'trigger', 'created_at', 'finished_at', 'request_key',
        'period_start', 'period_end', 'revision', 'is_current', 'needs_refresh', 'input_coverage',
    ];

    public function __construct(private AgentCatalogue $catalogue) {}

    /** @param Collection<string, AgentHire> $hires */
    public function agents(Collection $hires): array
    {
        return ['agents' => $hires->map($this->identity(...))->values()->all()];
    }

    public function capabilities(AgentHire $hire): array
    {
        $option = collect($this->catalogue->options())->firstWhere('key', $hire->role);
        if (! $option) {
            throw (new ModelNotFoundException)->setModel(AgentHire::class);
        }

        return [
            'agent' => $this->identity($hire),
            'description' => $option['description'],
            'report_types' => $option['actions'],
            'read_only' => true,
        ];
    }

    public function history(AgentHire $hire, ?string $before = null, int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $query = $hire->workItems()->forCustomer($hire->customer_id);
        if ($before !== null) {
            // A UUID belonging to another hire must not be usable as a cursor.
            $cursor = (clone $query)->where('uuid', $this->workUuid($before))->firstOrFail(['id']);
            $query->where('id', '<', $cursor->id);
        }

        $items = $query->latest('id')->limit($limit + 1)->get(self::WORK_FIELDS);
        $more = $items->count() > $limit;
        $items = $items->take($limit);
        $actions = $this->catalogue->role($hire->role)->actions();
        // A failure may be on a newer page. Look it up once, outside the cursor.
        $failure = $items->isEmpty() ? null : $this->latestFailure($hire, $actions, $items->last()->id);

        return [
            'agent' => $this->identity($hire),
            'items' => $items->map(fn (AgentWorkItem $item) => $this->metadata(
                $item, in_array($item->action, $actions, true) ? $failure : null
            ))->all(),
            'next_before' => $more ? $items->last()->uuid : null,
        ];
    }

    public function report(AgentHire $hire, ?string $workUuid = null): array
    {
        // The historical publish_tag action records a change plan. Only expose the
        // role's report types, even when a newer non-report action has completed.
        $actions = $this->catalogue->role($hire->role)->actions();
        $query = $hire->workItems()->forCustomer($hire->customer_id)
            ->whereIn('action', $actions)
            ->where('status', 'completed')
            ->select(self::WORK_FIELDS)
            ->withWhereHas('events', fn ($q) => $q->where('customer_id', $hire->customer_id)
                ->where('event', 'completed')->whereNotNull('evidence'));

        $item = $workUuid === null
            ? $query->latest('id')->first()
            : $query->where('uuid', $this->workUuid($workUuid))->firstOrFail();
        $evidence = $item?->events->first()?->evidence;
        $report = $evidence ? $this->evidence(ReportKnowledge::publicReport($evidence)) : null;
        if ($item && $report && ($snapshot = ActionPlans::snapshot($item))) {
            // A historical lookup is a snapshot, never the current plan from another work ID.
            $assignment = AgentHire::forCustomer($hire->customer_id)->where('scope_version', $item->scope_version)->find($hire->id);
            if ($assignment) {
                $current = app(ActionPlans::class)->current($assignment);
                $report['next_steps_current'] = $current && $current['work_uuid'] === $item->uuid && ! $current['stale'];
                $report['next_steps'] = array_map($this->step(...), $snapshot['actions']);
            }
        }

        $failure = $this->latestFailure($hire, $actions, $item->id ?? 0);
        $warnings = $failure ? WebsiteCheck::flags($failure) : [];

        return [
            'agent' => $this->identity($hire),
            'work' => $item ? $this->metadata($item, $failure) : null,
            'report' => $report,
            ...($warnings ? ['failed_run' => [
                'work_uuid' => $failure->uuid, 'finished_at' => $failure->getAttribute('finished_at')?->toIso8601ZuluString(),
            ] + $warnings] : []),
        ];
    }

    /** Review history, identities and approval controls stay in the workspace. */
    public function step(array $row): array
    {
        $fields = ['title', 'evidence', 'action', 'impact', 'confidence', 'effort', 'status', 'last_seen',
            'due_at', 'metric', 'baseline', 'current', 'outcome'];
        $result = ['focused' => (bool) $row['focused'], 'manual' => (bool) $row['manual'], 'priority' => (int) $row['priority'], 'observations' => (int) $row['observations']];
        foreach ($fields as $field) {
            if (isset($row[$field])) {
                $result[$field] = $this->text($row[$field]);
            }
        }

        return $result;
    }

    private function latestFailure(AgentHire $hire, array $actions, int $after): ?AgentWorkItem
    {
        // Use the same request order as reports and history. A retry in progress
        // cannot make an older report fresh, even if the retry finishes out of order.
        return $hire->workItems()->forCustomer($hire->customer_id)
            ->whereIn('action', $actions)->where('status', 'failed')->where('id', '>', $after)
            ->latest('id')->first(['id', 'uuid', 'finished_at', 'input_coverage']);
    }

    private function workUuid(string $uuid): string
    {
        if (! Str::isUuid($uuid)) {
            throw (new ModelNotFoundException)->setModel(AgentWorkItem::class);
        }

        return $uuid;
    }

    private function identity(AgentHire $hire): array
    {
        return [
            'agent_uuid' => $hire->uuid, 'role' => $hire->role,
            'name' => $this->catalogue->name($hire->role), 'status' => $hire->status,
        ];
    }

    private function metadata(AgentWorkItem $item, ?AgentWorkItem $failure): array
    {
        $newerFailure = $item->status === 'completed' && $failure && $failure->id > $item->id;

        return [
            'work_uuid' => $item->uuid, 'action' => $item->action, 'status' => $item->status,
            ...WebsiteCheck::flags($item),
            'trigger' => $item->trigger, 'requested_at' => $item->created_at?->toIso8601ZuluString(),
            'finished_at' => $item->getAttribute('finished_at')?->toIso8601ZuluString(),
            'period' => $item->periodLabel(), 'revision' => $item->revision,
            'outdated' => $newerFailure || $item->needs_refresh || ($item->revision && ! $item->is_current),
            ...($newerFailure ? [
                'outdated_reason' => 'newer_run_failed',
                'failed_work_uuid' => $failure->uuid,
                'failed_at' => $failure->getAttribute('finished_at')?->toIso8601ZuluString(),
            ] : []),
            'replaced' => $item->status === 'awaiting_approval' && str_starts_with($item->request_key, 'replace:'),
        ];
    }

    public function metrics(array $rows): array
    {
        $metrics = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row['label'] ?? null) && is_scalar($row['value'] ?? null)) {
                $metrics[] = ['label' => $this->text($row['label']), 'value' => $this->text($row['value'])];
            }
        }

        return $metrics;
    }

    private function evidence(array $report): array
    {
        $metrics = $this->metrics(is_array($report['metrics'] ?? null) ? $report['metrics'] : []);
        $findings = [];
        foreach (is_array($report['findings'] ?? null) ? $report['findings'] : [] as $row) {
            if (! is_array($row) || ! is_string($row['title'] ?? null)) {
                continue;
            }
            // ToolReport includes the private resource name and provider error on partial reads.
            if (str_starts_with($row['title'], 'Could not read ')) {
                $findings[] = ['title' => 'A connected tool was unavailable', 'severity' => 'warning',
                    'detail' => 'Some data is missing.', 'recommendation' => 'Review tool access in SiteToSpend.'];

                continue;
            }
            $findings[] = [
                'title' => $this->text($row['title']), 'severity' => $this->text($row['severity'] ?? ''),
                'detail' => $this->text($row['detail'] ?? ''), 'recommendation' => $this->text($row['recommendation'] ?? ''),
            ];
        }

        return [
            'title' => $this->text($report['title'] ?? ''), 'summary' => $this->text($report['summary'] ?? ''),
            'metrics' => $metrics, 'findings' => $findings,
        ];
    }

    public function text(mixed $value): string
    {
        // A finding can quote a full monitored URL (including query credentials)
        // or a tag identifier, even when no raw settings are returned.
        return is_scalar($value) ? (string) preg_replace(
            [
                '~(?:https?:)?//\S+~i',
                '~(?:[a-z0-9.-]+\.[a-z]{2,}|/)[^\s?]*[?#]\S+~i',
                '~\b(?:GTM|GT|AW|G)-[A-Z0-9]{3,36}\b~i',
                '~\bIssue [a-f0-9]{12} · ~i',
            ],
            ['[URL]', '[URL]', '[tag]', ''], (string) $value
        ) : '';
    }
}
