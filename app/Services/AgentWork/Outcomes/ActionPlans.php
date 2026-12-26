<?php

namespace App\Services\AgentWork\Outcomes;

use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentTools;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plan snapshots use the same tenant boundary, retention and row locks as the
 * underlying work. Decisions never mutate a completed report or an action rule.
 */
final readonly class ActionPlans
{
    public function __construct(
        private ActionPlan $plan,
        private AgentCatalogue $catalogue,
        private AgentHires $hires,
        private AgentTools $tools,
    ) {}

    /** Called under the assignment lock immediately before the completed work is saved. */
    public function record(AgentHire $hire, AgentWorkItem $item, array $evidence): void
    {
        if ($item->action === 'publish_tag' || ! isset($evidence['metrics'], $evidence['findings'])) {
            return;
        }

        $last = self::latest($hire);
        if ($last && ($last->period_end > $item->period_end || ($last->period_end === $item->period_end && $last->id > $item->id))) {
            return; // A backfill or late worker must not reset current decisions.
        }

        $previous = $memory = null;
        if ($last && $last->target === $item->target) {
            $memory = self::snapshot($last);
            if (! $last->needs_refresh && (! $last->period_end || $last->period_end < $item->period_start)) {
                $previous = $last->events()->where('event', 'completed')->first()?->evidence;
            }
        }

        $actions = $this->plan->build($hire, $item, $evidence, $previous, $memory['actions'] ?? []);
        if ($actions) {
            $item->record('plan_created', null, ['revision' => 1, 'actions' => $actions]);
        }
    }

    /** The last decision for this specific report, never a later report's state. */
    public static function snapshot(AgentWorkItem $item): ?array
    {
        return $item->events()->where('customer_id', $item->customer_id)
            ->whereIn('event', ['plan_created', 'plan_reviewed'])->latest('id')->first()?->evidence;
    }

    public function current(AgentHire $hire): ?array
    {
        if (! in_array($hire->status, ['active', 'paused'], true) || ! $hire->hasWorkAccess()) {
            return null;
        }
        $item = self::latest($hire);
        $snapshot = $item ? self::snapshot($item) : null;
        if (! $item || ! $snapshot) {
            return null;
        }

        $business = $hire->customer;
        $stale = ! $business instanceof Customer || $this->stale($hire, $item) || ! $this->available($hire, $business);
        $actions = array_map(static fn (array $row) => Arr::except($row, ['latest_reading', 'direction', 'cleared']) + [
            'decisions' => $stale ? [] : ActionPlan::choices($row),
        ], $snapshot['actions']);

        return [
            'work_uuid' => $item->uuid, 'revision' => $snapshot['revision'],
            'checked_at' => $item->getAttribute('finished_at')->toIso8601ZuluString(), 'stale' => $stale, 'actions' => $actions,
        ];
    }

    public function decide(User $owner, Customer $business, AgentWorkItem $request, int $revision, string $key, string $decision): void
    {
        $this->catalogue->requireEnabled($business->id);
        abort_unless($request->customer_id === $business->id && ! $business->is_sandbox && $owner->can('view', $business), 404);
        DB::transaction(function () use ($owner, $business, $request, $revision, $key, $decision) {
            $hire = $this->hires->lockForOwner($owner, $business, $request->agent_hire_id);
            abort_unless(! session()->has('impersonate_user_id') && ! $owner->banned_at
                && $owner->hasVerifiedEmail() && $owner->isOwnerOf($business), 403);

            // Use the same hire → sources → work lock order as period publication.
            $available = $this->available($hire, $business, true);
            $item = $hire->workItems()->lockForUpdate()->findOrFail($request->id);
            $snapshot = self::snapshot($item);
            if (! $snapshot || $snapshot['revision'] !== $revision || self::latest($hire)?->id !== $item->id
                || $this->stale($hire, $item) || ! $hire->hasWorkAccess()
                || ! $available) {
                throw ValidationException::withMessages(['decision' => 'This plan is no longer current. Refresh the workspace before making a decision.']);
            }

            $actions = ActionPlan::decide($snapshot['actions'], $key, $decision);
            $item->record('plan_reviewed', $owner, [
                'revision' => $revision + 1, 'key' => $key, 'decision' => $decision, 'actions' => $actions,
            ]);
        });
    }

    private function available(AgentHire $hire, Customer $business, bool $lock = false): bool
    {
        if (! $this->catalogue->enabledFor($business->id)) {
            return false;
        }
        if ($hire->connected()) {
            $ids = $hire->settings['source_ids'];
            $sources = AgentSource::forCustomer($business)->whereIn('uuid', $ids)->whereNull('revoked_at')
                ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->pluck('id');

            return $sources->count() === count($ids);
        }

        return empty($hire->settings['invited']) || $this->tools->current($hire, $business);
    }

    /** A pause invalidates queued work. Carry only review state across that exact transition. */
    public static function pause(AgentHire $hire): void
    {
        $last = self::latest($hire);
        if ($last && self::snapshot($last)) {
            $last->record('plan_paused', null, ['resume_version' => $hire->scope_version + 1]);
        }
    }

    private static function latest(AgentHire $hire): ?AgentWorkItem
    {
        $item = $hire->workItems()->forCustomer($hire->customer_id)->where('scope_version', '<=', $hire->scope_version)
            ->where('status', 'completed')->where('action', '!=', 'publish_tag')
            ->orderByDesc('scope_version')->orderByDesc('period_end')->latest('id')->first();
        if ($item && $item->scope_version !== $hire->scope_version
            && ! $item->events()->where('event', 'plan_paused')->where('evidence->resume_version', $hire->scope_version)->exists()) {
            return null;
        }

        return $item;
    }

    private function stale(AgentHire $hire, AgentWorkItem $item): bool
    {
        return $hire->status !== 'active' || $hire->scope_version !== $item->scope_version || $item->needs_refresh || ($item->revision && ! $item->is_current)
            || $hire->workItems()->where('scope_version', $hire->scope_version)
                ->where('status', 'failed')->where('action', '!=', 'publish_tag')->where('id', '>', $item->id)
                ->when($item->period_end, fn ($query) => $query->where('period_end', '>=', $item->period_end))->exists();
    }
}
