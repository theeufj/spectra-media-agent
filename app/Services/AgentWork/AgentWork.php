<?php

namespace App\Services\AgentWork;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentInvestigation;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Outcomes\ActionPlan;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\Pages\MonitorSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AgentWork
{
    public function __construct(
        private readonly AgentHires $hires,
        private readonly AgentCatalogue $catalogue,
        private readonly PeriodWork $periods,
        private readonly ActionPlans $plans,
    ) {}

    public function request(User $owner, Customer $business, AgentHire $snapshot, string $action, string $key, ?string $periodEnd = null, bool $retryReport = false): AgentWorkItem
    {
        $this->catalogue->requireEnabled($business->id);

        return DB::transaction(function () use ($owner, $business, $snapshot, $action, $key, $periodEnd, $retryReport) {
            $hire = $this->hires->lockForOwner($owner, $business, $snapshot->id);
            abort_if($hire->operator_managed && ! $owner->isFullAdmin(), 403);
            Validator::make(['key' => $key, 'period_end' => $periodEnd], [
                'key' => ['required', 'string', 'max:120'],
                'period_end' => $hire->connected() ? ['nullable', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'] : ['prohibited'],
            ])->validate();
            if ($hire->status !== 'active') {
                throw ValidationException::withMessages(['action' => 'This agent is not ready to run.']);
            }
            $target = $this->catalogue->role($hire->role)->target($hire->settings);
            $mode = $this->mode($hire, $snapshot->scope_version, $action, $target);
            if ($mode === 'blocked' || $action === 'publish_tag') {
                throw ValidationException::withMessages(['action' => 'This action is not allowed for the current hire.']);
            }

            $existing = $hire->workItems()->where('trigger', 'manual')->where('request_key', $key)->first();
            if ($existing) {
                if ($existing->action !== $action || $existing->scope_version !== $hire->scope_version || $existing->target !== $target
                    || ($periodEnd !== null && $existing->period_end !== $periodEnd)) {
                    throw ValidationException::withMessages(['key' => 'This request key belongs to different work.']);
                }

                return $existing;
            }

            if ($hire->connected()) {
                return $this->periods->request($hire, WorkPeriod::closed($hire, $periodEnd), $action, $target, $mode, $key, $owner, $retryReport && $owner->isFullAdmin())
                    ?? throw new \LogicException('Manual work must have a request.');
            }
            if ($hire->operator_managed && $this->busy($hire)) {
                throw ValidationException::withMessages(['action' => 'Wait for the current request to finish first.']);
            }

            return $this->createItem($hire, $action, $target, $mode, $key, $owner);
        });
    }

    public function startInvitation(AgentHire $hire, string $action, User $owner): void
    {
        $target = $this->catalogue->role($hire->role)->target($hire->settings);
        if (empty($hire->settings['invited']) || $this->mode($hire, $hire->scope_version, $action, $target) !== 'automatic') {
            return;
        }
        $item = $this->createItem($hire, $action, $target, 'automatic', 'access:'.$hire->scope_version, $owner);
        RunAgentWork::enqueue($item);
    }

    /** Called under the business and assignment locks, after rechecking the owner's grant. */
    public function refreshInvitation(AgentHire $hire, User $owner): bool
    {
        if (empty($hire->settings['invited']) || ! $hire->operator_managed || $hire->status !== 'active' || $this->busy($hire)) {
            return false;
        }
        $role = $this->catalogue->role($hire->role);
        $action = $role->actions()[0];
        $target = $role->target($hire->settings);
        if ($action === 'publish_tag' || $this->mode($hire, $hire->scope_version, $action, $target) !== 'automatic') {
            return false;
        }
        $item = $this->createItem($hire, $action, $target, 'automatic', 'refresh:'.\Illuminate\Support\Str::uuid(), $owner);
        RunAgentWork::enqueue($item);

        return true;
    }

    /** Only the existing primary read or draft is eligible. Never delegate a publication. */
    public function investigationAction(AgentHire $hire): ?array
    {
        if (! $hire->operator_managed || $hire->status !== 'active' || empty($hire->settings['invited'])
            || empty($hire->settings['url']) || ($hire->role === 'competitor_analyst' && empty($hire->settings['competitor_url']))) {
            return null;
        }
        $role = $this->catalogue->role($hire->role);
        $action = $role->actions()[0];
        $target = $role->target($hire->settings);
        $mode = $this->mode($hire, $hire->scope_version, $action, $target, checkClients: true);

        return $action === 'publish_tag' || $mode === 'blocked' ? null : compact('action', 'target', 'mode');
    }

    /**
     * Called under the business and assignment locks. Pending work and a recent
     * matching check can serve several questions without repeating provider calls.
     *
     * @return array{AgentWorkItem, bool}|null
     */
    public function delegate(User $owner, Customer $business, AgentHire $hire, string $investigation, bool $scheduled = false): ?array
    {
        app(AgentTools::class)->requireOwner($owner, $business);
        abort_unless($business->id === $hire->customer_id && DB::transactionLevel() > 0, 404);
        $work = $this->investigationAction($hire);
        if (! $work) {
            return null;
        }

        $last = $this->latestMatching($hire, $work['action'], $work['target']);
        if ($last && in_array($last->status, AgentWorkItem::OPEN_STATUSES, true) && $last->deadline_at->isFuture()) {
            return [$last, true];
        }
        if ($last && $this->reusable($last, $hire, $scheduled && $work['mode'] === 'automatic')) {
            return [$last, true];
        }
        if ($this->busy($hire)) {
            return null;
        }
        $item = $this->createItem($hire, $work['action'], $work['target'], $work['mode'], ($scheduled ? 'plan:' : 'manager:').$investigation, $scheduled ? null : $owner);
        RunAgentWork::enqueue($item);

        return [$item, false];
    }

    private function latestMatching(AgentHire $hire, string $action, string $target): ?AgentWorkItem
    {
        return $hire->workItems()->forCustomer($hire->customer_id)->where('scope_version', $hire->scope_version)
            ->where('action', $action)->where('target', $target)->latest('id')->lockForUpdate()->first();
    }

    private function reusable(AgentWorkItem $last, AgentHire $hire, bool $sameDay): bool
    {
        if ($last->status !== 'completed' || $last->needs_refresh || ($last->revision && ! $last->is_current)) {
            return false;
        }
        $finished = $last->getAttribute('finished_at');
        $sameSchedule = $sameDay && $last->trigger === 'scheduled' && $finished?->gte(now($hire->timezone)->startOfDay());
        if (! $sameSchedule && ! $finished?->gt(now()->subMinutes(5))) {
            return false;
        }
        // Reuse is local only. Require a checked report whose result still matches
        // the current connection. A new or previously excluded property needs a fresh run.
        $ids = array_intersect_key($hire->settings['tool_ids'] ?? [], ['ga4' => true, 'search_console' => true]);
        if ($ids) {
            $business = $hire->customer;
            if (! $business instanceof Customer) {
                return false;
            }
            $grants = AgentToolGrant::forCustomer($business)->whereKey(array_values($ids))->get()->keyBy('tool');
            foreach ($ids as $tool => $id) {
                $grant = $grants->get($tool);
                $status = $last->input_coverage[$tool]['website_status'] ?? null;
                if (! $grant || $grant->id !== $id || ! $status || $status === 'mismatch'
                    || $status !== (WebsiteCheck::saved($business, $grant)['status'] ?? null)) {
                    return false;
                }
            }
        }
        $report = $last->events()->forCustomer($hire->customer_id)->where('event', 'completed')->latest('id')->first();

        return $report?->evidence && ! ActionPlan::hasMissingImports($report->evidence);
    }

    public function due(AgentHire $snapshot): ?AgentWorkItem
    {
        return DB::transaction(function () use ($snapshot) {
            $hire = AgentHire::forCustomer($snapshot->customer_id)->where('operator_managed', true)
                ->whereIn('recurrence', ['daily', 'weekly', 'monthly'])->where('status', 'active')->where('next_run_at', '<=', now())
                ->lockForUpdate()->find($snapshot->id);
            if (! $hire || ! $hire->next_run_at || ! $this->catalogue->enabledFor($hire->customer_id) || (! $hire->connected() && $this->busy($hire))) {
                return null;
            }
            $role = $this->catalogue->role($hire->role);
            $action = $role->actions()[0];
            $target = $role->target($hire->settings);
            $mode = $this->mode($hire, $hire->scope_version, $action, $target);
            $due = $hire->next_run_at;
            $key = $hire->recurrence.':'.$hire->scope_version.':'.$due->timestamp;
            $hire->next_run_at = WorkPeriod::nextRun($hire, $due);
            $hire->save();

            if ($hire->connected() && $mode !== 'blocked') {
                // Advance a single period per tick so an outage does not skip days.
                $end = $due->setTimezone($hire->timezone)->subDay()->toDateString();

                return $this->periods->request($hire, WorkPeriod::closed($hire, $end), $action, $target, $mode, $key, null);
            }

            // The plan and the invited agent's weekly timer may fire in either order.
            // Preserve closed reporting periods and explicit approvals as separate requests.
            if ($mode === 'automatic' && ! empty($hire->settings['invited']) && $hire->recurrence === 'weekly') {
                $last = $this->latestMatching($hire, $action, $target);
                if ($last && str_starts_with((string) $last->request_key, 'plan:') && $this->reusable($last, $hire, true)) {
                    return null;
                }
            }

            return $mode === 'blocked' ? null : $this->createItem($hire, $action, $target, $mode, $key, null);
        });
    }

    /** Called with the business, assignment and failed request locked by delivery recovery. */
    public function recoverScheduled(Customer $business, AgentHire $hire, AgentWorkItem $failed): ?AgentWorkItem
    {
        if ($hire->customer_id !== $business->id || $failed->customer_id !== $business->id || $failed->agent_hire_id !== $hire->id
            || ! $this->catalogue->enabledFor($business->id) || ! $hire->operator_managed || ! $business->agent_recovery_admin_id
            || ! $business->agent_recovery_enabled_at || $failed->created_at?->lt($business->agent_recovery_enabled_at)
            || ! $failed->created_at?->gt(now()->subDay()) || ! $failed->deadline_at->isFuture()
            || $failed->trigger !== 'scheduled' || $failed->status !== 'failed' || $failed->approved_at || $failed->approved_by
            || ! in_array($hire->recurrence, ['daily', 'weekly', 'monthly'], true)
            || ! preg_match('/^'.$hire->recurrence.':'.$hire->scope_version.':\d+$/D', $failed->request_key)
            || ! in_array($failed->action, ['audit', 'inspect', 'compare', 'report', 'reconcile', 'review', 'review_pipeline'], true)
            // A failed site fetch can follow a separate throttled import in the same report.
            || (($failed->failure['code'] ?? null) === 'page_unavailable' && ! empty($hire->settings['tool_ids']))
            || $failed->period_end || $hire->connected() || $hire->monitored() || ! $failed->canRetryReport()
            || $this->mode($hire, $failed->scope_version, $failed->action, $failed->target, true) !== 'automatic'
            || $this->busy($hire) || $hire->workItems()->where('id', '>', $failed->id)->exists()
            || ! $failed->events()->forCustomer($business)->where('event', 'requested')->where('evidence->mode', 'automatic')->exists()
            || ! $failed->events()->forCustomer($business)->where('event', 'failed')->where('evidence->temporary_read', true)->exists()) {
            return null;
        }
        $key = DeliveryRecovery::prefix($business).$failed->uuid;
        $next = $this->createItem($hire, $failed->action, $failed->target, 'automatic', $key, null);
        $next->record('delivery_retry', null, ['previous' => $failed->uuid, 'automatic' => true]);

        return $next;
    }

    public function revisit(AgentWorkItem $snapshot): ?AgentWorkItem
    {
        return DB::transaction(function () use ($snapshot) {
            $hire = AgentHire::forCustomer($snapshot->customer_id)->where('operator_managed', true)
                ->where('status', 'active')->lockForUpdate()->find($snapshot->agent_hire_id);
            if (! $hire || ! $hire->connected() || ! $this->catalogue->enabledFor($hire->customer_id)) {
                return null;
            }
            // Source writers only touch completed rows. Lock sources before changing
            // completed records to preserve lock ordering with the ingestion path.
            $item = $hire->workItems()->where('status', $snapshot->status)->find($snapshot->id);
            if (! $item || ! $item->period_end || ($item->status === 'waiting_for_data' && ! $item->deadline_at->isFuture())) {
                return null;
            }
            $mode = $this->mode($hire, $item->scope_version, $item->action, $item->target);

            return $mode === 'blocked' ? null : $this->periods->retry($hire, $item, $mode);
        });
    }

    private function busy(AgentHire $hire): bool
    {
        return $hire->workItems()->whereIn('status', AgentWorkItem::OPEN_STATUSES)->where('deadline_at', '>', now())
            ->where(fn ($q) => $q->where('action', '!=', 'publish_tag')->orWhere('status', '!=', 'awaiting_approval'))->exists();
    }

    private function createItem(AgentHire $hire, string $action, string $target, string $mode, string $key, ?User $actor): AgentWorkItem
    {
        $item = $hire->workItems()->create([
            'customer_id' => $hire->customer_id, 'trigger' => $actor ? 'manual' : 'scheduled', 'request_key' => $key,
            'action' => $action, 'target' => $target, 'scope_version' => $hire->scope_version,
            'deadline_at' => $hire->operator_managed ? now()->addWeek() : $hire->paid_through,
            'status' => $mode === 'approval' ? 'awaiting_approval' : 'queued',
        ]);
        $item->record('requested', $actor, ['mode' => $mode]);

        return $item;
    }

    /** The browser selects an existing immutable review. It cannot supply a tag, version or diff. */
    public function requestTagChange(User $operator, Customer $business, AgentWorkItem $review, int $version): AgentWorkItem
    {
        $this->catalogue->requireEnabled($business->id);
        abort_unless($operator->isFullAdmin() && $review->customer_id === $business->id, 404);

        return DB::transaction(function () use ($operator, $business, $review, $version) {
            $hire = $this->hires->lockForOwner($operator, $business, $review->agent_hire_id);
            $source = $hire->workItems()->where('status', 'completed')->where('scope_version', $version)
                ->whereNotNull('change_plan')->findOrFail($review->id);
            $key = 'gtm:'.$source->uuid;
            if ($this->mode($hire, $version, 'publish_tag', $source->target) !== 'approval' || $business->hasAdvertising()
                || ($source->action === 'inspect' && $hire->workItems()->where('status', 'completed')->where('id', '>', $source->id)->exists())
                || $hire->workItems()->where('action', 'publish_tag')->whereIn('status', AgentWorkItem::OPEN_STATUSES)
                    ->where('deadline_at', '>', now())->exists()
                || $hire->workItems()->where('request_key', $key)->exists()) {
                throw ValidationException::withMessages(['change' => 'This review is unavailable or has already been requested. Check recent activity.']);
            }
            $item = $this->createItem($hire, 'publish_tag', $source->target, 'approval', $key, $operator);
            $item->change_plan = $source->change_plan;
            $item->save();
            $item->record('proposed', $operator, ['review' => $source->uuid, 'change' => $item->change_plan]);

            return $item;
        });
    }

    public function decide(User $owner, Customer $business, AgentWorkItem $request, bool $approve): AgentWorkItem
    {
        $this->catalogue->requireEnabled($business->id);

        return DB::transaction(function () use ($owner, $business, $request, $approve) {
            $hire = $this->hires->lockForOwner($owner, $business, $request->agent_hire_id);
            abort_unless(! session()->has('impersonate_user_id') && ! $owner->banned_at && $owner->isOwnerOf($business), 403);
            $item = $hire->workItems()->lockForUpdate()->findOrFail($request->id);
            abort_unless($this->planAllows($item, $hire, $owner->id), 404);
            if ($item->status !== 'awaiting_approval' || ! $item->deadline_at->isFuture()
                || $this->mode($hire, $item->scope_version, $item->action, $item->target) !== 'approval') {
                throw ValidationException::withMessages(['approval' => 'This request is no longer awaiting approval.']);
            }

            if ($approve) {
                if ($item->action === 'publish_tag' && ! $item->change_plan) {
                    throw ValidationException::withMessages(['approval' => 'This change is no longer available.']);
                }
                // A publication must be followed by a fresh inspection, never one
                // which collected some of its pages against the previous live version.
                if ($item->action === 'publish_tag' && $this->busy($hire)) {
                    throw ValidationException::withMessages(['approval' => 'Finish or decline the pending inspection before approving publication.']);
                }
                if ($item->period_end && ! $this->periods->unchanged($hire, $item, 'approval')) {
                    return $item;
                }
                $item->approved_by = $owner->id;
                $item->approved_at = now();
                $item->status = 'queued';
            } else {
                $item->status = 'cancelled';
                $item->finished_at = now();
            }
            $item->save();
            $item->record($approve ? 'approved' : 'denied', $owner);

            return $item;
        });
    }

    /**
     * Workers use explicit IDs, never the active business in the browser.
     * Only the caller that wins the queued -> running transition may do work.
     */
    public function claim(int $customerId, int $hireId, int $itemId): ?AgentWorkItem
    {
        return DB::transaction(function () use ($customerId, $hireId, $itemId) {
            $item = $this->lockRunnable($customerId, $hireId, $itemId, 'queued');
            if (! $item) {
                return null;
            }

            $item->status = 'running';
            $item->started_at = now();
            $item->attempts++;
            $item->save();
            $item->record('started', null, ['attempt' => $item->attempts]);

            return $item;
        });
    }

    /** Before every managed write, renew the same access and owner checks used for publication. */
    public function checkChange(AgentWorkItem $attempt): void
    {
        DB::transaction(function () use ($attempt) {
            $item = $this->lockRunnable($attempt->customer_id, $attempt->agent_hire_id, $attempt->id, 'running');
            if (! $item || $item->action !== 'publish_tag' || $item->attempts !== $attempt->attempts
                || ! $item->change_plan || $item->change_plan !== $attempt->change_plan) {
                throw new WorkUnavailable('approval_revoked', 'The approved change is no longer authorised. Review the live version before continuing.');
            }
        });
    }

    /** Yield between individual pages. A lost dispatch is recovered by the normal queue sweep. */
    public function checkpoint(AgentWorkItem $attempt, array $state): ?AgentWorkItem
    {
        return DB::transaction(function () use ($attempt, $state) {
            $item = $this->lockRunnable($attempt->customer_id, $attempt->agent_hire_id, $attempt->id, 'running');
            if (! $item || $item->attempts !== $attempt->attempts) {
                return null;
            }
            $item->scan_state = $state;
            $item->status = 'queued';
            $item->save();
            $item->record('page_checked', null, ['checked' => count($state['pages']), 'pending' => count($state['pending'])]);

            return $item;
        });
    }

    /**
     * Persist an already verified result inside the final access check. The
     * callback does database writes only and returns evidence for the event.
     *
     * @param  callable(AgentWorkItem): array  $persist
     */
    public function complete(AgentWorkItem $attempt, callable $persist): bool
    {
        return $this->finish($attempt, $persist);
    }

    public function fail(AgentWorkItem $attempt, AgentIssue $issue, bool $temporaryRead = false): bool
    {
        return $this->finish($attempt, $issue, $temporaryRead);
    }

    private function finish(AgentWorkItem $attempt, callable|AgentIssue $result, bool $temporaryRead = false): bool
    {
        return DB::transaction(function () use ($attempt, $result, $temporaryRead) {
            $item = $this->lockRunnable($attempt->customer_id, $attempt->agent_hire_id, $attempt->id, 'running');
            if (! $item || $item->attempts !== $attempt->attempts) {
                return false;
            }

            $item->finished_at = now();
            if ($result instanceof AgentIssue) {
                $item->failure = $result->toArray();
                if ($result->code === 'website_mismatch') {
                    $item->input_coverage = $attempt->input_coverage;
                }
                $item->status = 'failed';
                $evidence = ['code' => $result->code];
                if ($temporaryRead) {
                    $evidence['temporary_read'] = true;
                }
            } else {
                if ($item->needs_refresh && isset($item->source_versions['feeds'])) {
                    throw new WorkUnavailable('feed_changed', 'A business feed changed during this report. Run again to include the latest figures.');
                }
                $evidence = $result($item);
                $hire = AgentHire::forCustomer($item->customer_id)->findOrFail($item->agent_hire_id);
                if ($item->period_end) {
                    $evidence = $this->periods->publish($hire, $item, $evidence);
                }
                $item->status = 'completed';
                $this->plans->record($hire, $item, $evidence);
            }
            $item->save();
            $item->record($item->status, null, $evidence);
            if ($item->is_current || ($item->scan_state['complete'] ?? false)) {
                $item->record('published', null, ['channel' => 'workspace', 'revision' => $item->revision]);
            }
            if ($item->action === 'publish_tag' && $item->status === 'completed') {
                $hire = AgentHire::forCustomer($item->customer_id)->findOrFail($item->agent_hire_id);
                $mode = $this->mode($hire, $item->scope_version, 'inspect', $item->target);
                if ($mode !== 'blocked' && ! $this->busy($hire)) {
                    RunAgentWork::enqueue($this->createItem($hire, 'inspect', $item->target, $mode, 'verify:'.$item->uuid, null));
                }
            }

            return true;
        });
    }

    /** A request created by a recurring plan is bound to its original owner and permission snapshot. */
    private function planAllows(AgentWorkItem $item, AgentHire $hire, ?int $approver): bool
    {
        if ($item->trigger !== 'scheduled' || ! str_starts_with((string) $item->request_key, 'plan:')) {
            return true;
        }
        $run = AgentInvestigation::forCustomer($hire->customer_id)->where('request_id', substr($item->request_key, 5))->first();
        $plan = $run?->marketingPlan;
        $owner = $plan?->owner;
        $business = $hire->customer;

        return $owner && $business instanceof Customer && $owner->hasVerifiedEmail() && ! $owner->banned_at && $owner->isOwnerOf($business)
            && (! $approver || $owner->id === $approver) && $owner->id === $run->requested_by
            && $plan->customer_id === $business->id && $plan->status === 'active' && $plan->revision === $run->plan_revision
            && ($run->delegations[$hire->role]['work_uuid'] ?? null) === $item->uuid
            && ($run->delegations[$hire->role]['agent_uuid'] ?? null) === $hire->uuid
            && in_array($hire->uuid.':'.$hire->scope_version, $plan->team, true)
            && ($plan->settings['modes'][$hire->role] ?? 'blocked') === ($this->investigationAction($hire)['mode'] ?? null);
    }

    private function lockRunnable(int $customerId, int $hireId, int $itemId, string $status): ?AgentWorkItem
    {
        if (! $this->catalogue->enabledFor($customerId)) {
            return null;
        }
        $hire = AgentHire::forCustomer($customerId)->whereHas('customer')->lockForUpdate()->find($hireId);
        $item = $hire?->workItems()->where('status', $status)->lockForUpdate()->find($itemId);
        if (! $item || ! $item->deadline_at->isFuture()) {
            return null;
        }

        $mode = $this->mode($hire, $item->scope_version, $item->action, $item->target);
        if ($item->trigger === 'scheduled' && str_starts_with($item->request_key, 'recovery:')
            && ($mode !== 'automatic' || ! $hire->customer instanceof Customer || ! DeliveryRecovery::authorised($hire->customer, $item))) {
            $item->status = 'cancelled';
            $item->finished_at = now();
            $item->save();
            $item->record('cancelled', null, ['reason' => 'recovery_disabled']);

            return null;
        }
        if (! $this->planAllows($item, $hire, $item->approved_by)) {
            $mode = 'blocked';
        }
        if ($mode === 'automatic' || ($mode === 'approval' && $item->approved_at && $item->approved_by
            && $hire->customer instanceof Customer && User::whereNull('banned_at')->find($item->approved_by)?->isOwnerOf($hire->customer))) {
            return ! $item->period_end || $this->periods->unchanged($hire, $item, $mode) ? $item : null;
        }
        if ($mode !== 'approval' && ! $hire->monitored() && empty($hire->settings['invited'])) {
            return null;
        }

        // Recovery must never replay a former owner's approval. Close the
        // request under the existing locks so a new owner can review fresh work.
        if ($hire->operator_managed) {
            $item->status = 'cancelled';
            $item->finished_at = now();
            $item->save();
            $item->record('cancelled', null, ['reason' => $mode === 'approval' ? 'approval_revoked' : 'monitor_access_changed']);
        }

        return null;
    }

    private function mode(AgentHire $hire, int $version, string $action, string $target, bool $checkClients = false): string
    {
        if ($hire->status !== 'active' || ! $hire->hasWorkAccess() || $hire->scope_version !== $version) {
            return 'blocked';
        }

        if (! empty($hire->settings['invited']) && (! $hire->customer instanceof Customer
            || ! app(AgentTools::class)->current($hire, $hire->customer, $checkClients))) {
            return 'blocked';
        }
        if ($hire->monitored() && (! $hire->customer instanceof Customer || $hire->customer->is_sandbox
            || ! MonitorSettings::matches($hire->customer, $target))) {
            return 'blocked';
        }
        if ($action === 'publish_tag') {
            return $hire->monitored() && $hire->role === 'tag_manager' && $hire->settings['managed_gtm']
                && $hire->customer instanceof Customer && ! $hire->customer->hasAdvertising()
                && $this->mode($hire, $version, 'inspect', $target) !== 'blocked' ? 'approval' : 'blocked';
        }
        $role = $this->catalogue->role($hire->role);
        if (! in_array($action, $role->actions(), true) || $target !== $role->target($hire->settings)) {
            return 'blocked';
        }

        return $hire->rules()->where('action', $action)->where('target', $target)->value('mode') ?? 'blocked';
    }
}
