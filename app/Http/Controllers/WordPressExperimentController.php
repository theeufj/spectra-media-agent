<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\WordPressExperiment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WordPressExperimentController extends Controller
{
    public function __invoke(Request $request, Customer $customer, MarketingExecution $execution,
        AgentTools $tools, Destinations $destinations, WordPressExperiment $experiment): JsonResponse
    {
        $tools->requireOwner($request->user(), $customer);
        abort_unless($execution->customer_id === $customer->id && $execution->requested_by === $request->user()->id
            && $execution->channel === 'wordpress' && $execution->status === 'succeeded' && $execution->approved_at
            && $execution->finished_at && isset($execution->preview['Experiment goal'], $execution->receipt['reference']), 404);

        $destination = MarketingDestination::forCustomer($customer)->where('channel', 'wordpress')
            ->where('revision', $execution->revision)->where('agent_hire_id', $execution->agent_hire_id)
            ->findOrFail($execution->marketing_destination_id);
        $hire = $destinations->hire($customer, $destination);
        abort_unless($hire && $hire->scope_version === $execution->scope_version
            && ($destination->binding['allow_landing'] ?? false) === true, 404);

        return response()->json($experiment->compare($customer, $execution))->header('Cache-Control', 'private, no-store');
    }
}
