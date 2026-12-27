<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Mcp\AgentReader;
use Illuminate\Support\Str;

/** Only code-defined actions can be delegated. Report prose and model output are never instructions. */
final readonly class FollowUpTasks
{
    public function __construct(private AgentReader $reader) {}

    private function specialist(string $role): PageFollowUp|CreativeFollowUp|PerformanceFollowUp|null
    {
        return match ($role) {
            'tag_manager', 'seo_auditor', 'competitor_analyst' => app(PageFollowUp::class),
            'ad_creative_producer' => app(CreativeFollowUp::class),
            'conversion_manager', 'reporting_analyst', 'paid_media_manager' => app(PerformanceFollowUp::class),
            default => null,
        };
    }

    public function describe(string $role, string $key): ?string
    {
        return $this->specialist($role)?->describe($role, $key);
    }

    /** A selection identifies exactly the preview the owner saw. It grants no access. */
    public function selection(AgentInvestigation $run, AgentWorkItem $item, int $revision, string $key, string $description): string
    {
        return hash('sha256', json_encode([$run->uuid, $item->uuid, $revision, $key, $description], JSON_THROW_ON_ERROR));
    }

    public function offer(AgentInvestigation $run, AgentWorkItem $item, string $role, array $step, int $revision, ?AgentFollowUp $existing): ?array
    {
        $description = $this->describe($role, $step['key']);
        if (! $description) {
            return null;
        }
        if ($existing) {
            if ($existing->agent_investigation_id !== $run->id) {
                return null; // A reused work item does not expose another question's results.
            }
            $expired = in_array($existing->status, ['queued', 'running'], true) && $existing->created_at->lt(now()->subMinutes(15));

            return [
                'description' => $existing->description, 'task_uuid' => $existing->uuid,
                'status' => $expired ? 'expired' : $existing->status,
                'finished_at' => $existing->finished_at?->toIso8601ZuluString(),
                'result' => $existing->result,
                ...($existing->relationLoaded('linkedActions') ? ['live_actions' => $existing->getRelation('linkedActions')
                    ->where('requested_by', $run->requested_by)->take(10)->map(fn ($row) => [
                        'channel' => $row->channel, 'status' => $row->status,
                        'finished_at' => $row->finished_at?->toIso8601ZuluString(),
                    ])->values()->all()] : []),
            ];
        }

        return in_array($step['status'], ['proposed', 'approved'], true) ? [
            'description' => $description, 'status' => 'awaiting_approval',
            'selection' => $this->selection($run, $item, $revision, $step['key'], $description),
        ] : null;
    }

    public function perform(AgentHire $hire, AgentWorkItem $item, string $key, array $report): array
    {
        $specialist = $this->specialist($hire->role);
        if (! $specialist?->describe($hire->role, $key)) {
            throw new \LogicException('No matching follow-up.');
        }
        $result = $specialist->run($hire, $item, $key, ReportKnowledge::publicReport($report));
        if (! in_array($result['status'], ['completed', 'needs_input'], true)) {
            throw new \LogicException('Invalid specialist result.');
        }

        // Use the same public projection as agent reports, even for owner-only drafts.
        $text = fn (string $line) => Str::limit($this->reader->text($line), 600);

        return [$result['status'], [
            'summary' => $text($result['summary']),
            'evidence' => array_values(array_map($text, array_slice($result['evidence'], 0, 16))),
            'next_step' => $text($result['next_step']),
        ]];
    }
}
