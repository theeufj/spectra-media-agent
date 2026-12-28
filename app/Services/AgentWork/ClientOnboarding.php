<?php

namespace App\Services\AgentWork;

use App\Http\Controllers\InvitationController;
use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Invitation;
use App\Services\AgentWork\Connectors\ConnectorRegistry;
use App\Services\AgentWork\Connectors\SourceCoverage;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Outcomes\ActionPlan;
use Illuminate\Support\Collection;

/** Read-only progress from local records. No credentials, provider requests or changes to permissions. */
final readonly class ClientOnboarding
{
    public function __construct(private AgentCatalogue $catalogue, private PilotBaselines $baselines) {}

    public function progress(): array
    {
        $businesses = Customer::agentBusinesses()->where('agent_invite_only', true)
            ->whereNotNull('agent_pilot_started_at')
            ->with([
                'users' => fn ($query) => $query->select('users.id', 'users.name')->where('customer_user.role', 'owner')
                    ->whereNotNull('email_verified_at')->whereNull('banned_at'),
                'agentHires' => fn ($query) => $query->where('operator_managed', true)->where('status', '!=', 'cancelled')
                    ->orderBy('id')->with('rules'),
            ])->get();
        if ($businesses->isEmpty()) {
            return [];
        }

        $ids = $businesses->modelKeys();
        $invites = Invitation::whereIn('customer_id', $ids)->where('role', 'agent_owner')
            ->oldest('id')->get(['customer_id', 'created_at'])->keyBy('customer_id');
        $grants = AgentToolGrant::withoutCustomerScope()->whereIn('customer_id', $ids)
            ->whereJsonLength('hire_ids', '>', 0)->get()->groupBy('customer_id');
        $items = $this->reports($ids);
        $progress = [];
        foreach ($businesses as $business) {
            $ownerIds = $business->users->modelKeys();
            $invite = $invites->get($business->id);
            $sources = $grants->get($business->id, collect())->whereInStrict('user_id', $ownerIds);
            $agents = [];
            foreach ($business->agentHires as $hire) {
                if ($hire->usesOwnerSetup()) {
                    $agents[] = [
                        'uuid' => $hire->uuid,
                        'name' => $this->catalogue->name($hire->role),
                        'status' => $this->status($hire, $business, $sources, $items->get($hire->id, collect())),
                    ];
                }
            }
            $readiness = [];
            foreach ($sources as $source) {
                $recipients = $business->agentHires->whereInStrict('id', $source->hire_ids)->filter->usesOwnerSetup();
                if ($recipients->isEmpty()) {
                    continue;
                }
                $readiness[] = [
                    'name' => ConnectorRegistry::TOOLS[$source->tool][0] ?? 'Business feeds',
                    'resource' => $source->tool === ConnectorRegistry::FEEDS ? SourceCoverage::selection($source)['label'] : $source->resource_name,
                    'feeds' => $source->tool === ConnectorRegistry::FEEDS, 'upload' => $source->tool === 'performance',
                    'person' => $business->users->find($source->user_id)?->name ?: 'Business owner',
                    'health' => ConnectorRegistry::status($source, $business->timezone ?: 'UTC'),
                    'website_check' => WebsiteCheck::saved($business, $source),
                    'active' => $recipients->contains('status', 'active'),
                    'recipients' => $recipients->map(fn ($hire) => [
                        'uuid' => $hire->uuid, 'name' => $this->catalogue->name($hire->role).($hire->status === 'paused' ? ' (paused)' : ''),
                    ])->values(),
                ];
            }
            $progress[$business->uuid] = [
                'sources' => $readiness, 'baseline' => $this->baselines->stage($business),
                'owner' => match (true) {
                    $ownerIds !== [] => 'accepted',
                    ! $invite => 'missing',
                    InvitationController::hasExpired($invite) => 'expired',
                    default => 'invited',
                },
                'agents' => $agents,
            ];
        }

        return $progress;
    }

    private function reports(array $businessIds): Collection
    {
        // Keep the latest result as well as open work. A new weekly job should not
        // erase an existing report. A newer failed or partial result should.
        $last = AgentWorkItem::withoutCustomerScope()->join('agent_hires as h', 'h.id', '=', 'agent_work_items.agent_hire_id')
            ->whereIn('h.customer_id', $businessIds)->whereColumn('h.customer_id', 'agent_work_items.customer_id')
            ->whereColumn('h.scope_version', 'agent_work_items.scope_version')
            ->where('h.status', 'active')->where('action', '!=', 'publish_tag')
            ->where('agent_work_items.status', '!=', 'cancelled')
            ->selectRaw('max(agent_work_items.id)')->groupBy('agent_hire_id')
            ->groupByRaw("agent_work_items.status in ('failed', 'partial', 'completed')");

        return AgentWorkItem::withoutCustomerScope()->whereIn('customer_id', $businessIds)->whereIn('id', $last)
            ->with(['events' => fn ($query) => $query->where('event', 'completed')
                ->select(['customer_id', 'agent_work_item_id', 'evidence'])])
            ->latest('id')->get(['id', 'customer_id', 'agent_hire_id', 'action', 'target', 'status',
                'finished_at', 'deadline_at', 'revision', 'is_current', 'needs_refresh', 'input_coverage'])->groupBy('agent_hire_id');
    }

    private function status(AgentHire $hire, Customer $business, Collection $sources, Collection $items): string
    {
        if ($hire->status === 'paused') {
            return 'paused';
        }
        if ($hire->status !== 'active' || ! $business->website || ($hire->settings['url'] ?? null) !== $business->website
            || ($hire->role === 'competitor_analyst' && empty($hire->settings['competitor_url']))) {
            return 'setup';
        }

        // prepareInvitation activates a role only when its particular inputs are ready.
        // Recheck recipients and owner membership in case a stored grant has since gone away.
        $granted = $sources->filter(fn (AgentToolGrant $grant) => in_array($hire->id, $grant->hire_ids, true))->pluck('id', 'tool')->all();
        if (! isset($hire->settings['tool_ids']) || $hire->settings['tool_ids'] != $granted
            || ! AgentTools::readyFor($hire->role, $granted)) {
            return 'setup';
        }
        $role = $this->catalogue->role($hire->role);
        $target = $role->target($hire->settings);
        $action = $role->actions()[0];
        if ($hire->rules->where('target', $target)->where('action', $action)->whereIn('mode', ['automatic', 'approval'])->isEmpty()) {
            return 'blocked';
        }
        $matching = $items->where('target', $target)->where('action', $action);
        $report = $matching->firstWhere('status', 'completed');
        if ($report && $report->finished_at && ! $report->needs_refresh && (! $report->revision || $report->is_current)) {
            $evidence = $report->events->firstWhere('customer_id', $business->id)?->evidence;
            if (! empty($evidence['title']) && ! ActionPlan::hasMissingImports($evidence)
                    && ! $report->hasIncompleteInputs()) {
                return 'reported';
            }
        }

        $latest = $matching->first();
        if ($latest && in_array($latest->status, AgentWorkItem::OPEN_STATUSES, true) && $latest->deadline_at->isFuture()) {
            return $latest->status;
        }

        return $latest ? 'retry' : 'run';
    }
}
