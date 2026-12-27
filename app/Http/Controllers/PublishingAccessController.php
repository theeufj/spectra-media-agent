<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MetaPublishing;
use App\Services\AgentWork\Execution\PublishingAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class PublishingAccessController extends Controller
{
    private const INTENT = 'content_publishing_auth';

    public function __construct(private readonly PublishingAccess $access, private readonly AgentTools $tools) {}

    public function connect(Request $request, Customer $customer, string $provider): Response
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate([
            'business_portfolio' => $provider === 'meta' ? 'sometimes|boolean' : 'missing',
            'channels' => 'required|array|list|min:1|max:2',
            'channels.*' => ['required', 'string', 'distinct:strict', Rule::in(PublishingAccess::CHANNELS[$provider])],
        ]);
        $client = $this->access->client($provider);
        $portfolio = (bool) ($data['business_portfolio'] ?? false);
        $state = Str::random(64);
        $verifier = Str::random(64);
        $redirect = route('agents.publishing.callback', $provider);
        if (! $client->ready()) {
            return $this->backToStudio($customer, 'Publishing access is unavailable for this provider.');
        }
        try {
            $assignments = $this->access->assignments($customer, $data['channels']);
            $url = $client instanceof MetaPublishing
                ? $client->authorizeUrl($redirect, $state, $data['channels'], $verifier, $portfolio)
                : $client->authorizeUrl($redirect, $state, $data['channels'], $verifier);
        } catch (ExecutionBlocked $e) {
            return $this->backToStudio($customer, $e->getMessage());
        }
        $this->access->clear($request, $customer);
        $request->session()->put(self::INTENT, [
            'user' => $request->user()->id, 'business' => $customer->id, 'hash' => hash('sha256', $state),
            'verifier' => encrypt($verifier), 'provider' => $provider, 'client' => $this->access->clientId($provider),
            'portfolio' => $portfolio, 'assignments' => $assignments, 'redirect' => $redirect, 'until' => now()->addMinutes(10)->timestamp,
        ]);

        return Inertia::location($url);
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $intent = $request->session()->get(self::INTENT);
        $state = $request->query('state');
        abort_unless($intent && $intent['user'] === $request->user()->id && $intent['provider'] === $provider
            && is_string($state) && hash_equals($intent['hash'], hash('sha256', $state)), 403);
        $request->session()->forget(self::INTENT);
        $business = Customer::findOrFail($intent['business']);
        $this->tools->requireOwner($request->user(), $business);
        $code = $request->query('code');
        $client = $this->access->client($provider);
        if (! $client->ready() || $intent['until'] <= now()->timestamp || $request->has('error')
            || ! is_string($code) || blank($code) || strlen($code) > 8192 || $this->access->clientId($provider) !== $intent['client']
            || route('agents.publishing.callback', $provider) !== $intent['redirect']) {
            return $this->backToStudio($business, 'Sign-in cancelled or expired. Reopen publishing access to try again.');
        }
        abort_unless(Cache::add('publishing-auth:'.$intent['hash'], true, now()->addMinutes(10)), 403);
        try {
            $channels = array_keys($intent['assignments']);
            if ($this->access->assignments($business, $channels) !== $intent['assignments']) {
                throw new ExecutionBlocked('An agent assignment changed. Please reconnect.');
            }
            $verifier = decrypt($intent['verifier']);
            $choices = $client instanceof MetaPublishing
                ? $client->choices($intent['redirect'], $code, $channels, $verifier, $intent['portfolio'] ?? false)
                : $client->choices($intent['redirect'], $code, $channels, $verifier);
            $this->access->remember($request, $business, $intent, $choices);
        } catch (Throwable $e) {
            Log::warning('Publishing account discovery failed', ['business' => $business->uuid, 'provider' => $provider, 'type' => $e::class]);

            return $this->backToStudio($business, $e instanceof ExecutionBlocked ? $e->getMessage() : 'Could not retrieve your publishing accounts. Please reconnect.');
        }

        return $this->backToStudio($business);
    }

    public function select(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate(['id' => 'required|uuid', 'choices' => 'required|array|list|min:1|max:2', 'choices.*' => 'required|uuid|distinct:strict']);

        return $this->finish($request, $customer, $data['id'], $data['choices']);
    }

    public function cancel(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate(['id' => 'required|uuid']);

        return $this->finish($request, $customer, $data['id'], []);
    }

    private function finish(Request $request, Customer $business, string $id, array $choices): RedirectResponse
    {
        try {
            $this->access->finish($request, $business, $id, $choices);
        } catch (Throwable $e) {
            Log::warning('Publishing connection not saved', ['business' => $business->uuid, 'type' => $e::class]);

            return $this->backToStudio($business, $e instanceof ExecutionBlocked ? $e->getMessage() : 'Could not connect the selected accounts. Check whether another workspace uses them.');
        }
        if ($choices) {
            Log::info('Publishing access connected', ['business' => $business->uuid, 'channels' => count($choices)]);
        }

        return $this->backToStudio($business);
    }

    public function disconnect(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate(['channel' => ['required', Rule::in(Destinations::SOCIAL)], 'confirm' => 'accepted', 'revision' => 'required|integer|min:1']);
        try {
            $this->access->disconnect($request->user(), $customer, $data['channel'], $data['revision']);
        } catch (ExecutionBlocked $e) {
            return $this->backToStudio($customer, $e->getMessage());
        }
        Log::info('Publishing access disconnected', ['business' => $customer->uuid, 'channel' => $data['channel']]);

        return $this->backToStudio($customer);
    }

    private function backToStudio(Customer $business, ?string $message = null): RedirectResponse
    {
        $back = redirect()->route('agents.content.index', $business);

        return $message === null ? $back : $back->with('publishingError', $message);
    }
}
