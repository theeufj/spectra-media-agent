<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\HubSpotDeal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class HubSpotDealsController extends Controller
{
    public function index(Request $request, Customer $customer, AgentTools $tools, Destinations $destinations, HubSpotDeal $hubspot): JsonResponse
    {
        $owner = $request->user();
        $tools->requireOwner($owner, $customer);
        $destination = MarketingDestination::forCustomer($customer)->where('channel', 'hubspot')->firstOrFail();
        $hire = $destinations->hire($customer, $destination);
        abort_unless($hire !== null, 404);
        try {
            $data = $hubspot->deals($destination->binding);
        } catch (ExecutionBlocked $e) {
            return response()->json(['message' => $e->getMessage()], 422)->header('Cache-Control', 'private, no-store');
        }

        // No database lock over the network. Recheck all access before disclosing even deal IDs.
        $current = $customer->fresh();
        $user = $owner->fresh();
        abort_unless($current && $user, 404);
        $tools->requireOwner($user, $current);
        $bound = MarketingDestination::forCustomer($current)->where('channel', 'hubspot')
            ->where('revision', $destination->revision)->where('agent_hire_id', $hire->id)->findOrFail($destination->id);
        $currentHire = $destinations->hire($current, $bound);
        abort_unless($currentHire && $currentHire->scope_version === $hire->scope_version, 404);

        return response()->json([...$data, 'checked_at' => now()->toIso8601String()])->header('Cache-Control', 'private, no-store');
    }
}
