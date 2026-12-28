<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\AgentKnowledgeConnection;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Knowledge\Cloud\CloudConnections;
use App\Services\AgentWork\Knowledge\KnowledgeLibrary;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AgentKnowledgeController extends Controller
{
    public function __construct(private readonly AgentTools $tools, private readonly KnowledgeLibrary $library, private readonly CloudConnections $cloud) {}

    public function index(Request $request, Customer $customer, AgentCatalogue $catalogue, StudioWorkspace $studio, BusinessKnowledge $knowledge): Response
    {
        $this->tools->requireOwner($request->user(), $customer);
        Inertia::encryptHistory();
        $hires = $this->library->hires($customer);
        $categories = [];
        foreach (KnowledgeLibrary::CATEGORIES as $key => [$label, $roles]) {
            $categories[] = ['key' => $key, 'label' => $label, 'roles' => $roles ?? array_keys(config('agent_work.roles'))];
        }

        return Inertia::render('Agents/BusinessKnowledge', [
            'cloud' => fn () => $this->cloud->options($customer, $request->user()),
            'cloudConnected' => $request->session()->pull('cloudConnected'),
            'business' => $customer->only('name', 'uuid', 'website'),
            'workspaceUrl' => route('agents.workspace', $customer),
            'studioUrl' => $studio->hire($customer) ? route('agents.studio.index', $customer) : null,
            'agents' => $hires->map(fn (AgentHire $hire) => [
                'uuid' => $hire->uuid, 'name' => $catalogue->name($hire->role), 'role' => $hire->role, 'status' => $hire->status,
            ]),
            'categories' => $categories,
            'sources' => function () use ($customer, $hires, $request) {
                $sources = AgentKnowledgeSource::forCustomer($customer)->with('cloudConnection:id,provider')->latest('id')->get();
                $citations = $sources->contains(fn ($source) => $source->cloud_connection_id && $source->enabled)
                    ? $this->library->latestCitations($customer, $hires) : [];

                return $sources->map(fn (AgentKnowledgeSource $source) => [
                    ...$source->only('uuid', 'title', 'kind', 'category', 'enabled', 'version', 'status', 'error', 'filename', 'semantic'),
                    ...($source->status === 'ready' && ! $source->currentCloudAccess() ? [
                        'status' => 'failed', 'error' => 'Sync is overdue. Agents cannot use this document until it refreshes.',
                    ] : []),
                    'cloud' => $source->cloudConnection ? [
                        'name' => CloudConnections::NAMES[$source->cloudConnection->provider],
                        'lastSyncedAt' => $source->synced_at?->toISOString(),
                        'issue' => $source->sync_error,
                        'citedRoles' => $source->status === 'ready' && isset($citations[$source->uuid.'.'.$source->version])
                            && $source->setRelation('customer', $customer)->authorised()
                            ? $hires->whereIn('id', $citations[$source->uuid.'.'.$source->version])
                                ->whereIn('id', $source->hire_ids)->whereIn('role', $source->roles)->pluck('role')->values()
                            : [],
                        'syncUrl' => $source->user_id === $request->user()->id ? route('agents.knowledge.cloud.refresh', [$customer, $source]) : null,
                    ] : null,
                    'roles' => $hires->whereIn('id', $source->hire_ids)->whereIn('role', $source->roles)->pluck('role')->values(),
                    'updatedAt' => $source->updated_at->toISOString(),
                    'body' => $source->details['body'] ?? null, 'rate' => $source->details['rate'] ?? null,
                    'updateUrl' => route('agents.knowledge.update', [$customer, $source]),
                    'deleteUrl' => route('agents.knowledge.destroy', [$customer, $source]),
                ])->all();
            },
            'urls' => ['store' => route('agents.knowledge.store', $customer), 'preview' => route('agents.knowledge.preview', $customer)],
            'preview' => function () use ($request, $customer, $hires, $knowledge) {
                $input = $request->session()->pull('knowledge_preview.'.$customer->id);
                if (! $input || ! ($hire = $hires->firstWhere('role', $input['role']))) {
                    return null;
                }
                $query = decrypt($input['query']);

                return ['role' => $hire->role, 'query' => $query] + $knowledge->resolve($hire, $query);
            },
        ]);
    }

    public function preview(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $input = $request->validate([
            'role' => ['required', 'string', Rule::in($this->library->hires($customer)->pluck('role'))],
            'query' => 'required|string|max:600',
        ]);
        $input['query'] = encrypt($input['query']);

        return redirect()->route('agents.knowledge.index', $customer)->with('knowledge_preview', [$customer->id => $input]);
    }

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);

        return $this->save($request, $customer, null);
    }

    public function import(Request $request, Customer $customer, AgentKnowledgeConnection $connection): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($connection->customer_id === $customer->id && $connection->user_id === $request->user()->id, 404);
        $this->authorize('view', $connection);
        $request->merge(['kind' => 'document']);

        return $this->save($request, $customer, null, $connection);
    }

    public function update(Request $request, Customer $customer, AgentKnowledgeSource $source): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($source->customer_id === $customer->id, 404);
        $this->authorize('update', $source);
        abort_if($source->cloud_connection_id && $source->user_id !== $request->user()->id, 404);

        return $this->save($request, $customer, $source);
    }

    private function save(Request $request, Customer $customer, ?AgentKnowledgeSource $source, ?AgentKnowledgeConnection $connection = null): RedirectResponse
    {
        $rate = $request->input('kind') === 'rate';
        $categories = array_keys(KnowledgeLibrary::CATEGORIES);
        $data = $request->validate([
            'kind' => ['required', 'string', Rule::in($source ? [$source->kind] : ['note', 'document', 'rate'])],
            'version' => [$source ? 'required' : 'prohibited', 'integer', 'min:1'],
            'category' => ['required', 'string', Rule::in($rate ? ['pricing'] : array_diff($categories, ['pricing']))],
            'title' => 'required|string|max:100',
            'roles' => $request->boolean('enabled') ? 'required|array|list|min:1|max:10' : 'sometimes|array|list|max:10',
            'roles.*' => ['required', 'string', 'distinct', Rule::in(array_keys(config('agent_work.roles')))],
            'enabled' => 'required|boolean',
            'body' => 'exclude_unless:kind,note|required|string|max:1200',
            'assignments' => 'sometimes|array|list|max:10',
            'assignments.*' => 'required|uuid|distinct',
            'selection' => $connection ? 'required|string|max:5000' : 'prohibited',
            'file' => $connection || $source?->cloud_connection_id ? 'prohibited' : ['exclude_unless:kind,document', $source ? 'nullable' : 'required', 'file', 'max:5120', 'extensions:pdf,txt,md,csv'],
            'semantic' => 'exclude_unless:kind,document|boolean',
            'rate' => 'exclude_unless:kind,rate|required|array:offer,amount,currency,terms,valid_from,valid_until',
            'rate.offer' => ['exclude_unless:kind,rate', 'required', 'string', 'max:100', 'not_regex:/\R/u'],
            'rate.amount' => ['exclude_unless:kind,rate', 'required', 'string', 'regex:/^(?!0(?:\.0{1,2})?$)(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/D'],
            'rate.currency' => ['exclude_unless:kind,rate', 'required', 'string', 'regex:/^[a-zA-Z]{3}$/D'],
            'rate.terms' => 'exclude_unless:kind,rate|nullable|string|max:400',
            'rate.valid_from' => 'exclude_unless:kind,rate|required|date_format:Y-m-d',
            'rate.valid_until' => 'exclude_unless:kind,rate|required|date_format:Y-m-d|after_or_equal:rate.valid_from',
        ]);
        // Inertia omits empty lists in multipart uploads. Unassigned drafts
        // never carry forward permission to send content for embedding.
        $data['roles'] ??= [];
        if (($connection || $source?->cloud_connection_id) && ! $data['enabled']) {
            $data['roles'] = [];
        }
        if (! $data['roles']) {
            unset($data['semantic']);
        }
        $id = $connection ? $this->cloud->open($connection, $data['selection'], 'file') : null;
        $this->library->save($request->user(), $customer, $data, $source, $connection, $id);

        return redirect()->route('agents.knowledge.index', $customer)->with('success', 'Source saved.');
    }

    public function destroy(Request $request, Customer $customer, AgentKnowledgeSource $source): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($source->customer_id === $customer->id, 404);
        $this->authorize('delete', $source);
        $data = $request->validate(['version' => 'required|integer|min:1']);
        $this->library->delete($request->user(), $customer, $source, (int) $data['version']);

        return redirect()->route('agents.knowledge.index', $customer)->with('success', 'Source deleted.');
    }
}
