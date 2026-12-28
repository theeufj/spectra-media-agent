<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\AgentWork\Mcp\ClientRedirect;
use App\Services\AgentWork\Mcp\Connections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Passport\Bridge\User as Subject;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/** The only OAuth resource is the selected agent workspace. No general user/API token is issued. */
final class AgentMcpOAuthController extends Controller
{
    private const AUTH_METHODS = ['none', 'client_secret_post', 'client_secret_basic'];

    public function resource(): JsonResponse
    {
        return response()->json([
            'resource' => route('mcp.agents'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => Connections::SCOPES,
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function metadata(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_response_iss_parameter_supported' => true,
            'authorization_endpoint' => route('agents.mcp.authorize'),
            'registration_endpoint' => route('mcp.register'),
            'token_endpoint' => route('mcp.token'),
            'token_endpoint_auth_methods_supported' => self::AUTH_METHODS,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => Connections::SCOPES,
        ]);
    }

    public function register(Request $request, ClientRepository $clients): JsonResponse
    {
        // Do not trust app names, links or domain prefixes supplied by a client.
        $uris = $request->json('redirect_uris');
        $name = ClientRedirect::registrationName($uris);
        if (! $request->isJson() || ! $name) {
            return $this->error('invalid_redirect_uri');
        }
        $method = $request->json('token_endpoint_auth_method', 'none');
        $grants = $request->json('grant_types', ['authorization_code']);
        $scope = $this->normaliseScope($request->json('scope'));
        if (! in_array($method, self::AUTH_METHODS, true) || $scope === null
            || $request->json('response_types', ['code']) !== ['code']
            || ! is_array($grants) || ! in_array('authorization_code', $grants, true)
            || ! collect($grants)->every(fn ($grant) => in_array($grant, ['authorization_code', 'refresh_token'], true))) {
            return $this->error('invalid_client_metadata');
        }
        $client = $clients->createAuthorizationCodeGrantClient(
            $name, $uris, confidential: $method !== 'none',
        );

        return response()->json([
            'client_id' => $client->id, 'client_name' => $name,
            'token_endpoint_auth_method' => $method, 'grant_types' => $client->grant_types,
            'response_types' => ['code'], 'redirect_uris' => $uris,
            'scope' => $scope,
            ...($client->plainSecret ? ['client_secret' => $client->plainSecret, 'client_secret_expires_at' => 0] : []),
        ], 201);
    }

    public function consent(Request $request, ServerRequestInterface $psr, AuthorizationServer $server, Connections $connections): \Inertia\Response|JsonResponse
    {
        abort_if($request->session()->has('impersonate_user_id') || $request->user()->banned_at, 403);
        $params = $request->only(['client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge_method', 'code_challenge', 'resource']);
        if (! $this->validResource($params['resource'] ?? null)) {
            return $this->error('invalid_target');
        }
        $params['scope'] = $this->normaliseScope($params['scope'] ?? null);
        if ($params['scope'] === null) {
            return $this->error('invalid_scope');
        }
        $name = ClientRedirect::name($params['redirect_uri'] ?? null);
        if (! $name || ($params['response_type'] ?? null) !== 'code'
            || ($params['code_challenge_method'] ?? null) !== 'S256' || ! is_string($params['code_challenge'] ?? null)
            || ! preg_match('/^[a-zA-Z0-9_-]{43}$/D', $params['code_challenge'])
            || ! is_string($params['client_id'] ?? null) || ! Str::isUuid($params['client_id'])
            || ! is_string($params['state'] ?? null) || strlen($params['state']) > 2048) {
            return $this->error('invalid_request');
        }
        try {
            $server->validateAuthorizationRequest($psr->withQueryParams($params));
        } catch (OAuthServerException $e) {
            return $this->error($e->getErrorType());
        }
        $id = Str::random(48);
        $request->session()->put('agent_mcp_consent', [
            'id' => $id, 'params' => $params, 'user' => $request->user()->id, 'until' => now()->addMinutes(10)->timestamp,
        ]);
        Inertia::encryptHistory();

        $requested = explode(' ', $params['scope']);

        return Inertia::render('Agents/AuthorizeConnection', [
            'requestId' => $id, 'action' => route('agents.mcp.decide'), 'client' => $name,
            'redirectUri' => $params['redirect_uri'],
            'investigationRequested' => in_array(Connections::INVESTIGATE_SCOPE, $requested, true),
            'creativeRequested' => in_array(Connections::CREATIVE_SCOPE, $requested, true),
            'businesses' => $connections->businesses($request->user()),
        ]);
    }

    public function decide(Request $request, ServerRequestInterface $psr, ResponseInterface $response, AuthorizationServer $server, Connections $connections): Response
    {
        $owner = $request->user();
        abort_if($request->session()->has('impersonate_user_id') || $owner->banned_at, 403);
        $pending = $request->session()->get('agent_mcp_consent');
        abort_unless($pending && $pending['id'] === $request->input('request_id') && $pending['user'] === $owner->id
            && $pending['until'] > now()->timestamp, 419);
        $request->session()->forget('agent_mcp_consent');
        $params = $pending['params'];
        if ($request->input('decision') === 'deny') {
            return Inertia::location($params['redirect_uri'].'?'.http_build_query([
                'error' => 'access_denied', 'state' => $params['state'], 'iss' => url('/'),
            ]));
        }

        $requested = explode(' ', $params['scope']);
        $investigationRequested = in_array(Connections::INVESTIGATE_SCOPE, $requested, true);
        $creativeRequested = in_array(Connections::CREATIVE_SCOPE, $requested, true);
        $input = $request->validate([
            'decision' => 'required|in:allow', 'business' => 'required|uuid',
            'agents' => 'required|array|list|min:1|max:10', 'agents.*' => 'required|uuid|distinct:strict',
            'can_investigate' => $investigationRequested ? 'sometimes|boolean' : 'prohibited',
            'can_create' => $creativeRequested ? 'sometimes|boolean' : 'prohibited',
        ]);
        // Both optional scopes require an explicit client request and an independent owner opt-in.
        $canInvestigate = $investigationRequested && ($input['can_investigate'] ?? false);
        $canCreate = $creativeRequested && ($input['can_create'] ?? false);
        $params['scope'] = implode(' ', Connections::scopes($canInvestigate, $canCreate));

        // Only the server-side, session-bound request determines the client,
        // callback, state and PKCE challenge. Revalidate it on approval.
        try {
            $auth = $server->validateAuthorizationRequest($psr->withMethod('GET')->withQueryParams($params)->withParsedBody([]));
            $redirect = DB::transaction(function () use ($auth, $owner, $input, $connections, $server, $response, $canInvestigate, $canCreate) {
                $business = Customer::where('uuid', $input['business'])->firstOrFail();
                $grant = $connections->grant($owner, $business, $auth->getClient()->getIdentifier(), $input['agents'], $canInvestigate, $canCreate);
                $auth->setUser(new Subject($grant->uuid));
                $auth->setAuthorizationApproved(true);
                $location = $server->completeAuthorizationRequest($auth, $response)->getHeaderLine('Location');
                Log::info('Agent connection approved', ['connection' => $grant->uuid, 'count' => count($grant->assignments), 'can_investigate' => $canInvestigate, 'can_create' => $canCreate]);

                // RFC 9207 binds the callback to the issuer advertised at discovery.
                return $location.'&'.http_build_query(['iss' => url('/')]);
            });
        } catch (OAuthServerException $e) {
            return $this->error($e->getErrorType());
        }

        return Inertia::location($redirect);
    }

    public function token(Request $request, ServerRequestInterface $psr, ResponseInterface $response, AuthorizationServer $server, Connections $connections): JsonResponse
    {
        $data = (array) $psr->getParsedBody();
        if ($request->query() || ! in_array($data['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true)) {
            return $this->error('unsupported_grant_type');
        }
        if (! $this->validResource($data['resource'] ?? null)) {
            return $this->error('invalid_target');
        }
        // Omitted refresh scopes retain the existing grant. Normalize the order
        // of explicitly supplied scopes before the OAuth server validates them.
        if (isset($data['scope'])) {
            $data['scope'] = $this->normaliseScope($data['scope']);
            if ($data['scope'] === null) {
                return $this->error('invalid_scope');
            }
            $psr = $psr->withParsedBody($data);
        }

        $clientId = $data['client_id'] ?? $request->getUser();
        if (! is_string($clientId) || ! Str::isUuid($clientId) || ($request->getUser() && $request->getUser() !== $clientId)) {
            return $this->error('invalid_client');
        }

        try {
            return DB::transaction(function () use ($clientId, $server, $psr, $response, $connections) {
                // Serialize code redemption and refresh-token rotation for this client.
                if (! Client::whereKey($clientId)->where('revoked', false)->lockForUpdate()->first()) {
                    return $this->error('invalid_client');
                }
                $issued = $server->respondToAccessTokenRequest($psr, $response);
                $body = json_decode((string) $issued->getBody(), true, flags: JSON_THROW_ON_ERROR);
                // Ownership and revocation can change between consent and exchange,
                // or during the lifetime of a rotating refresh token.
                $grant = $connections->authenticate($psr->withHeader('Authorization', 'Bearer '.$body['access_token']));
                if (! $grant) {
                    throw OAuthServerException::invalidGrant();
                }
                $body['scope'] = implode(' ', Connections::scopes($grant->can_investigate, $grant->can_create));

                return response()->json($body)->header('Pragma', 'no-cache');
            });
        } catch (OAuthServerException $e) {
            return $this->error($e->getErrorType());
        }
    }

    private function normaliseScope(mixed $scope): ?string
    {
        if ($scope === null) {
            return Connections::SCOPE;
        }
        if (! is_string($scope)) {
            return null;
        }
        $requested = explode(' ', $scope);
        $ordered = array_intersect(Connections::SCOPES, $requested);
        // Unknown, empty and repeated scopes are invalid. Read access is always required.
        if (! in_array(Connections::SCOPE, $ordered, true) || count($ordered) !== count($requested)) {
            return null;
        }

        return implode(' ', $ordered);
    }

    private function validResource(mixed $target): bool
    {
        // Some clients omit the resource. These tokens have only
        // one possible audience and no other application route accepts them.
        return $target === null || $target === route('mcp.agents');
    }

    private function error(string $code): JsonResponse
    {
        return response()->json(['error' => $code], 400);
    }
}
