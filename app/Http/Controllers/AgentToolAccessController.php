<?php

namespace App\Http\Controllers;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\AgentGoogleClient;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\DirectAdAccess;
use App\Services\AgentWork\GoogleReportingAccess;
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
final class AgentToolAccessController extends Controller
{
    private const GOOGLE_GROUP = 'google_group';

    private const INTENT = 'agent_tool_consent';

    private const SELECTION = 'agent_tool_selection';

    public function __construct(private readonly AgentTools $tools, private readonly GoogleToolReader $google, private readonly DirectAdAccess $ads, private readonly GoogleReportingAccess $group) {}

    public function start(Request $request, Customer $customer, string $tool): Response
    {
        $sharing = $this->tools->sharing($request, $customer, $tool);
        $ad = $request->routeIs('agents.ads.start');
        if ($ad) {
            abort_unless(filled($customer->website), 404);
            $request->validate(['consent' => 'required|accepted']);
            $sharing = $sharing ?: $this->tools->confirmRecipients($request, $customer, $tool);
        }
        $state = ($ad ? 'agent-ads-' : 'agent-tool-').Str::random(64);
        $verifier = Str::random(64);
        try {
            $url = $ad
                ? $this->ads->consentUrl($tool, $state, $verifier, $request->user()->id)
                : $this->google->consentUrl($tool, $state, $verifier);
        } catch (WorkUnavailable $e) {
            return back()->withErrors([($ad ? 'ads_access' : 'google_access') => $e->getMessage()]);
        }

        return $this->redirectToProvider($request, $customer, $state, $verifier, $url, [
            'tool' => $tool, 'ad' => $ad,
            'client_id' => $ad ? config("services.agent_ads.$tool.client_id") : AgentGoogleClient::portalId(),
            ...$this->snapshot($customer, $tool, $sharing),
        ]);
    }

    public function startGroup(Request $request, Customer $customer): Response
    {
        $user = $request->user();
        $this->tools->requireOwner($user, $customer);
        abort_unless(filled($customer->website), 404);
        $data = $request->validate([
            'consent' => 'required|accepted', 'write' => 'prohibited',
            'tools' => 'required|array:'.implode(',', array_keys(GoogleReportingAccess::SCOPES)),
            'tools.*' => 'array:recipientIds,insights,insightIds,funnel',
        ]);
        $tools = [];
        foreach ($data['tools'] as $key => $access) {
            $sharing = $this->tools->reviewSharing($user, $customer, $key, $access, confirmRecipients: true);
            $tools[$key] = $this->snapshot($customer, $key, $sharing);
        }

        $ads = isset($tools['google_ads']);
        $state = ($ads ? 'agent-ads-' : 'agent-tool-').Str::random(64);
        $verifier = Str::random(64);
        try {
            [$clientId, $url] = $this->group->begin($tools, $user->id, $state, $verifier);
        } catch (WorkUnavailable $e) {
            return back()->withErrors(['google_access' => $e->getMessage()]);
        }

        return $this->redirectToProvider($request, $customer, $state, $verifier, $url, [
            'tool' => self::GOOGLE_GROUP, 'ad' => $ads, 'client_id' => $clientId, 'tools' => $tools,
        ]);
    }

    private function snapshot(Customer $customer, string $tool, array $sharing): array
    {
        return [
            'sharing' => $sharing,
            'assignments' => $this->tools->assignmentIds($customer, $tool, $sharing['insights'] ?? false),
            'grant_id' => AgentToolGrant::forCustomer($customer)->where('tool', $tool)->value('id'),
        ];
    }

    private function redirectToProvider(Request $request, Customer $customer, string $state, #[\SensitiveParameter] string $verifier,
        string $url, array $intent): Response
    {
        if ($old = $request->session()->pull(self::SELECTION)) {
            Cache::forget('agent-tool:'.$old);
        }
        $request->session()->put(self::INTENT, [
            'customer_id' => $customer->id, 'user_id' => $request->user()->id,
            'expires_at' => now()->addMinutes(10)->timestamp, 'state' => hash('sha256', $state),
            'verifier' => Crypt::encryptString($verifier), ...$intent,
        ]);

        return Inertia::location($url);
    }

