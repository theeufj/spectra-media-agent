<?php

namespace App\Http\Controllers;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Connectors\SourceCoverage;
use App\Services\AgentWork\HubSpotAccess;
use App\Services\AgentWork\ToolInsights;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

final class AgentHubSpotController extends Controller
{
    private const INTENT = 'agent_hubspot_consent';

    public function __construct(private readonly AgentTools $tools, private readonly HubSpotAccess $access) {}

    /** Private cross-check only. Do not queue reports, update sharing or store the owner's total. */
    public function compare(Request $request, Customer $customer, ToolInsights $insights): JsonResponse
    {
        $user = $request->user();
        $this->tools->requireOwner($user, $customer);
        abort_unless(filled($customer->website), 404);
        // A validation redirect could otherwise flash the owner's private count.
        abort_unless($request->expectsJson() && $request->isJson(), 415);
        $input = $request->validate([
            'connection' => 'required|string|size:64', 'expected' => 'required|integer|min:0|max:2147483647',
            'end' => 'required|date_format:Y-m-d', 'timezone' => 'required|timezone', 'write' => 'prohibited',
        ]);
        $check = function (Customer $business) use ($input, $user) {
            $grant = $this->tools->ownerConnection($user, $business, 'hubspot', $input['connection']);
            $window = SourceCoverage::snapshot('hubspot', CarbonImmutable::today($business->timezone));
            if ($window['end'] !== $input['end'] || $business->timezone !== $input['timezone']) {
                throw ValidationException::withMessages(['end' => 'Reporting dates changed. Reload and check the dates again.']);
            }

            return $grant;
        };
        try {
            $grant = $check($customer);
            $actual = $insights->hubspot($this->access->token($grant), $customer->timezone);
        } catch (WorkUnavailable $e) {
            throw ValidationException::withMessages(['hubspot' => $e->getMessage()]);
        }
        // The owner may have removed or replaced the connection during the network call.
        $check($customer->refresh());

        return response()->json(['actual' => $actual, 'difference' => $actual - (int) $input['expected']])
            ->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request, Customer $customer): Response
    {
        $sharing = $this->tools->sharing($request, $customer, 'hubspot');
        abort_unless(filled($customer->website), 404);
        if (! HubSpotAccess::configured()) {
            return redirect()->route('agents.workspace', $customer)->withErrors(['hubspot_access' => 'HubSpot sign-in is not configured.']);
        }

        $sharing = $sharing ?: $this->tools->confirmRecipients($request, $customer, 'hubspot');
        $state = Str::random(64);
        $request->session()->put(self::INTENT, [
            'user_id' => $request->user()->id, 'customer_id' => $customer->id,
            'expires_at' => now()->addMinutes(10)->timestamp, 'state' => hash('sha256', $state),
            'client_id' => config('services.agent_hubspot.client_id'),
            'sharing' => $sharing,
            'assignments' => $this->tools->assignmentIds($customer, 'hubspot', $sharing['insights'] ?? false),
            'grant_id' => AgentToolGrant::forCustomer($customer)->where('tool', 'hubspot')->value('id'),
        ]);

        return Inertia::location($this->access->consentUrl($state));
    }

    public function callback(Request $request): RedirectResponse
    {
        $user = $request->user();
        $intent = $request->session()->get(self::INTENT);
        $state = $request->query('state');
        abort_unless($user && $user->hasVerifiedEmail() && $intent && $intent['user_id'] === $user->id
            && is_string($state) && hash_equals($intent['state'], hash('sha256', $state)), 403);

        $request->session()->forget(self::INTENT);
        $customer = Customer::findOrFail($intent['customer_id']);
        $sharing = $intent['sharing'] ?? [];
        $this->tools->requireTool($user, $customer, 'hubspot', $sharing['insights'] ?? false, ($sharing['recipientIds'] ?? null) === []);
        $back = redirect()->route('agents.workspace', $customer);
        $code = $request->query('code');
        if ($intent['expires_at'] <= now()->timestamp || $request->has('error') || ! is_string($code) || blank($code)) {
            return $back->withErrors(['hubspot_access' => 'HubSpot access was cancelled or expired. Please try again.']);
        }
        if (! $customer->website || ! HubSpotAccess::configured() || $intent['client_id'] !== config('services.agent_hubspot.client_id')
            || $intent['assignments'] !== $this->tools->assignmentIds($customer, 'hubspot', $sharing['insights'] ?? false)
            || $intent['grant_id'] !== AgentToolGrant::forCustomer($customer)->where('tool', 'hubspot')->value('id')) {
            return $back->withErrors(['hubspot_access' => 'The agents or sharing settings changed. Please reconnect HubSpot.']);
        }
        // Two simultaneous callbacks can both start with the same session snapshot.
        abort_unless(Cache::add('agent-hubspot-used:'.$intent['state'], true, now()->addMinutes(10)), 403);

        try {
            $credentials = $this->access->connect($code);
            app(ToolInsights::class)->hubspot($credentials['access_token'], $customer->timezone);
            $grant = $this->tools->grant($user, $customer, 'hubspot', $credentials['hub_id'], 'HubSpot deals · '.$credentials['hub_id'],
                $credentials + $sharing, $intent['assignments'], $intent['grant_id']);
        } catch (WorkUnavailable $error) {
            return $back->withErrors(['hubspot_access' => $error->getMessage()]);
        } catch (ValidationException) {
            return $back->withErrors(['hubspot_access' => 'The agents or sharing settings changed. Please reconnect HubSpot.']);
        }

        return $back->with('success', $grant->hire_ids
            ? 'Read-only HubSpot deal access granted.' : 'HubSpot connected to this business. No agents have access yet.');
    }
}
