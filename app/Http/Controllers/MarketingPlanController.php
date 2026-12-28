<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Marketing\InvestigationGoals;
use App\Services\AgentWork\Marketing\MarketingPlans;
use App\Services\AgentWork\Marketing\PlanWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class MarketingPlanController extends Controller
{
    public function __construct(private readonly AgentTools $tools, private readonly MarketingPlans $plans) {}

    public function show(Request $request, Customer $customer, PlanWorkspace $workspace): Response
    {
        $this->tools->requireOwner($request->user(), $customer);
        Inertia::encryptHistory();
        $response = Inertia::render('Agents/MarketingPlan', $workspace->page($customer, $request->user()))->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function save(Request $request, Customer $customer): RedirectResponse
    {
        return $this->change($request, $customer, 'save', [
            'objective' => ['required', 'string', 'max:240'],
            'period' => ['required', Rule::in(['monthly', 'quarterly'])],
            'goal' => ['required', Rule::in(InvestigationGoals::keys())],
            'offer' => ['nullable', 'string', 'max:200'],
            'margin_percent' => ['nullable', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D'],
            'budget' => ['nullable', 'regex:/^\d{1,8}(?:\.\d{1,2})?$/D'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'hour' => ['required', 'integer', 'between:0,23'],
            'team' => ['required', 'list', 'min:1', 'max:10'],
            'team.*' => ['required', 'string', 'distinct:strict', 'max:60'],
            'promotions' => ['sometimes', 'array', 'list', 'max:12'],
            'promotions.*' => ['array:date,title'],
            'promotions.*.date' => ['required', 'date_format:Y-m-d'],
            'promotions.*.title' => ['required', 'string', 'max:100'],
            'automation' => ['sometimes', 'array:actions,max_follow_ups,blocked_terms,required_terms'],
            'automation.actions' => ['sometimes', 'array', 'list', 'max:30'],
            'automation.actions.*' => ['required', 'string', 'distinct:strict', 'regex:/^[a-f0-9]{64}$/D'],
            'automation.max_follow_ups' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'automation.blocked_terms' => ['sometimes', 'array', 'list', 'max:20'],
            'automation.required_terms' => ['sometimes', 'array', 'list', 'max:20'],
            'automation.blocked_terms.*' => ['required', 'string', 'distinct:ignore_case', 'max:100'],
            'automation.required_terms.*' => ['required', 'string', 'distinct:ignore_case', 'max:100'],
            'budget_target' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'pause_above' => ['nullable', 'string', 'regex:/^[0-9]{1,8}(?:\.[0-9]{1,2})?$/D'],
            'channels' => ['sometimes', 'array', 'list', 'max:3'],
            'channels.*' => ['required', 'string', 'distinct:strict', Rule::in(Destinations::SOCIAL)],
        ]);
    }

    public function activate(Request $request, Customer $customer): RedirectResponse
    {
        return $this->change($request, $customer, 'activate', [
            'approve_automatic' => ['sometimes', 'boolean'],
            'approve_pause' => ['sometimes', 'boolean'],
        ]);
    }

    public function pause(Request $request, Customer $customer): RedirectResponse
    {
        return $this->change($request, $customer, 'pause');
    }

    public function run(Request $request, Customer $customer): RedirectResponse
    {
        return $this->change($request, $customer, 'run', ['next_at' => ['required', 'string', 'max:40']]);
    }

    private function change(Request $request, Customer $customer, string $operation, array $rules = []): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $input = $request->validate(['revision' => ['required', 'integer', 'min:0']] + $rules);
        $this->plans->change($request->user(), $customer, $operation, $input);

        return redirect()->route('agents.marketing-plan.show', $customer);
    }
}
