<?php

namespace App\Services\AgentWork\Mcp;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Read projections for already authorised assignments. Never serialise a workspace model to a connector. */
final readonly class AgentReader
{
    private const WORK_FIELDS = [
        'id', 'uuid', 'action', 'status', 'trigger', 'created_at', 'finished_at', 'request_key',
        'period_start', 'period_end', 'revision', 'is_current', 'needs_refresh',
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

        return [
            'agent' => $this->identity($hire),
            'items' => $items->map($this->metadata(...))->all(),
            'next_before' => $more ? $items->last()->uuid : null,
        ];
    }

    public function report(AgentHire $hire, ?string $workUuid = null): array
    {
        // The historical publish_tag action records a change plan. Only expose the
        // role's report types, even when a newer non-report action has completed.
        $query = $hire->workItems()->forCustomer($hire->customer_id)
            ->whereIn('action', $this->catalogue->role($hire->role)->actions())
            ->where('status', 'completed')
            ->select(self::WORK_FIELDS)
            ->withWhereHas('events', fn ($q) => $q->where('customer_id', $hire->customer_id)
                ->where('event', 'completed')->whereNotNull('evidence'));

        $item = $workUuid === null
            ? $query->latest('id')->first()
            : $query->where('uuid', $this->workUuid($workUuid))->firstOrFail();
        $evidence = $item?->events->first()?->evidence;

        return [
            'agent' => $this->identity($hire),
            'work' => $item ? $this->metadata($item) : null,
            'report' => $evidence ? $this->evidence(ReportKnowledge::publicReport($evidence)) : null,
        ];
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

    private function metadata(AgentWorkItem $item): array
    {
        return [
            'work_uuid' => $item->uuid, 'action' => $item->action, 'status' => $item->status,
            'trigger' => $item->trigger, 'requested_at' => $item->created_at?->toIso8601ZuluString(),
            'finished_at' => $item->getAttribute('finished_at')?->toIso8601ZuluString(),
            'period' => $item->periodLabel(), 'revision' => $item->revision,
            'outdated' => $item->revision && (! $item->is_current || $item->needs_refresh),
            'replaced' => $item->status === 'awaiting_approval' && str_starts_with($item->request_key, 'replace:'),
        ];
    }

    private function evidence(array $report): array
    {
        $metrics = $findings = [];
        foreach (is_array($report['metrics'] ?? null) ? $report['metrics'] : [] as $row) {
            if (is_array($row) && is_string($row['label'] ?? null) && is_scalar($row['value'] ?? null)) {
                $metrics[] = ['label' => $this->text($row['label']), 'value' => $this->text($row['value'])];
            }
        }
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

    private function text(mixed $value): string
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
