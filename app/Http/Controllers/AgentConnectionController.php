<?php

namespace App\Http\Controllers;

use App\Models\AgentConnection;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Mcp\Connections;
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
        $current = $connections->hires($customer)->pluck('role', 'uuid')->all();

        return Inertia::render('Agents/Connections', [
            'business' => $customer->only(['uuid', 'name']),
            'workspaceUrl' => route('agents.workspace', $customer),
            'endpoint' => route('mcp.agents'),
            'connections' => AgentConnection::forCustomer($customer)->whereNull('revoked_at')->where('expires_at', '>', now())
                ->with('client:id,name')->latest('id')->get()->map(fn (AgentConnection $connection) => [
                    ...$connection->only(['uuid', 'created_at', 'last_used_at', 'expires_at']),
                    'client' => $connection->client->name ?? 'MCP client',
                    'agents' => array_map($catalogue->name(...), array_values(array_intersect_assoc($connection->assignments, $current))),
                    'revokeUrl' => route('agents.connections.destroy', [$customer, $connection]),
                ]),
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
