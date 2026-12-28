<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\DeliveryCosts;
use App\Services\AgentWork\WeeklyReview;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class AgentWeeklyReviewController extends Controller
{
    public function __construct(private readonly WeeklyReview $reviews, private readonly AgentTools $tools) {}

    public function show(Request $request, Customer $customer, AgentCatalogue $catalogue): Response
    {
        $operator = $request->routeIs('admin.agents.weekly-review');
        if ($operator) {
            $this->requireOperator($request, $customer, $catalogue);
        } else {
            $this->tools->requireOwner($request->user(), $customer);
        }
        $date = $request->query('week');
        abort_if($date !== null && (! is_string($date) || ! validator(['week' => $date], ['week' => 'date_format:Y-m-d'])->passes()), 404);
        // The initial four-week window must end on a closed week.
        $week = $date === null
            ? $this->reviews->week($customer, null)->subWeek()
            : $this->reviews->week($customer, $date);
        Inertia::encryptHistory();
        $response = Inertia::render('Agents/WeeklyReview', $this->reviews->page($customer, $week, $operator))->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function requireOperator(Request $request, Customer $customer, AgentCatalogue $catalogue): void
    {
        abort_unless($request->user()->isFullAdmin() && ! $request->user()->banned_at && ! $request->session()->has('impersonate_user_id'), 403);
        abort_unless($customer->agent_invite_only && ! $customer->hasAdvertising() && ! $customer->is_sandbox, 404);
        $catalogue->requireEnabled($customer->id);
    }

    public function costs(Request $request, Customer $customer, AgentCatalogue $catalogue): RedirectResponse
    {
        $this->requireOperator($request, $customer, $catalogue);
        $data = $request->validate(DeliveryCosts::rules());
        $this->reviews->saveCosts($request->user(), $customer, $data);

        return redirect()->route('admin.agents.weekly-review', [$customer, 'week' => $data['week']])->with('success', 'Internal delivery costs saved.');
    }

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $minutes = ['required', 'integer', 'between:0,10080'];
        $data = $request->validate([
            'week' => 'required|date_format:Y-m-d', 'timezone' => 'required|string|max:80',
            'revision' => 'required|integer|min:0', 'reports' => 'required|integer|min:0', 'staff' => 'required|integer|min:0',
            'issues' => 'required|integer|min:0',
            'baseline' => 'required|integer|between:1,10080', 'delivery' => $minutes, 'review' => $minutes,
            'rework' => $minutes, 'upkeep' => $minutes, 'setup' => $minutes,
            'due' => 'required|integer|between:1,10000', 'accepted' => 'required|integer|min:0|lte:due',
            'quality' => 'required|boolean', 'safe' => 'required|boolean',
        ]);
        $this->reviews->save($request->user(), $customer, $data);

        return redirect()->route('agents.weekly-review.show', [$customer, 'week' => $data['week']])->with('success', 'Weekly review saved.');
    }
}
