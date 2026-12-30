<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\EditorialDrafts;
use App\Services\AgentWork\Execution\ActionRecovery;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\GooglePerformance;
use App\Services\AgentWork\Execution\MailchimpCampaign;
use App\Services\AgentWork\Execution\MarketingActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class MarketingExecutionController extends Controller
{
    public function __construct(private readonly MarketingActions $actions, private readonly AgentTools $tools, private readonly Destinations $destinations) {}

    public function index(Request $request, Customer $customer, EditorialDrafts $drafts): Response
    {
        $owner = $request->user();
        $this->tools->requireOwner($owner, $customer);
        $data = $request->validate(['task' => 'nullable|uuid', 'draft' => 'nullable|uuid']);
        $context = isset($data['task']) ? $this->actions->context($owner, $customer, $data['task']) : null;
        $history = MarketingExecution::forCustomer($customer)->where('requested_by', $owner->id)->whereNull('content_post_id')
            ->orderByRaw("case when status in ('review','running','queued','unconfirmed') then 0 else 1 end")
            ->latest('id')->limit(20)->get()->map(fn (MarketingExecution $action) => [
                ...$action->only('uuid', 'channel', 'status', 'preview', 'receipt', 'expires_at', 'created_at', 'approved_at', 'finished_at'),
                'recovery' => ActionRecovery::summary($action),
                'label' => Destinations::CHANNELS[$action->channel]['name'],
                'url' => route('agents.execution.decide', [$customer, $action]),
                'resultsUrl' => $action->channel === 'mailchimp' && $action->status === 'succeeded'
                    ? route('agents.execution.mailchimp.results', [$customer, $action]) : null,
                'paidResultsUrl' => $action->channel === 'google_ads' && $action->status === 'succeeded' && isset($action->preview['Hypothesis'])
                    ? route('agents.execution.google.performance', [$customer, $action]) : null,
                'experimentUrl' => $action->channel === 'wordpress' && $action->status === 'succeeded' && isset($action->preview['Experiment goal'])
                    ? route('agents.execution.wordpress.experiment', [$customer, $action]) : null,
                'linked' => $action->follow_up_uuid !== null,
            ]);
        $channels = $this->actions->options($customer, $context);
        $paid = [];
        foreach (MarketingDestination::forCustomer($customer)->whereIn('channel', array_intersect(array_keys($channels), ['google_ads', 'google_search']))->get() as $destination) {
            $paid[$destination->channel] = array_intersect_key($destination->binding ?? [], array_flip(['currency', 'budget_limit', 'bid_limit', 'ad_group_id']));
        }
        if (isset($paid['google_ads']['budget_limit'])) {
            $paid['google_ads']['performanceUrl'] = route('agents.execution.google.performance', $customer);
        }
        if (isset($paid['google_search'])) {
            $paid['google_search']['copy'] = $drafts->search($customer);
        }
        Inertia::encryptHistory();

        return Inertia::render('Agents/Execution', [
            'business' => $customer->only('name', 'uuid'),
            'workspaceUrl' => route('agents.workspace', $customer),
            'previewUrl' => route('agents.execution.preview', $customer),
            'hubspotUrl' => route('agents.execution.hubspot.deals', $customer),
            'landingEnabled' => isset($channels['wordpress']) && (MarketingDestination::forCustomer($customer)->where('channel', 'wordpress')->first()?->binding['allow_landing'] ?? false) === true,
            'draftsUrl' => route('agents.execution.mailchimp.drafts', $customer),
            'context' => $context,
            'channels' => $channels,
            'paid' => $paid,
            'showPageDraft' => ! $context && isset($data['draft']),
            'pageDraft' => fn () => ! $context && isset($channels['wordpress']) ? $drafts->page($customer, $data['draft'] ?? null) : [],
            'history' => $history,
        ]);
    }

    public function drafts(Request $request, Customer $customer, MailchimpCampaign $mailchimp): JsonResponse
    {
        return $this->destinationRead($request->user(), $customer, 'mailchimp', function (#[\SensitiveParameter] array $binding) use ($request, $mailchimp, $customer) {
            $input = $request->validate(['page' => 'sometimes|integer|min:1|max:40000']);

            return $mailchimp->drafts($binding, (int) ($input['page'] ?? 1), $customer);
        });
    }

    public function results(Request $request, Customer $customer, MarketingExecution $execution, MailchimpCampaign $mailchimp): JsonResponse
    {
        abort_unless($execution->content_post_id === null && $execution->customer_id === $customer->id && $execution->requested_by === $request->user()->id
            && $execution->channel === 'mailchimp' && $execution->status === 'succeeded' && $execution->approved_at
            && is_string($execution->receipt['reference'] ?? null), 404);

        return $this->destinationRead($request->user(), $customer, 'mailchimp',
            fn (#[\SensitiveParameter] array $binding) => $mailchimp->results($binding, $execution->receipt['reference'], $execution->preview), $execution);
    }

    public function performance(Request $request, Customer $customer, GooglePerformance $report, ?MarketingExecution $execution = null): JsonResponse
    {
        if ($execution) {
            abort_unless($execution->customer_id === $customer->id && $execution->requested_by === $request->user()->id
                && $execution->channel === 'google_ads' && $execution->status === 'succeeded' && $execution->approved_at
                && $execution->finished_at && isset($execution->preview['Hypothesis']), 404);
        }

        return $this->destinationRead($request->user(), $customer, 'google_ads',
            fn (array $binding) => $report->compare($customer, $binding, $execution), $execution);
    }

    /** Do not hold a database lock during provider reads. Withhold results if access changed meanwhile. */
    private function destinationRead(User $owner, Customer $customer, string $channel, \Closure $read, ?MarketingExecution $action = null): JsonResponse
    {
        $this->tools->requireOwner($owner, $customer);
        $destination = MarketingDestination::forCustomer($customer)->where('channel', $channel)->firstOrFail();
        $hire = $this->destinations->hire($customer, $destination);
        abort_unless($hire && (! $action || ($destination->id === $action->marketing_destination_id && $destination->revision === $action->revision
            && $hire->id === $action->agent_hire_id && $hire->scope_version === $action->scope_version)), 404);
        try {
            $data = $read($destination->binding);
        } catch (ExecutionBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 422)->header('Cache-Control', 'private, no-store');
        }

        $current = $customer->fresh();
        $user = $owner->fresh();
        abort_unless($current && $user, 404);
        $this->tools->requireOwner($user, $current);
        $bound = MarketingDestination::forCustomer($current)->where('channel', $channel)
            ->where('revision', $destination->revision)->where('agent_hire_id', $hire->id)->findOrFail($destination->id);
        if ($channel === 'google_ads') {
            abort_unless($current->google_ads_link_status === 'active' && AgentTools::managedAccount($current) === $bound->binding['customer_id']
                && $current->google_ads_manager_customer_id === $customer->google_ads_manager_customer_id
                && $current->billingCurrency() === $bound->binding['currency'], 404);
        }
        $currentHire = $this->destinations->hire($current, $bound);
        abort_unless($currentHire && $currentHire->scope_version === $hire->scope_version, 404);

        return response()->json([...$data, 'checked_at' => now()->toIso8601String()])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate(['channel' => ['required', Rule::in(['facebook', 'mailchimp', 'wordpress', 'google_ads', 'google_search', 'hubspot'])],
            'input' => 'required|array|max:12', 'task' => 'nullable|uuid']);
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
