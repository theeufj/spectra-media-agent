<?php

namespace App\Http\Controllers;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Invitation;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\Marketing\MarketingManager;
use App\Services\AgentWork\Outcomes\ActionPlans;
use App\Services\AgentWork\OwnerReviewCounts;
use App\Services\Creative\CreativeReviews;
use App\Services\Creative\StudioWorkspace;
use App\Services\Reporting\ReportPdfService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class AgentOnboardingController extends Controller
{
    public function __construct(private readonly AgentCatalogue $catalogue, private readonly ActionPlans $plans) {}

    public function workspace(Request $request, Customer $customer, MarketingManager $manager): Response
    {
        // The operator view, including raw inputs, always passes the separate
        // admin group. A client cannot request it via props.
        $operator = $request->routeIs('admin.agents.show');
        $user = $request->user();
        abort_if($customer->is_sandbox, 404);
        if ($operator) {
            abort_unless($user->isFullAdmin(), 403);
        } else {
            abort_unless($user->can('view', $customer) && $user->customers()->whereKey($customer->id)->exists(), 404);
        }
        $enabled = $this->catalogue->enabledFor($customer->id);
        $hires = $customer->agentHires()->with('rules')->orderByDesc('id')->get();
        abort_if(! $enabled && $hires->isEmpty() && $customer->hasAdvertising(), 404);

        $sources = $operator && $enabled ? AgentSource::forCustomer($customer)->withMax('days', 'day')
            ->orderBy('name')->get()->map(fn (AgentSource $source) => [
                ...$source->only(['uuid', 'name', 'kind', 'currency', 'revoked_at']),
                'last_day' => $source->getAttribute('days_max_day'), 'native' => $source->native_binding !== null,
                'next_import' => $source->next_import_at, 'import_issue' => $source->import_issue,
                'metaGoal' => str_starts_with($source->native_binding ?? '', 'meta_ads:') ? ($source->import_settings['goal'] ?? null) : null,
            ]) : collect();
        $requested = $operator ? $request->session()->pull('requested_work') : null;
        $secret = $operator && $enabled ? $request->session()->pull('agent_source_token') : null;
        if ($secret && $sources->whereNull('revoked_at')->contains('uuid', $secret['uuid'])) {
            Inertia::encryptHistory();
        } else {
            $secret = null;
        }

        $owner = ! $operator && $enabled && ! $request->session()->has('impersonate_user_id') && $user->isOwnerOf($customer);
        $creativeHire = ! $operator && $enabled && ! $request->session()->has('impersonate_user_id')
            && $user->hasVerifiedEmail() && ! $user->banned_at ? app(StudioWorkspace::class)->hire($customer) : null;
        $access = [];
        if ($owner && $customer->agent_invite_only && ! $customer->hasAdvertising()) {
            $destinations = app(\App\Services\AgentWork\Execution\Destinations::class)->options($customer);
            $access = [
                'connectionsUrl' => \App\Http\Middleware\RequireAgentMcp::available($request) && ! $user->banned_at
                    ? route('agents.connections.index', $customer) : null,
                'contentUrl' => route('agents.content.index', $customer),
                'executionUrl' => $destinations ? route('agents.execution.index', $customer) : null,
                'wordpressAvailable' => isset($destinations['wordpress']),
                'knowledgeUrl' => route('agents.knowledge.index', $customer),
                'studioUrl' => $creativeHire ? route('agents.studio.index', $customer) : null,
                'tools' => app(AgentTools::class)->checklist($customer, $user),
                'businessFeeds' => app(\App\Services\AgentWork\Connectors\BusinessFeeds::class)->options($customer),
                'googleGroupAvailable' => \App\Services\AgentWork\GoogleReportingAccess::enabled(),
                'choices' => app(AgentToolAccessController::class)->choices($request, $customer),
            ];
            Inertia::encryptHistory();
        }

        if ($creativeHire) {
            $inbox = app(CreativeReviews::class)->inbox($customer, $creativeHire, $user);
            if ($owner || $inbox->exists()) {
                $access['creativeReviewsUrl'] = route('agents.creative-reviews.index', $customer);
                $access['pendingCreativeReviews'] = fn () => $inbox->where('reviewer_id', $user->id)->where('status', 'pending')->count();
            }
        }

        $knowledge = isset($access['knowledgeUrl']) && $user->hasVerifiedEmail() && ! $user->banned_at
            ? app(BusinessKnowledge::class) : null;

        $agents = $hires->map(fn (AgentHire $hire) => $this->present($hire, $operator, $requested, $knowledge));

        return Inertia::render('Agents/Workspace', [
            ...$access,
            ...($operator ? [
                'sources' => $sources, 'sourceToken' => $secret, 'requestedWork' => $requested,
                'ownerWorkspaceUrl' => $enabled && $customer->agent_invite_only && $user->isOwnerOf($customer)
                    ? route('agents.workspace', $customer) : null,
            ] : []),
            'business' => $customer->only(['uuid', 'name', 'website', 'timezone']) + ($operator && $enabled && $customer->agent_invite_only ? [
                'metaAds' => [
                    'configured' => \App\Services\FacebookAds\AgentAdPerformance::configured(),
                    'currency' => $customer->billingCurrency(),
                    'account' => $customer->facebook_ads_account_id,
                ],
            ] : []),
            'pilotBrief' => fn () => $enabled && ($operator || $owner) && ! $request->session()->has('impersonate_user_id') && ! $user->banned_at
                ? app(\App\Services\AgentWork\PilotBaselines::class)->page($customer, $user, $operator) : null,
            'weeklyReviewUrl' => $enabled && $customer->website && $customer->agent_invite_only && ! $customer->hasAdvertising()
                && ($operator || $owner) && ! $request->session()->has('impersonate_user_id') && ! $user->banned_at
                ? route($operator ? 'admin.agents.weekly-review' : 'agents.weekly-review.show', $customer) : null,
            'canInvite' => $operator && ! $customer->hasAdvertising(),
            'operator' => $operator,
            'enabled' => $enabled,
            'canApprove' => $owner,
            'ownerReviews' => fn () => $knowledge && $customer->website
                ? app(OwnerReviewCounts::class)->forOwner($user, $customer) : null,
            'hires' => $agents,
            'manager' => fn () => $knowledge ? $manager->workspace($user, $customer, $hires, $agents->all()) : null,
            'roles' => $operator ? $this->catalogue->options() : [],
            'contacts' => $operator ? $customer->users()->pluck('users.email') : [],
            'teamMembers' => $operator && $customer->agent_invite_only && $customer->users()->wherePivot('role', 'owner')->exists()
                ? $customer->users()->wherePivot('role', 'member')->get(['users.uuid', 'users.email'])->map->only(['uuid', 'email']) : null,
            'invitations' => $operator ? Invitation::whereIn('role', \App\Services\AgentWork\WorkspaceInvitations::ROLES)->where('customer_id', $customer->id)
                ->get()->map(fn (Invitation $invite) => ['id' => $invite->id, 'email' => $invite->email,
                    'member' => $invite->role === 'agent_member', 'expired' => InvitationController::hasExpired($invite)]) : [],
        ]);
    }

    public function reviewPlan(Request $request, Customer $customer, AgentWorkItem $item): RedirectResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:1'],
            'key' => ['required', 'string', 'max:100'],
            'decision' => ['required', 'string', 'in:approve,dismiss,implement,confirm,no_improvement,reopen,focus,unfocus'],
        ]);
        $this->plans->decide($request->user(), $customer, $item, (int) $data['revision'], $data['key'], $data['decision']);

        return redirect()->route('agents.workspace', $customer);
    }

    public function decide(Request $request, Customer $customer, AgentWorkItem $item, AgentWork $work): RedirectResponse
    {
        abort_if($request->session()->has('impersonate_user_id'), 403);
        abort_unless($customer->id === $item->customer_id && $request->user()->can('view', $customer), 404);
        abort_unless($customer->agentHires()->whereKey($item->agent_hire_id)->where('operator_managed', true)->exists(), 404);
        $request->validate(['approve' => ['required', 'boolean']]);
        $decision = $work->decide($request->user(), $customer, $item, $request->boolean('approve'));
        RunAgentWork::enqueue($decision);

        return redirect()->route('agents.workspace', $customer);
    }

    public function pdf(Request $request, Customer $customer, AgentWorkItem $item, ReportPdfService $pdf): \Illuminate\Http\Response
    {
        abort_unless(! $customer->is_sandbox && $customer->id === $item->customer_id
            && $item->status === 'completed' && ($item->period_end || ($item->scan_state['complete'] ?? false)), 404);
        $user = $request->user();
        if ($request->routeIs('admin.agents.pdf')) {
            abort_unless($user->isFullAdmin(), 403);
        } else {
            abort_unless($user->can('view', $customer) && $user->customers()->whereKey($customer->id)->exists(), 404);
        }
        $report = $item->events()->where('event', 'completed')->firstOrFail()->evidence;
        if (isset($report['delivery'])) {
            $report['delivery']['recorded'] = $item->events()->where('event', 'destination_receipt')->first()?->evidence;
        }
        try {
            $bytes = $pdf->agentReport($customer, $item, ReportKnowledge::publicReport($report));
        } catch (\Throwable $e) {
            report($e);
            $item->record('download_failed', $user);
            abort(503, 'The PDF could not be generated. The report remains available in the workspace.');
        }

        $item->record('downloaded', $user, ['revision' => $item->revision]);
        $filename = $item->period_end ? $item->action.'-'.$item->period_end.'-v'.$item->revision.'.pdf'
            : $item->action.'-'.$item->uuid.'.pdf';

        return response($bytes, 200, [
            'Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function present(AgentHire $hire, bool $operator, ?string $requested, ?BusinessKnowledge $knowledge): array
    {
        // Always keep the latest successful report accessible after failures.
        $ids = $hire->workItems()->latest('id')->limit(10)->pluck('id');
        if ($requested) {
            $ids->push($hire->workItems()->where('uuid', $requested)->value('id'));
        }
        $last = $hire->workItems()->where('status', 'completed')->max('id');
        $managedTags = $hire->monitored() && ($hire->settings['managed_gtm'] ?? false);
        if ($managedTags) {
            // Keep the last verified recovery option visible after subsequent inspections.
            $ids->push($hire->workItems()->where('scope_version', $hire->scope_version)->where('action', 'publish_tag')
                ->where('status', 'completed')->max('id'));
        }
        $items = $hire->workItems()
            ->where(fn ($query) => $query->whereIn('id', $ids->push($last)->filter())->orWhereIn('status', AgentWorkItem::OPEN_STATUSES))
            ->when($operator, fn ($query) => $query->withSum('events', 'staff_minutes'))->latest('id')
            ->with(['events' => fn ($query) => $query->whereIn('event', ['completed', 'destination_receipt'])])->get();

        // Re-authorise once per hire, including for historical reports. Only
        // verified owners see advice derived from currently shared versions.
        $titles = $knowledge && $items->contains(fn ($item) => isset($item->events->firstWhere('event', 'completed')?->evidence['knowledge_guidance'])
            || isset($item->events->firstWhere('event', 'completed')?->evidence['knowledge_warning']))
            ? $knowledge->titles($hire) : null;

        $requestedChanges = $managedTags ? $hire->workItems()->where('action', 'publish_tag')
            ->whereIn('request_key', $items->map(fn ($entry) => 'gtm:'.$entry->uuid))->pluck('request_key')->all() : [];

        return [
            'plan' => $this->plans->current($hire),
            'monitored' => $hire->monitored(),
            'monitorVersion' => $knowledge && $hire->usesOwnerSetup() && in_array($hire->role, ['seo_auditor', 'tag_manager'], true)
                ? $hire->scope_version : null,
            'monitorScope' => $hire->monitored() ? array_intersect_key($hire->settings, array_flip([
                'page_limit', 'paths', 'event_name', 'destination', 'search_console', 'rendered', 'managed_gtm', 'container_id',
                ...($knowledge && $hire->usesOwnerSetup() ? ['required_fields', 'value_cents'] : []),
            ])) : null,
            'uuid' => $hire->uuid, 'role' => $hire->role, 'name' => $this->catalogue->name($hire->role),
            'ownerSetup' => $hire->usesOwnerSetup(),
            'status' => $hire->status, 'url' => $hire->settings['url'] ?? null, 'timezone' => $hire->timezone,
            'connected' => $hire->connected(), 'recurrence' => $hire->operator_managed ? $hire->recurrence : null,
            'weekly' => $hire->operator_managed && $hire->recurrence !== 'manual', 'nextRun' => $hire->next_run_at,
            'items' => $items->map(fn (AgentWorkItem $item) => [
                'uuid' => $item->uuid, 'action' => $item->action, 'status' => $item->status,
                'target' => $item->target, 'requested' => $item->created_at, 'finished' => $item->finished_at,
                'deadline' => $item->deadline_at, 'failure' => $item->failure['message'] ?? null,
                'period' => $item->periodLabel(), 'revision' => $item->revision,
                'replaced' => $item->status === 'awaiting_approval' && str_starts_with($item->request_key, 'replace:'),
                'outdated' => $item->needs_refresh || ($item->revision && ! $item->is_current),
                'scan' => isset($item->scan_state['pending']) ? [
                    'checked' => count($item->scan_state['pages']), 'pending' => count($item->scan_state['pending']),
                ] : null,
                'proposal' => $item->change_plan && ($item->status === 'awaiting_approval' || ($operator && $managedTags
                    && $item->status === 'completed' && $hire->scope_version === $item->scope_version
                    && ($item->action === 'publish_tag' || $item->id === $last)
                    && ! in_array('gtm:'.$item->uuid, $requestedChanges, true)))
                    ? array_intersect_key($item->change_plan, array_flip(['title', 'before', 'after', 'version', 'container_id', 'risk', 'recovery', 'detail', 'kind'])) : null,
                'pdf_url' => $item->revision || ($item->scan_state['complete'] ?? false) ? route($operator ? 'admin.agents.pdf' : 'agents.pdf', [$hire->customer, $item]) : null,
                ...($hire->role === 'tag_manager' ? [
                    'recordedReceipt' => $item->events->firstWhere('event', 'destination_receipt')?->evidence,
                    'receiptEligible' => $hire->monitored() && $item->scope_version === $hire->scope_version && $item->is($items->first()),
                ] : []),
                ...($operator ? ['staff_minutes' => (int) $item->getAttribute('events_sum_staff_minutes')] : []),
                'report' => ($report = $item->events->firstWhere('event', 'completed')?->evidence) === null ? null
                    : ReportKnowledge::present($report, $titles),
            ]),
            ...($operator ? [
                'settings' => $hire->settings, 'modes' => $hire->rules->pluck('mode', 'action'),
                'version' => $hire->scope_version, 'managed' => $hire->operator_managed,
                'requestKey' => (string) Str::uuid(),
            ] : []),
        ];
    }
}
