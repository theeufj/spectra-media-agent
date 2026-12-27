<?php

namespace App\Services\AgentWork\Marketing;

use App\Jobs\RunAgentFollowUp;
use App\Models\AgentInvestigation;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\MarketingPlan;
use App\Models\User;
use App\Services\AgentWork\Outcomes\ActionPlans;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** One decision per investigation, under the same locks as the weekly plan and its team. */
final readonly class PlanFollowUps
{
    public function __construct(
        private MarketingManager $manager,
        private FollowUpTasks $tasks,
        private PlanPermissions $permissions,
    ) {}

    public function process(User $owner, Customer $business, MarketingPlan $plan, AgentInvestigation $run, array $selected): void
    {
        $rules = $plan->settings['automation'] ?? [];
        if (! DB::transactionLevel() || $run->automation_status !== 'waiting' || $plan->status !== 'active'
            || $run->customer_id !== $business->id || $plan->customer_id !== $business->id || $plan->user_id !== $owner->id
            || $run->requested_by !== $owner->id || $run->agent_connection_id || ! $run->planned_for || $run->share_with_ai
            || $run->marketing_plan_id !== $plan->id || $run->plan_revision !== $plan->revision || empty($rules['actions'])) {
            return;
        }
        if ($run->created_at->lte(now()->subDay())) {
            $run->update(['automation_status' => 'expired']);

            return;
        }
        // Rank the finished reports together. A manual approval must not hold up the rest of the team.
        $brief = $this->manager->planBrief($business, $run, $selected);
        if (! $brief || $brief['status'] === 'running') {
            return;
        }
        $assigned = [];
        $reasons = [];
        $review = 0;
        foreach ($brief['priorities'] as $row) {
            $offer = $row['follow_up'] ?? null;
            if (! $offer) {
                $review += (int) ($row['status'] === 'proposed');

                continue;
            }
            if (! isset($offer['selection'])) {
                continue; // Already claimed, including a manual selection made before this tick.
            }
            $role = $row['role'];
            $key = $offer['step'];
            $reason = $role.':'.$key;
            ['hire' => $hire, 'work' => $work] = $selected[$role];
            if (! $this->permissions->allows($rules, $hire, $work, $key)) {
                $reasons[$reason] = 'This task needs your approval.';
            } elseif (count($assigned) >= $rules['max_follow_ups']) {
                $reasons[$reason] = 'The automatic task limit for this investigation was reached.';
            } else {
                $item = $hire->workItems()->forCustomer($business)->where('uuid', $run->delegations[$role]['work_uuid'])
                    ->lockForUpdate()->first();
                $snapshot = $item ? ActionPlans::snapshot($item) : null;
                if (! $item || ! $snapshot || ! self::observed($item, $snapshot, $key)
                    || ! $this->tasks->source($hire, $item)
                    || $this->tasks->selection($run, $item, $snapshot['revision'], $key, $offer['description']) !== $offer['selection']) {
                    $reasons[$reason] = 'The latest evidence or decision needs review.';
                } else {
                    // Commission only the described check. The underlying proposal has its own
                    // owner decision, and must never be marked approved or implemented here.
                    $assigned[] = $this->tasks->assign($owner, $run, $item, $snapshot['revision'], $key,
                        $offer['selection'], $offer['description'], automatic: true);
                }
            }
        }
        $run->update(['automation_status' => 'processed', 'automation_results' => [
            'assigned' => count($assigned), 'review' => $review + count($reasons), 'reasons' => $reasons,
        ]]);
        foreach ($assigned as $task) {
            RunAgentFollowUp::dispatch($business->id, $task->id)->afterCommit();
        }
        Log::info('Marketing plan follow-ups selected', ['investigation' => $run->uuid, 'revision' => $plan->revision,
            'assigned' => count($assigned), 'review' => $review + count($reasons)]);
    }

    /** A previous commitment carried forward into this report is not a fresh observation. */
    public static function observed(AgentWorkItem $item, array $snapshot, string $step): bool
    {
        $row = collect($snapshot['actions'])->firstWhere('key', $step);

        return $row && in_array($row['status'], ['proposed', 'approved'], true)
            && $item->getAttribute('finished_at')?->gt(now()->subDay())
            && ($row['last_seen'] ?? null) === $item->getAttribute('finished_at')->toIso8601ZuluString();
    }
}