    /** Analytics tools arrive via GoogleController. Ad providers each have a distinct callback URI. */
    public function callback(Request $request, ?string $tool = null): RedirectResponse
    {
        $intent = $request->session()->get(self::INTENT);
        $state = $request->query('state');
        $user = $request->user();
        $group = ($intent['tool'] ?? null) === self::GOOGLE_GROUP;
        $callback = ($intent['ad'] ?? false) ? ($group ? 'google_ads' : $intent['tool']) : null;
        abort_unless($user && $user->hasVerifiedEmail() && $intent && $intent['user_id'] === $user->id
            && $callback === $tool
            && is_string($state) && hash_equals($intent['state'], hash('sha256', $state)), 403);

        $request->session()->forget(self::INTENT);
        $customer = Customer::findOrFail($intent['customer_id']);
        $tool = $intent['tool'];
        $error = $intent['ad'] && ! $group ? 'ads_access' : 'google_access';
        $this->tools->requireOwner($user, $customer);
        $back = redirect()->route('agents.workspace', $customer);
        if (! $this->current($customer, $intent)) {
            return $back->withErrors([$error => 'Your agents or sharing settings changed. Please reconnect this tool.']);
        }
        $this->requireAccess($request, $customer, $intent);
        $code = $request->query('code');
        if ($intent['expires_at'] <= now()->timestamp || $request->has('error') || ! is_string($code) || $code === '') {
            return $back->withErrors([$error => 'Access was cancelled or expired. Start again when you are ready.']);
        }

        try {
            $verifier = Crypt::decryptString($intent['verifier']);
            $discovery = match (true) {
                $group => $this->group->discover($intent, $code, $verifier),
                $intent['ad'] => $this->ads->discover($tool, $code, $verifier, $customer),
                default => $this->google->discover($tool, $code, $verifier),
            };
        } catch (WorkUnavailable $e) {
            return $back->withErrors([$error => $e->getMessage()]);
        }

        // A short-lived, encrypted selection ticket keeps the refresh token
        // out of cookies, URLs and client state. Sharing is fixed before the redirect.
        $selection = Str::random(48);
        unset($intent['verifier'], $intent['state'], $intent['expires_at']);
        Cache::put('agent-tool:'.$selection, Crypt::encrypt($intent + $discovery), now()->addMinutes(10));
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
        // changed while the provider was listing the owner's resources.
        try {
            $this->requireAccess($request, $customer, $pending);
        } catch (HttpException|AuthorizationException) {
            return null;
        }

        if ($pending['tool'] === self::GOOGLE_GROUP) {
            return ['tool' => self::GOOGLE_GROUP, 'selection' => $selection, 'sources' => array_values($pending['sources'])];
        }

        return [
            'tool' => $pending['tool'], 'selection' => $selection, 'resources' => $pending['resources'],
            'insights' => $pending['sharing']['insights'] ?? false, 'funnel' => $pending['sharing']['funnel'] ?? null,
        ];
    }

    private function requireAccess(Request $request, Customer $customer, array $intent): void
    {
        foreach ($intent['tools'] ?? [$intent['tool'] => $intent] as $tool => $snapshot) {
            $this->tools->requireTool($request->user(), $customer, $tool, $snapshot['sharing']['insights'] ?? false,
                ($snapshot['sharing']['recipientIds'] ?? null) === []);
        }
    }

    public function selectGroup(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $input = $request->validate([
            'selection' => 'required|string|size:48', 'write' => 'prohibited',
            'resources' => 'required|array:'.implode(',', array_keys(GoogleReportingAccess::SCOPES)),
            'resources.*' => 'required|string|max:2048',
        ]);
        $pending = $this->pending($request, $customer, $input['selection']);
        if (! $pending || $pending['tool'] !== self::GOOGLE_GROUP) {
            return back()->withErrors(['google_access' => 'Selection expired or access changed. Choose your Google sources again.']);
        }
        $resources = [];
        foreach ($input['resources'] as $tool => $id) {
            $resource = collect($pending['sources'][$tool]['resources'] ?? [])->firstWhere('id', '===', $id);
            if (! $resource) {
                return back()->withErrors(['resources' => 'Choose a listed resource for each selected source.']);
            }
            $resources[$tool] = $resource;
        }
        if (! $this->consume($request, $input['selection'])) {
            return back()->withErrors(['google_access' => 'Selection expired. Choose your Google sources again.']);
        }
        $this->tools->grantGoogleGroup($request->user(), $customer, $resources, $pending);
        if (isset($resources['ga4'])) {
            app(WebsiteCheck::class)->onboarding($customer);
        }

        return redirect()->route('agents.workspace', $customer)->with('success', 'Your selected Google sources are connected.');
    }

