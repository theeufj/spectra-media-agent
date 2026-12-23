<?php

namespace App\Http\Controllers;

use App\Jobs\SyncAgentDocument;
use App\Models\AgentKnowledgeConnection as Connection;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\Cloud\CloudConnections;
use App\Services\AgentWork\Knowledge\Cloud\CloudFailure;
use App\Services\AgentWork\Knowledge\Cloud\GoogleDrive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class KnowledgeCloudController extends Controller
{
    private const INTENT = 'knowledge_oauth';

    public function __construct(private readonly AgentTools $tools, private readonly CloudConnections $cloud) {}

    public function connect(Request $request, Customer $customer, string $provider): Response
    {
        $owner = $request->user();
        $this->tools->requireOwner($owner, $customer);
        $client = $this->cloud->provider($provider);
        $back = redirect()->route('agents.knowledge.index', $customer);
        if (! $client->configured() || Connection::forCustomer($customer)->where('provider', $provider)->exists()) {
            return $back->withErrors(['cloud' => 'This connection is unavailable or already linked.']);
        }
        if ($provider === 'google') {
            $viewer = app(GoogleDrive::class)->viewer($customer->uuid);
            abort_unless($viewer !== null, 404);
            $this->cloud->connect($owner, $customer, $provider, ['viewer' => $viewer]);

            return $back->with('cloudConnected', $provider);
        }

        $state = Str::random(64);
        $verifier = Str::random(96);
        $request->session()->put(self::INTENT, [
            'user' => $owner->id, 'business' => $customer->id, 'provider' => $provider,
            'hash' => hash('sha256', $state), 'verifier' => encrypt($verifier),
            'client' => config("knowledge_cloud.$provider.client_id"), 'until' => now()->addMinutes(10)->timestamp,
        ]);

        return Inertia::location($client->authorize($state, $verifier));
    }

    public function callback(Request $request, string $provider): RedirectResponse
    {
        $intent = $request->session()->get(self::INTENT);
        $state = $request->query('state');
        $owner = $request->user();
        abort_unless($intent && $intent['user'] === $owner->id && $intent['provider'] === $provider &&
            is_string($state) && hash_equals($intent['hash'], hash('sha256', $state)), 403);
        $request->session()->forget(self::INTENT);
        $business = Customer::findOrFail($intent['business']);
        $this->tools->requireOwner($owner, $business);
        $back = redirect()->route('agents.knowledge.index', $business);
        $code = $request->query('code');
        $client = $this->cloud->provider($provider);
        if ($intent['until'] <= now()->timestamp || $request->has('error') || ! is_string($code) || blank($code)
            || ! $client->configured() || $intent['client'] !== config("knowledge_cloud.$provider.client_id")) {
            return $back->withErrors(['cloud' => 'Connection cancelled or expired. Please reconnect.']);
        }
        abort_unless(Cache::add('knowledge-oauth:'.$intent['hash'], true, now()->addMinutes(10)), 403);
        try {
            $credentials = $client->exchange($code, decrypt($intent['verifier']));
        } catch (Throwable $e) {
            return $back->withErrors(['cloud' => $e instanceof CloudFailure ? $e->getMessage() : 'Could not connect. Please try again.']);
        }
        try {
            $this->cloud->connect($owner, $business, $provider, $credentials);
        } catch (ValidationException $e) {
            return $back->withErrors($e->errors());
        }

        return $back->with('cloudConnected', $provider);
    }

    public function browse(Request $request, Customer $customer, Connection $connection): JsonResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($connection->customer_id === $customer->id && $connection->user_id === $request->user()->id, 404);
        $this->authorize('view', $connection);
        $data = $request->validate(['query' => 'nullable|string|max:150', 'cursor' => 'nullable|string|max:24576', 'folder' => 'nullable|string|max:5000']);
        try {
            return response()->json($this->cloud->browse($connection, $data))->header('Cache-Control', 'private, no-store');
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['cloud' => $e instanceof CloudFailure ? $e->getMessage() : 'Could not list documents. Please try again.']);
        }
    }

    public function refresh(Request $request, Customer $customer, AgentKnowledgeSource $source): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($source->customer_id === $customer->id && $source->user_id === $request->user()->id && $source->cloud_connection_id, 404);
        $this->authorize('update', $source);
        $data = $request->validate(['version' => 'required|integer|min:1']);
        if ((int) $data['version'] !== $source->version) {
            throw ValidationException::withMessages(['cloud' => 'The source changed. Refresh this page and retry.']);
        }
        SyncAgentDocument::dispatch($customer->id, $source->id, $source->version)->afterCommit();

        return redirect()->route('agents.knowledge.index', $customer)->with('success', 'Document sync requested.');
    }

    public function disconnect(Request $request, Customer $customer, Connection $connection): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        abort_unless($connection->customer_id === $customer->id, 404);
        $this->authorize('delete', $connection);
        DB::transaction(function () use ($customer, $connection, $request) {
            $this->tools->requireOwner($request->user(), Customer::lockForUpdate()->findOrFail($customer->id));
            // Cloud sources only store local passages. Both FK cascades are atomic.
            Connection::forCustomer($customer)->whereKey($connection->id)->delete();
        });

        return redirect()->route('agents.knowledge.index', $customer)->with('success', 'Service disconnected and its linked documents removed.');
    }
}
