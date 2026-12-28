<?php

namespace App\Http\Controllers;

use App\Models\AgentConnection;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Mcp\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AgentConnectionController extends Controller
{
    public function index(Request $request, Customer $customer, AgentTools $tools, AgentCatalogue $catalogue, Connections $connections): Response
    {
        $tools->requireOwner($request->user(), $customer);
        Inertia::encryptHistory();
        $hires = $connections->hires($customer);
        $current = $hires->pluck('role', 'uuid')->all();

        return Inertia::render('Agents/Connections', [
            'business' => $customer->only(['uuid', 'name']) + ['agents' => $connections->options($customer, $hires)],
            'tokenUrl' => route('agents.connections.tokens.store', $customer),
            'workspaceUrl' => route('agents.workspace', $customer),
            'endpoint' => route('mcp.agents'),
            'connections' => AgentConnection::forCustomer($customer)->active()
                ->with('client:id,name')->latest('id')->get()->map(fn (AgentConnection $connection) => [
                    ...$connection->only(['uuid', 'created_at', 'last_used_at', 'last_listed_at', 'expires_at', 'can_investigate', 'can_create']),
                    'client' => $connection->token_name ?? $connection->client->name ?? 'MCP client',
                    'type' => $connection->client_id === null ? 'token' : 'oauth',
                    'testUrl' => $request->user()->id === $connection->user_id
                        ? route('agents.connections.test', [$customer, $connection]) : null,
                    'agents' => array_map($catalogue->name(...), array_values(array_intersect_assoc($connection->assignments, $current))),
                    'revokeUrl' => route('agents.connections.destroy', [$customer, $connection]),
                ]),
        ]);
    }

    public function storeToken(Request $request, Customer $customer, AgentTools $tools, Connections $connections): JsonResponse
    {
        $tools->requireOwner($request->user(), $customer);
        // Never put a bearer credential in a redirect, flash data or Inertia history.
        abort_unless($request->isJson() && $request->expectsJson() && ! $request->hasHeader('X-Inertia'), 406);
        $input = $request->validate([
            'name' => ['required', 'string', 'max:80', 'not_regex:/[[:cntrl:]]/'],
            'days' => 'required|integer|in:7,30,90',
            'agents' => 'required|array|list|min:1|max:10',
            'agents.*' => 'required|uuid|distinct:strict',
            'scope' => 'prohibited',
            'can_investigate' => 'sometimes|boolean',
            'can_create' => 'sometimes|boolean',
        ]);
        $issued = $connections->issueToken(
            $request->user(), $customer, $input['agents'], $input['name'], (int) $input['days'],
            (bool) ($input['can_investigate'] ?? false), (bool) ($input['can_create'] ?? false),
        );

        return response()->json([
            'token' => $issued['token'],
            'uuid' => $issued['connection']->uuid,
            'can_investigate' => $issued['connection']->can_investigate,
            'can_create' => $issued['connection']->can_create,
            'expires_at' => $issued['connection']->expires_at,
            'testUrl' => route('agents.connections.test', [$customer, $issued['connection']]),
        ], 201);
    }

    public function test(Request $request, Customer $customer, AgentConnection $connection, AgentTools $tools, Connections $connections, AgentCatalogue $catalogue): JsonResponse
    {
        $tools->requireOwner($request->user(), $customer);
        abort_unless($request->user()->can('view', $connection) && $connection->user_id === $request->user()->id
            && $connection->customer_id === $customer->id && AgentConnection::active()->whereKey($connection)->exists(), 404);

        return response()->json([
            'revision' => $connection->list_revision,
            'agents' => $connections->hires($customer, $connection)->pluck('role')->map($catalogue->name(...))->values(),
        ]);
    }

    public function destroy(Request $request, Customer $customer, AgentConnection $connection, AgentTools $tools, Connections $connections): RedirectResponse
    {
        $tools->requireOwner($request->user(), $customer);
        abort_unless($connection->customer_id === $customer->id && $request->user()->can('delete', $connection), 404);
        $connections->revoke($connection);

        return redirect()->route('agents.connections.index', $customer);
    }
}
