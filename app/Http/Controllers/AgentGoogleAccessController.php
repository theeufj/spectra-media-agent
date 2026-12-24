<?php

namespace App\Http\Controllers;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\AgentGoogleClient;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** A tool consent round trip must never log someone in or change the active user. */
final class AgentGoogleAccessController extends Controller
{
    private const INTENT = 'agent_google_consent';

    private const SELECTION = 'agent_google_selection';

    public function __construct(private readonly AgentTools $tools, private readonly GoogleToolReader $google) {}

    public function start(Request $request, Customer $customer, string $tool): Response
    {
        $sharing = $this->tools->sharing($request, $customer, $tool);
        $state = 'agent-tool-'.Str::random(64);
        $verifier = Str::random(64);
        try {
            $url = $this->google->consentUrl($tool, $state, $verifier);
        } catch (WorkUnavailable $e) {
            return back()->withErrors(['google_access' => $e->getMessage()]);
        }

        if ($old = $request->session()->pull(self::SELECTION)) {
            Cache::forget('agent-google:'.$old);
        }
        $request->session()->put(self::INTENT, [
            'customer_id' => $customer->id, 'user_id' => $request->user()->id, 'tool' => $tool,
            'expires_at' => now()->addMinutes(10)->timestamp, 'state' => hash('sha256', $state),
            'verifier' => Crypt::encryptString($verifier), 'portal_id' => AgentGoogleClient::portalId(),
            'sharing' => $sharing,
            'assignments' => $this->tools->assignmentIds($customer, $tool, $sharing['insights'] ?? false),
            'grant_id' => AgentToolGrant::forCustomer($customer)->where('tool', $tool)->value('id'),
        ]);

        return Inertia::location($url);
    }

    /** Dispatched by GoogleController before any sign-in or identity callback handling. */
    public function callback(Request $request): RedirectResponse
    {
        $intent = $request->session()->get(self::INTENT);
        $state = $request->query('state');
        $user = $request->user();
        abort_unless($user && $user->hasVerifiedEmail() && $intent && $intent['user_id'] === $user->id
            && is_string($state) && hash_equals($intent['state'], hash('sha256', $state)), 403);

        $request->session()->forget(self::INTENT);
        $customer = Customer::findOrFail($intent['customer_id']);
        $tool = $intent['tool'];
        $this->tools->requireTool($user, $customer, $tool, $intent['sharing']['insights'] ?? false,
            ($intent['sharing']['recipientIds'] ?? null) === []);
        $back = redirect()->route('agents.workspace', $customer);
        if (! $this->current($customer, $intent)) {
            return $back->withErrors(['google_access' => 'Your agents or sharing settings changed. Please reconnect this tool.']);
        }
        $code = $request->query('code');
        if ($intent['expires_at'] <= now()->timestamp || $request->has('error') || ! is_string($code) || $code === '') {
            return $back->withErrors(['google_access' => 'Google access was cancelled or expired. Start again when you are ready.']);
        }

        try {
            $discovery = $this->google->discover($tool, $code, Crypt::decryptString($intent['verifier']));
        } catch (WorkUnavailable $e) {
            return $back->withErrors(['google_access' => $e->getMessage()]);
        }

        // A short-lived, encrypted selection ticket keeps the refresh token
        // out of cookies, URLs and client state. Sharing is fixed before the redirect.
        $selection = Str::random(48);
        Cache::put('agent-google:'.$selection, Crypt::encrypt([
            'customer_id' => $customer->id, 'user_id' => $user->id, 'tool' => $tool,
            'sharing' => $intent['sharing'] ?? [],
            'assignments' => $intent['assignments'], 'grant_id' => $intent['grant_id'], ...$discovery,
        ]), now()->addMinutes(10));
        $request->session()->put(self::SELECTION, $selection);

        return $back;
    }

    public function choices(Request $request, Customer $customer): ?array
    {
        $selection = $request->session()->get(self::SELECTION);
        if (! $selection || ! ($pending = $this->pending($request, $customer, $selection))) {
            return null;
        }

        // The workspace itself remains usable when a hire or membership
        // changed while Google was listing the owner's resources.
        try {
            $this->tools->requireTool($request->user(), $customer, $pending['tool'], $pending['sharing']['insights'] ?? false,
                ($pending['sharing']['recipientIds'] ?? null) === []);
        } catch (HttpException|AuthorizationException) {
            return null;
        }

        return [
            'tool' => $pending['tool'], 'selection' => $selection, 'resources' => $pending['resources'],
            'insights' => $pending['sharing']['insights'] ?? false, 'funnel' => $pending['sharing']['funnel'] ?? null,
        ];
    }

    public function select(Request $request, Customer $customer, string $tool): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $input = $request->validate(['resource_id' => 'required|string|max:2048', 'selection' => 'required|string|size:48']);
        $pending = $this->pending($request, $customer, $input['selection']);
        if (! $pending || $pending['tool'] !== $tool) {
            return back()->withErrors(['google_access' => 'Selection expired. Please reconnect this tool.']);
        }
        $resource = collect($pending['resources'])->firstWhere('id', '===', $input['resource_id']);
        if (! $resource) {
            return back()->withErrors(['resource_id' => 'Choose a resource listed by Google.']);
        }

        $request->session()->forget(self::SELECTION);
        if (! Cache::forget('agent-google:'.$input['selection'])) {
            return back()->withErrors(['google_access' => 'Selection expired. Please reconnect this tool.']);
        }
        $grant = $this->tools->grant($request->user(), $customer, $tool, $resource['id'], $resource['name'],
            $pending['credentials'] + ($pending['sharing'] ?? []), $pending['assignments'], $pending['grant_id']);

        return redirect()->route('agents.workspace', $customer)->with('success', $grant->hire_ids
            ? 'Read-only access granted.' : 'Connected to this business. No agents have access yet.');
    }

    private function pending(Request $request, Customer $customer, string $selection): ?array
    {
        if ($request->session()->get(self::SELECTION) !== $selection || ! $request->user()
            || $request->session()->has('impersonate_user_id')) {
            return null;
        }
        $encrypted = Cache::get('agent-google:'.$selection);
        if (! $encrypted) {
            return null;
        }
        $pending = Crypt::decrypt($encrypted);

        return $pending['customer_id'] === $customer->id && $pending['user_id'] === $request->user()->id
            && $this->current($customer, $pending) ? $pending : null;
    }

    private function current(Customer $customer, array $intent): bool
    {
        return AgentGoogleClient::matches($intent['portal_id'] ?? $intent['credentials']['portal_id'] ?? null)
            && $this->tools->assignmentIds($customer, $intent['tool'], $intent['sharing']['insights'] ?? false) === $intent['assignments']
            && AgentToolGrant::forCustomer($customer)->where('tool', $intent['tool'])->value('id') === $intent['grant_id'];
    }
}
