<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\CompetitorSuggestions;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Creative\StudioContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Read-only previews. Only the owner's subsequent tool selection creates a grant. */
final class AgentSuggestionsController extends Controller
{
    public function __construct(private readonly AgentTools $tools) {}

    public function brief(Request $request, Customer $customer): JsonResponse
    {
        $this->tools->requireTool($request->user(), $customer, 'brief');
        abort_unless(filled($customer->website), 404);

        try {
            $site = app(StudioContext::class)->suggest($customer);
        } catch (WorkUnavailable $error) {
            throw ValidationException::withMessages(['brief' => $error->getMessage()]);
        }
        if ($site['voice'] === '') {
            throw ValidationException::withMessages(['brief' => 'We could not find a description on your website. Add a short brief to get started.']);
        }

        $brief = trim($site['name']."\n".$site['voice']);
        if (mb_strlen($brief) < 5) {
            throw ValidationException::withMessages(['brief' => 'The website description is too short. Add a short brief to get started.']);
        }

        return response()->json(['brief' => $brief]);
    }

    public function competitors(Request $request, Customer $customer): JsonResponse
    {
        $this->tools->requireTool($request->user(), $customer, 'competitor');
        abort_unless(filled($customer->website), 404);

        try {
            $results = app(CompetitorSuggestions::class)->forWebsite($customer);
        } catch (WorkUnavailable $error) {
            throw ValidationException::withMessages(['competitor' => $error->getMessage()]);
        }

        return response()->json(['competitors' => $results]);
    }
}
