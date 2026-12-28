<?php

namespace App\Services\AgentWork\Marketing;

use App\Models\AgentFollowUp;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\User;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Support\Str;

/** Only code-defined actions can be delegated. Report prose and model output are never instructions. */
final readonly class FollowUpTasks
{
    public function __construct(private AgentReader $reader, private ActionPlans $plans, private BusinessKnowledge $knowledge) {}

    /** @return class-string<PageFollowUp|CreativeFollowUp|PerformanceFollowUp|TeamFollowUp>|null */
    private function specialist(string $role): ?string
    {
        return match ($role) {
            'tag_manager', 'seo_auditor', 'competitor_analyst' => PageFollowUp::class,
            'ad_creative_producer' => CreativeFollowUp::class,
            'crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager' => TeamFollowUp::class,
            'conversion_manager', 'reporting_analyst', 'paid_media_manager' => PerformanceFollowUp::class,
            default => null,
        };
    }

    public function describe(string $role, string $key): ?string
    {
        $class = $this->specialist($role);

        return $class ? $class::describe($role, $key) : null;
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
                ...($run->marketing_plan_id ? ['automatic' => $existing->automatic] : []),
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
            ...($run->marketing_plan_id ? [
                'step' => $step['key'], 'reason' => $run->automation_results['reasons'][$role.':'.$step['key']] ?? null,
            ] : []),
            'description' => $description, 'status' => 'awaiting_approval',
            'selection' => $this->selection($run, $item, $revision, $step['key'], $description),
        ] : null;
    }

    public function source(AgentHire $hire, AgentWorkItem $item): ?array
    {
        $plan = $this->plans->current($hire);
        if (! $plan || $plan['stale'] || $plan['work_uuid'] !== $item->uuid) {
            return null;
        }
        $report = $item->events()->forCustomer($hire->customer_id)->where('event', 'completed')->first()?->evidence;

        return $report && $this->knowledge->current($hire, $report['knowledge_sources'] ?? []) ? $report : null;
    }

    /** Both approval paths share the unique source/step constraint and the same specialist worker. */
    public function assign(User $owner, AgentInvestigation $run, AgentWorkItem $item, int $revision,
        string $key, string $id, string $description, bool $automatic): AgentFollowUp
    {
        $task = AgentFollowUp::create([
            'customer_id' => $run->customer_id, 'agent_investigation_id' => $run->id,
            'agent_work_item_id' => $item->id, 'approved_by' => $owner->id, 'step' => $key,
            'selection' => $id, 'description' => $description, 'plan_revision' => $revision,
            'status' => 'queued', 'automatic' => $automatic,
        ]);
        $item->record($automatic ? 'follow_up_automatic' : 'follow_up_approved', $automatic ? null : $owner, [
            'task' => $task->uuid, 'step' => $key, 'investigation' => $run->uuid,
            'plan_revision' => $run->plan_revision,
        ]);

        return $task;
    }

    public function perform(AgentHire $hire, AgentWorkItem $item, string $key, array $report, array $automation = []): array
    {
        $class = $this->specialist($hire->role);
        if (! $class || ! $class::describe($hire->role, $key)) {
            throw new \LogicException('No matching follow-up.');
        }
        $specialist = app($class);
        $public = ReportKnowledge::publicReport($report);
        $result = $specialist instanceof PerformanceFollowUp
            ? $specialist->run($hire, $item, $key, $public)
            : $specialist->run($hire, $item, $key, $public, $automation);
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
