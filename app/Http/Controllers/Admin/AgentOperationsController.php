<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Rules\SafePublicUrl;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\ClientOnboarding;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AgentOperationsController extends Controller
{
    public function index(Request $request, AgentCatalogue $catalogue, ClientOnboarding $onboarding): Response
    {
        abort_unless(config('agent_work.enabled') && $request->user()->isFullAdmin(), 404);
        $businesses = Customer::agentBusinesses()
            ->withCount([
                'users',
                'agentHires as active_count' => fn ($query) => $query->where('status', 'active'),
                'agentHires as pending_count' => fn ($query) => $query->where('status', 'pending')->where('operator_managed', true),
            ])
            ->orderBy('name')->get(['id', 'uuid', 'name', 'website', 'timezone', 'agent_invite_only'])
            ->map(fn (Customer $business) => $business->only(['uuid', 'name', 'website', 'timezone', 'agent_invite_only', 'users_count', 'active_count', 'pending_count']));

        $exceptions = AgentWorkItem::query()
            ->join('agent_hires as h', 'h.id', '=', 'agent_work_items.agent_hire_id')
            ->join('customers as c', 'c.id', '=', 'agent_work_items.customer_id')
            ->where('c.is_sandbox', false)->where('h.operator_managed', true)->where('h.status', 'active')
            ->whereColumn('h.scope_version', 'agent_work_items.scope_version')
            ->where('c.advertising_enabled', false)
            ->where(function ($query) {
                $query->where('agent_work_items.status', 'waiting_for_data')
                    ->orWhere(fn ($q) => $q->where('agent_work_items.status', 'awaiting_approval')->where('deadline_at', '<=', now()->addDay()))
                    ->orWhere(fn ($q) => $q->where('agent_work_items.status', 'failed')
                        ->whereNotExists(fn ($later) => $later->selectRaw('1')->from('agent_work_items as newer')
                            ->whereColumn('newer.agent_hire_id', 'h.id')
                            ->whereRaw('newer.period_end IS NOT DISTINCT FROM agent_work_items.period_end')
                            ->whereColumn('newer.id', '>', 'agent_work_items.id')));
            })
            ->orderBy('deadline_at')->limit(100)
            ->get(['agent_work_items.*', 'c.uuid as business', 'c.name', 'h.role', 'h.uuid as hire'])
            ->map(fn (AgentWorkItem $item) => [
                'business' => $item->getAttribute('business'), 'name' => $item->getAttribute('name'), 'hire' => $item->getAttribute('hire'),
                'role' => $catalogue->name($item->getAttribute('role')), 'period' => $item->periodLabel(),
                'issue' => $item->failure['message'] ?? 'Business approval is due.',
                'deadline' => $item->deadline_at, 'status' => $item->status,
            ]);

        $roles = $catalogue->options();

        return Inertia::render('Agents/Operations', [
            ...compact('businesses', 'exceptions', 'roles'),
            'pilot' => fn () => $onboarding->progress(),
        ]);
    }

    public function pilot(Request $request, Customer $customer): RedirectResponse
    {
        abort_unless(config('agent_work.enabled') && $request->user()->isFullAdmin(), 404);
        $request->validate(['track' => ['required', 'boolean']]);
        $track = $request->boolean('track');

        DB::transaction(function () use ($customer, $track) {
            $business = Customer::agentBusinesses()->where('agent_invite_only', true)
                ->lockForUpdate()->findOrFail($customer->id);
            if ($track !== ($business->getAttribute('agent_pilot_started_at') !== null)) {
                $business->agent_pilot_started_at = $track ? now() : null;
                $business->save();
            }
        });

        return redirect()->route('admin.agents.index');
    }

    public function invite(Request $request, AgentCatalogue $catalogue, WorkspaceInvitations $invitations): RedirectResponse
    {
        abort_unless(config('agent_work.enabled') && $request->user()->isFullAdmin(), 404);
        $roles = array_column($catalogue->options(), 'key');
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'agents' => ['required', 'array', 'list', 'min:1', 'max:'.count($roles)],
            'agents.*' => ['bail', 'required', 'string', 'distinct', Rule::in($roles)],
        ]);
        $email = strtolower($data['email']);
        $business = $invitations->create($email, $data['agents']);

        return redirect()->route('admin.agents.show', $business)
            ->with('success', 'Invitation sent to '.$email.'. They can now sign in with Google to set up their agents.');
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(config('agent_work.enabled'), 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'website' => ['bail', 'required', 'string', 'max:255', 'url:http,https', new SafePublicUrl],
            'timezone' => ['required', 'timezone'],
        ]);

        // There is deliberately no customer_user membership until an invitation
        // is accepted. The operator never becomes the business's owner or payer.
        $business = new Customer($data);
        $business->tenant_key = 'sitetospend';
        $business->advertising_enabled = false;
        $business->agent_invite_only = true;
        $business->save();

        return redirect()->route('admin.agents.show', $business);
    }

    public function assign(Request $request, Customer $customer, AgentHires $hires, WorkspaceInvitations $invitations): RedirectResponse
    {
        abort_unless($request->user()->isFullAdmin(), 403);
        if (! $request->hasAny(['actions', 'hire', 'version'])) {
            $data = $request->validate(['role' => ['required', 'string']]);
            $invitations->addAgent($customer, $data['role']);

            return redirect()->route('admin.agents.show', $customer)->with('success', 'Agent assigned. The business owner can now connect sources.');
        }

        // A stale assignment form must not bypass owner setup in an invitation workspace.
        if ($customer->agent_invite_only && (! $customer->website || ! $request->filled('hire'))) {
            throw ValidationException::withMessages(['hire' => 'Reload the workspace to assign this agent. The business owner connects sources.']);
        }
        $data = $request->validate([
            'role' => ['required', 'string'], 'hire' => ['nullable', 'uuid'],
            'version' => ['nullable', 'integer', 'min:1'], 'actions' => ['required', 'array'], 'weekly' => ['boolean'],
        ]);
        $hires->assign($request->user(), $customer, $data['role'], $request->all(), $data['actions'],
            $request->boolean('weekly'), $data['hire'] ?? null, $request->integer('version') ?: null);

        return redirect()->route('admin.agents.show', $customer)->with('success', 'Assignment saved.');
    }

    public function run(Request $request, Customer $customer, AgentHire $hire, AgentWork $work): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'string'], 'key' => ['required', 'uuid'], 'version' => ['required', 'integer'], 'period_end' => ['nullable', 'date_format:Y-m-d']]);
        $this->checkSnapshot($customer, $hire, $request->integer('version'));
        $item = $work->request($request->user(), $customer, $hire, $data['action'], $data['key'], $data['period_end'] ?? null);
        RunAgentWork::enqueue($item);

        return back()->with('requested_work', $item->uuid);
    }

    public function requestChange(Request $request, Customer $customer, AgentWorkItem $item, AgentWork $work): RedirectResponse
    {
        $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $work->requestTagChange($request->user(), $customer, $item, $request->integer('version'));

        return back()->with('success', 'Change submitted for business approval. The live container is unchanged.');
    }

    public function minutes(Request $request, Customer $customer, AgentWorkItem $item, AgentCatalogue $catalogue): RedirectResponse
    {
        $catalogue->requireEnabled($customer->id);
        abort_unless($request->user()->isFullAdmin() && ! $customer->is_sandbox && $item->customer_id === $customer->id, 404);
        abort_unless($customer->agentHires()->whereKey($item->agent_hire_id)->where('operator_managed', true)->exists(), 404);
        $request->validate(['minutes' => ['required', 'integer', 'between:1,1440']]);
        $item->record('staff_time', $request->user(), [], $request->integer('minutes'));

        return back()->with('success', 'Time recorded.');
    }

    public function transition(Request $request, Customer $customer, AgentHire $hire, AgentHires $hires): RedirectResponse
    {
        $data = $request->validate(['change' => ['required', 'in:pause,resume,cancel'], 'version' => ['required', 'integer']]);
        DB::transaction(function () use ($request, $customer, $hire, $hires, $data) {
            $current = $hires->lockForOwner($request->user(), $customer, $hire->id);
            $this->checkSnapshot($customer, $current, $request->integer('version'));
            match ($data['change']) {
                'pause' => $hires->pause($request->user(), $customer, $hire->id),
                'resume' => $hires->resume($request->user(), $customer, $hire->id),
                'cancel' => $hires->cancel($request->user(), $customer, $hire->id),
                default => abort(422),
            };
        });

        return back();
    }

    private function checkSnapshot(Customer $customer, AgentHire $hire, int $version): void
    {
        abort_unless($hire->operator_managed && $hire->customer_id === $customer->id, 404);
        if ($hire->scope_version !== $version) {
            throw ValidationException::withMessages(['hire' => 'This assignment changed. Reload before continuing.']);
        }
    }
}
