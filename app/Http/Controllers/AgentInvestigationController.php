<?php

namespace App\Http\Controllers;

use App\Models\AgentInvestigation;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Marketing\InvestigationGoals;
use App\Services\AgentWork\Marketing\MarketingManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AgentInvestigationController extends Controller
{
    public function store(Request $request, Customer $customer, MarketingManager $manager, AgentTools $tools): RedirectResponse
    {
        $tools->requireOwner($request->user(), $customer);
        $input = $request->validate([
            'goal' => ['required', 'string', Rule::in(InvestigationGoals::keys())],
            'objective' => ['nullable', 'string', 'max:240'],
            'request_id' => ['required', 'uuid'],
            'team' => ['present', 'array', 'list', 'max:10'],
            'team.*' => ['string', 'distinct', 'max:60'],
            'share_with_ai' => ['sometimes', 'boolean'],
        ]);
        $manager->start($request->user(), $customer, $input);

        return redirect()->route('agents.workspace', $customer);
    }

    public function destroySharing(Request $request, Customer $customer, AgentInvestigation $investigation, AgentTools $tools): RedirectResponse
    {
        $tools->requireOwner($request->user(), $customer);
        abort_unless($investigation->customer_id === $customer->id, 404);
        $investigation->update(['share_with_ai' => false]);

        return redirect()->route('agents.workspace', $customer);
    }
}
