<?php

namespace App\Http\Controllers;

use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Services\AgentWork\Marketing\DelegateFollowUps;
use App\Services\AgentWork\Marketing\MarketingManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AgentFollowUpController extends Controller
{
    public function show(Request $request, Customer $customer, AgentInvestigation $investigation, DelegateFollowUps $delegate, MarketingManager $manager): Response
    {
        $grant = $delegate->connection($request->user(), $customer, $investigation);
        $brief = $manager->answer($grant, $investigation->uuid);
        abort_unless($brief !== null, 404);
        $channels = app(\App\Services\AgentWork\Execution\Destinations::class)->options($customer);
        foreach ($brief['priorities'] as $index => $row) {
            $followUp = $row['follow_up'] ?? null;
            if ($row['status'] === 'approved' && in_array($followUp['status'] ?? null, ['completed', 'needs_input'], true)
                && array_any(array_keys($channels), fn ($key) => \App\Services\AgentWork\Execution\Destinations::CHANNELS[$key]['agent'] === $row['role'])) {
                $brief['priorities'][$index]['action_url'] = route('agents.execution.index', [$customer, 'task' => $followUp['task_uuid']]);
            }
        }
        Inertia::encryptHistory();

        return Inertia::render('Agents/FollowUps', [
            'business' => $customer->only(['uuid', 'name']),
            'workspaceUrl' => route('agents.workspace', $customer),
            'client' => $grant->token_name ?? $grant->client->name ?? 'MCP client',
            'brief' => $brief + ['objective' => $investigation->objective],
        ]);
    }

    public function approve(Request $request, Customer $customer, AgentInvestigation $investigation, DelegateFollowUps $delegate): RedirectResponse
    {
        $input = $request->validate([
            'selections' => ['required', 'array', 'list', 'min:1', 'max:30'],
            'selections.*' => ['required', 'string', 'distinct:strict', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $delegate->approve($request->user(), $customer, $investigation, $input['selections']);

        return redirect()->route('agents.follow-ups.show', [$customer, $investigation]);
    }
}