    public function cancelGroup(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $selection = $request->validate(['selection' => 'required|string|size:48'])['selection'];
        $pending = $this->ticket($request, $customer, $selection);
        if (($pending['tool'] ?? null) === self::GOOGLE_GROUP) {
            $this->consume($request, $selection);
        }

        return redirect()->route('agents.workspace', $customer);
    }

    private function consume(Request $request, string $selection): bool
    {
        $request->session()->forget(self::SELECTION);

        return Cache::forget('agent-tool:'.$selection);
    }

    public function select(Request $request, Customer $customer, string $tool): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $ad = $request->routeIs('agents.ads.select');
        if ($ad) {
            $request->validate(['write' => 'prohibited']);
        }
        $input = $request->validate(['resource_id' => 'required|string|max:2048', 'selection' => 'required|string|size:48']);
        $pending = $this->pending($request, $customer, $input['selection']);
        $error = $ad ? 'ads_access' : 'google_access';
        if (! $pending || $pending['tool'] !== $tool || $pending['ad'] !== $ad) {
            return back()->withErrors([$error => 'Selection expired. Please reconnect this tool.']);
        }
        $resource = collect($pending['resources'])->firstWhere('id', '===', $input['resource_id']);
        if (! $resource) {
            return back()->withErrors(['resource_id' => 'Choose a resource from the list.']);
        }

        if (! $this->consume($request, $input['selection'])) {
            return back()->withErrors([$error => 'Selection expired. Please reconnect this tool.']);
        }
        if ($ad) {
            $pending['credentials']['account'] = $resource['id'];
            // Only the server's encrypted selection ticket can mark a setup account.
            if ($tool === 'microsoft_ads' && isset($resource['setup_status'])) {
                $pending['credentials']['setup_status'] = $resource['setup_status'];
            }
        }
        $grant = $this->tools->grant($request->user(), $customer, $tool, $resource['id'], $resource['name'],
            $pending['credentials'] + ($pending['sharing'] ?? []), $pending['assignments'], $pending['grant_id']);
        if ($tool === 'ga4') {
            app(WebsiteCheck::class)->onboarding($customer);
        }

        return redirect()->route('agents.workspace', $customer)->with('success', $grant->hire_ids
            ? ($ad ? 'Ad reports shared with the listed agents.' : 'Read-only access granted.')
            : 'Connected to this business. No agents have access yet.');
    }

    private function pending(Request $request, Customer $customer, string $selection): ?array
    {
        $pending = $this->ticket($request, $customer, $selection);

        return $pending && $this->current($customer, $pending) ? $pending : null;
    }

    /** A stale selection still belongs to its owner for cancellation. */
    private function ticket(Request $request, Customer $customer, string $selection): ?array
    {
        if ($request->session()->get(self::SELECTION) !== $selection || ! $request->user()
            || $request->session()->has('impersonate_user_id')) {
            return null;
        }
        $encrypted = Cache::get('agent-tool:'.$selection);
        if (! $encrypted) {
            return null;
        }
        $pending = Crypt::decrypt($encrypted);

        return $pending['customer_id'] === $customer->id && $pending['user_id'] === $request->user()->id ? $pending : null;
    }

    private function current(Customer $customer, array $intent): bool
    {
        $tool = $intent['tool'];
        if ($tool === self::GOOGLE_GROUP) {
            return $customer->website && GoogleReportingAccess::matches($intent['ad'], $intent['user_id'], $intent['client_id'])
                && array_all($intent['tools'], fn ($snapshot, $key) => $this->snapshot($customer, $key, $snapshot['sharing']) === $snapshot);
        }
        $currentClient = $intent['ad']
            ? $customer->website && DirectAdAccess::availableTo($tool, $intent['user_id']) && config("services.agent_ads.$tool.client_id") === $intent['client_id']
            : AgentGoogleClient::matches($intent['client_id']);

        return $currentClient
            && $this->tools->assignmentIds($customer, $intent['tool'], $intent['sharing']['insights'] ?? false) === $intent['assignments']
            && AgentToolGrant::forCustomer($customer)->where('tool', $intent['tool'])->value('id') === $intent['grant_id'];
    }
}
