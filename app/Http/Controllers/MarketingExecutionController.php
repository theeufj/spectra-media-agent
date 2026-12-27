<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MarketingActions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class MarketingExecutionController extends Controller
{
    public function __construct(private readonly MarketingActions $actions, private readonly AgentTools $tools) {}

    public function index(Request $request, Customer $customer): Response
    {
        $owner = $request->user();
        $this->tools->requireOwner($owner, $customer);
        $data = $request->validate(['task' => 'nullable|uuid']);
        $context = isset($data['task']) ? $this->actions->context($owner, $customer, $data['task']) : null;
        $history = MarketingExecution::forCustomer($customer)->where('requested_by', $owner->id)->whereNull('content_post_id')
            ->orderByRaw("case when status in ('review','running','queued','unconfirmed') then 0 else 1 end")
            ->latest('id')->limit(20)->get()->map(fn (MarketingExecution $action) => [
                ...$action->only('uuid', 'channel', 'status', 'preview', 'receipt', 'expires_at', 'created_at', 'approved_at', 'finished_at'),
                'label' => Destinations::CHANNELS[$action->channel]['name'],
                'url' => route('agents.execution.decide', [$customer, $action]),
                'linked' => $action->follow_up_uuid !== null,
            ]);
        Inertia::encryptHistory();

        return Inertia::render('Agents/Execution', [
            'business' => $customer->only('name', 'uuid'),
            'workspaceUrl' => route('agents.workspace', $customer),
            'previewUrl' => route('agents.execution.preview', $customer),
            'context' => $context,
            'channels' => $this->actions->options($customer, $context),
            'history' => $history,
        ]);
    }

    public function preview(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate(['channel' => ['required', Rule::in(['facebook', 'mailchimp', 'wordpress', 'google_ads'])],
            'input' => 'required|array|max:2', 'task' => 'nullable|uuid']);
        try {
            $this->actions->prepare($request->user(), $customer, $data['channel'], $data['input'], $data['task'] ?? null);
        } catch (ExecutionBlocked $e) {
            throw ValidationException::withMessages(['preview' => $e->getMessage()]);
        }

        return redirect()->route('agents.execution.index', $customer);
    }

    public function decide(Request $request, Customer $customer, MarketingExecution $execution): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($execution->content_post_id === null && $execution->customer_id === $customer->id && $execution->requested_by === $request->user()->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,cancel', 'confirm' => 'accepted_if:decision,approve']);
        try {
            $this->actions->decide($request->user(), $customer, $execution, $data['decision'] === 'cancel');
        } catch (ExecutionBlocked $e) {
            throw ValidationException::withMessages(['decision' => $e->getMessage()]);
        }

        return redirect()->route('agents.execution.index', $customer);
    }
}
