<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\PilotBaselines;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AgentPilotController extends Controller
{
    public function record(Request $request, Customer $customer, AgentCatalogue $catalogue, PilotBaselines $baselines): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isFullAdmin() && ! $user->banned_at && ! $request->session()->has('impersonate_user_id'), 403);
        $catalogue->requireEnabled($customer->id);
        $baselines->record($customer, $user, $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'outcome' => ['required', 'string', 'max:500'],
            'source' => ['required', 'string', 'size:64'],
            'reviewer' => ['required', 'email', 'max:255'],
            'start' => ['required', 'date_format:Y-m-d'],
            'end' => ['required', 'date_format:Y-m-d', 'after_or_equal:start'],
            'due' => ['required', 'date_format:Y-m-d', 'after_or_equal:end'],
        ]));

        return to_route('admin.agents.show', $customer);
    }

    public function accept(Request $request, Customer $customer, AgentTools $tools, PilotBaselines $baselines): RedirectResponse
    {
        $tools->requireOwner($request->user(), $customer);
        $baselines->accept($customer, $request->user(), $request->validate([
            'version' => ['required', 'integer', 'min:1'], 'work' => ['required', 'uuid'],
            'action' => ['required', 'string', 'max:500'], 'assignee' => ['required', 'string', 'max:120'],
            'due' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now($customer->timezone)->toDateString()],
            'confirm' => ['accepted'],
        ]));

        return to_route('agents.workspace', $customer);
    }
}
