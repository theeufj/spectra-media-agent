<?php

namespace Tests\Feature;

use App\Models\AgentConnection;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class AgentMcpConnectionTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private User $owner;

    private string $client;

    private string $callback = 'https://claude.ai/api/mcp/auth_callback';

    private string $recipient = 'Claude';

    private string $verifier;

    private static array $keys;

    protected function setUp(): void
    {
        parent::setUp();
        if (! isset(self::$keys)) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $private);
            self::$keys = ['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($key)['key']];
        }
        config(self::$keys + ['agent_work.enabled' => true]);
        Mail::fake();
        $this->business = app(WorkspaceInvitations::class)->create('owner@example.com', array_keys(config('agent_work.roles')));
        $this->owner = User::factory()->create(['email' => 'owner@example.com']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->verifier = Str::random(64);
    }

    private function register(string $method = 'none'): array
    {
        $data = $this->postJson('/mcp/register', [
            'client_name' => 'Untrusted label',
            'redirect_uris' => [$this->callback],
            'token_endpoint_auth_method' => $method,
        ])->assertCreated()->assertJsonPath('client_name', $this->recipient)->json();
        $this->client = $data['client_id'];

        return $data;
    }

    private function params(): array
    {
        return [
            'client_id' => $this->client, 'redirect_uri' => $this->callback,
            'response_type' => 'code', 'scope' => Connections::SCOPE, 'state' => 'state-with+symbols=/',
            'resource' => url('/mcp'), 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
        ];
    }

    private function consent(string $scope = Connections::SCOPE): string
    {
        $page = $this->actingAs($this->owner)->get('/mcp/authorize?'.http_build_query(['scope' => $scope] + $this->params()))
            ->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page->component('Agents/AuthorizeConnection')
                ->where('investigationRequested', in_array(Connections::INVESTIGATE_SCOPE, explode(' ', $scope), true))
                ->where('creativeRequested', in_array(Connections::CREATIVE_SCOPE, explode(' ', $scope), true))
                ->where('client', $this->recipient)->where('redirectUri', $this->callback)->has('businesses.0.agents')->missing('businesses.0.id'));

        return $page->inertiaProps('requestId');
    }

    private function code(?array $agents = null, ?Customer $business = null, string $scope = Connections::SCOPE, ?bool $canInvestigate = null, ?bool $canCreate = null): string
    {
        $business ??= $this->business;
        $id = $this->consent($scope);
        $result = $this->post('/mcp/authorize', [
            ...($canCreate === null ? [] : ['can_create' => $canCreate]),
            ...($canInvestigate === null ? [] : ['can_investigate' => $canInvestigate]),
            'request_id' => $id, 'decision' => 'allow', 'business' => $business->uuid,
            'agents' => $agents ?? $business->agentHires()->pluck('uuid')->all(),
            'redirect_uri' => 'https://forged.invalid', 'state' => 'replaced',
        ], ['X-Inertia' => 'true'])->assertStatus(409);
        $location = $result->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith($this->callback.'?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame($this->params()['state'], $query['state']);
        $this->assertSame(url('/'), $query['iss']);

        return $query['code'];
    }

    private function exchange(string $code, array $override = []): TestResponse
    {
        return $this->post('/mcp/token', $override + [
            'client_id' => $this->client, 'redirect_uri' => $this->callback,
            'code' => $code, 'grant_type' => 'authorization_code', 'code_verifier' => $this->verifier,
            'resource' => url('/mcp'),
        ]);
    }

    private function rpc(string $token, string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream']);
    }

    private function tool(string $token, string $name, array $args = []): TestResponse
    {
        return $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $args]);
    }

    public function test_discovery_consent_and_read_only_claude_session(): void
    {
        $this->postJson('/mcp', ['id' => 1, 'jsonrpc' => '2.0', 'method' => 'initialize'])
            ->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', url('/mcp'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('authorization_response_iss_parameter_supported', true)
            ->assertJsonPath('authorization_endpoint', url('/mcp/authorize'))->assertJsonPath('token_endpoint', url('/mcp/token'));
        $this->register();
        $this->actingAs($this->owner)->get(route('agents.workspace', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('connectionsUrl', route('agents.connections.index', $this->business)));
        $token = $this->exchange($this->code())->assertOk()->assertJsonPath('scope', Connections::SCOPE)->json('access_token');
        $this->rpc($token, 'initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']])
            ->assertOk()->assertJsonPath('result.serverInfo.name', 'SiteToSpend agents');
        $tools = $this->rpc($token, 'tools/list')->assertOk()->assertJsonCount(5, 'result.tools')->json('result.tools');
        $this->assertEqualsCanonicalizing(['list_agents', 'get_agent_capabilities', 'get_work_history', 'get_latest_report', 'get_report'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
            $this->assertFalse($tool['annotations']['destructiveHint']);
        }
        $url = route('agents.connections.test', [$this->business, AgentConnection::sole()]);
        $this->getJson($url)->assertOk()->assertJsonPath('revision', 0)->assertJsonCount(10, 'agents');
        $this->tool($token, 'list_agents')->assertOk()->assertJsonCount(10, 'result.structuredContent.agents');
        $this->getJson($url)->assertOk()->assertJsonPath('revision', 1);
    }

    public function test_investigation_scope_requires_both_client_request_and_owner_opt_in_and_survives_refresh(): void
    {
        $scope = 'agents:read agents:investigate';
        foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-authorization-server'] as $endpoint) {
            $this->getJson($endpoint)->assertOk()->assertJsonPath('scopes_supported', ['agents:read', 'agents:investigate', 'agents:creative']);
        }
        $this->client = $this->postJson('/mcp/register', ['redirect_uris' => [$this->callback], 'scope' => $scope])
            ->assertCreated()->assertJsonPath('scope', $scope)->json('client_id');
        $agent = $this->business->agentHires()->firstOrFail();
        $tokens = $this->exchange($this->code([$agent->uuid], scope: 'agents:investigate agents:read', canInvestigate: true))
            ->assertOk()->assertJsonPath('scope', $scope)->json();
        $grant = AgentConnection::sole();
        $this->assertTrue($grant->can_investigate);
        $this->assertSame([$agent->uuid => $agent->role], $grant->assignments);
        $this->get(route('agents.connections.index', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('connections.0.can_investigate', true));
        auth()->forgetGuards();
        $fresh = $this->refreshToken($tokens['refresh_token'])->assertOk()->assertJsonPath('scope', $scope)->json();
        $this->rpc($tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->rpc($fresh['access_token'], 'tools/list')->assertOk()->assertJsonCount(7, 'result.tools');
        $grant->forceFill(['can_investigate' => false])->save();
        $this->rpc($fresh['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($fresh['refresh_token'])->assertBadRequest();
        Queue::assertNothingPushed();
    }

    public function test_studio_opt_in_is_independent_and_bound_to_the_selected_producer_across_refresh(): void
    {
        $this->register();
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $producer = $this->business->refresh()->agentHires()->where('role', 'ad_creative_producer')->sole();
        $other = $this->business->agentHires()->where('role', 'tag_manager')->sole();
        $scope = 'agents:creative agents:read';
        $this->postJson('/mcp/authorize', [
            'request_id' => $this->consent($scope), 'decision' => 'allow', 'business' => $this->business->uuid,
            'agents' => [$other->uuid], 'can_create' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('can_create');
        $this->assertDatabaseCount('agent_connections', 0);

        $tokens = $this->exchange($this->code([$producer->uuid], scope: $scope, canCreate: true))
            ->assertOk()->assertJsonPath('scope', 'agents:read agents:creative')->json();
        $grant = AgentConnection::sole();
        $this->assertTrue($grant->can_create);
        $this->assertFalse($grant->can_investigate);
        $this->assertTrue(app(Connections::class)->creativeHire($grant)->is($producer));
        $this->get(route('agents.connections.index', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('connections.0.can_create', true)
                ->where('business.agents', fn ($agents) => $agents->where('studio', true)->pluck('uuid')->all() === [$producer->uuid]));
        auth()->forgetGuards();
        $fresh = $this->refreshToken($tokens['refresh_token'])->assertOk()->assertJsonPath('scope', 'agents:read agents:creative')->json();
        $this->rpc($fresh['access_token'], 'tools/list')->assertOk();
        $grant->forceFill(['can_create' => false])->save();
        $this->rpc($fresh['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($fresh['refresh_token'])->assertBadRequest();
    }

    public function test_requesting_both_scopes_never_adds_creative_access_without_consent(): void
    {
        $this->register();
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $scope = 'agents:creative agents:investigate agents:read';
        foreach ([false, null] as $approval) {
            $code = $this->code(scope: $scope, canInvestigate: true, canCreate: $approval);
            $tokens = $this->exchange($code, ['scope' => $scope])
                ->assertOk()->assertJsonPath('scope', 'agents:read agents:investigate')->json();
            $this->assertFalse(AgentConnection::latest('id')->firstOrFail()->can_create);
            $this->post('/mcp/token', [
                'grant_type' => 'refresh_token', 'client_id' => $this->client,
                'refresh_token' => $tokens['refresh_token'], 'scope' => $scope,
            ])->assertBadRequest()->assertJsonPath('error', 'invalid_scope');
            $this->rpc($tokens['access_token'], 'tools/list')->assertOk()->assertJsonCount(7, 'result.tools');
        }
        $code = $this->code(scope: $scope, canInvestigate: true, canCreate: true);
        $tokens = $this->exchange($code)->assertOk()->assertJsonPath('scope', 'agents:read agents:investigate agents:creative')->json();
        $this->refreshToken($tokens['refresh_token'])->assertOk()->assertJsonPath('scope', 'agents:read agents:investigate agents:creative');
    }

    public function test_approved_oauth_client_can_ask_and_follow_an_investigation_across_refresh(): void
    {
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->register();
        $tags = $this->business->agentHires()->where('role', 'tag_manager')->sole();
        $code = $this->code([$tags->uuid], scope: 'agents:read agents:investigate', canInvestigate: true);
        $tokens = $this->exchange($code)->assertOk()->json();
        auth()->forgetGuards();
        $tools = collect($this->rpc($tokens['access_token'], 'tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        $this->tool($tokens['access_token'], 'list_agents')->assertJsonPath('result.structuredContent.investigation_tools', [
            'ask_marketing_manager', 'get_marketing_investigation',
        ]);
        $ask = $tools['ask_marketing_manager'];
        $get = $tools['get_marketing_investigation'];
        $this->assertFalse($ask['annotations']['readOnlyHint']);
        $this->assertFalse($ask['annotations']['destructiveHint']);
        $this->assertTrue($ask['annotations']['openWorldHint']);
        $this->assertTrue($get['annotations']['readOnlyHint']);
        $this->assertFalse($get['annotations']['openWorldHint']);
        $this->assertSame(['question'], $ask['inputSchema']['required']);
        $this->assertSame(['investigation_uuid'], $get['inputSchema']['required']);
        foreach ([$ask, $get] as $tool) {
            $this->assertSame(['agents:read', 'agents:investigate'], $tool['securitySchemes'][0]['scopes']);
            $this->assertSame($tool['securitySchemes'], $tool['_meta']['securitySchemes']);
            $this->assertFalse($tool['inputSchema']['additionalProperties']);
        }
        $args = ['question' => 'Why are conversions falling despite higher traffic?'];
        $start = $this->tool($tokens['access_token'], $ask['name'], $args)
            ->assertOk()->assertJsonPath('result.structuredContent.goal', 'conversion')
            ->assertJsonCount(1, 'result.structuredContent.tasks')
            ->assertJsonPath('result.structuredContent.tasks.0.agent_uuid', $tags->uuid)
            ->json('result.structuredContent');
        $next = $start['next_call'];
        $fresh = $this->refreshToken($tokens['refresh_token'])->assertOk()->json('access_token');
        $this->tool($tokens['access_token'], $next['name'], $next['arguments'])->assertUnauthorized();
        Sleep::fake();
        try {
            $this->tool($fresh, $next['name'], $next['arguments'])->assertOk()
                ->assertJsonPath('result.structuredContent.investigation_uuid', $start['investigation_uuid'])
                ->assertJsonPath('result.structuredContent.status', 'running');
            Sleep::assertSleptTimes(3);
        } finally {
            Sleep::fake(false);
        }
    }

    public function test_an_unchecked_or_missing_investigation_consent_cannot_be_upgraded_by_the_client(): void
    {
        $this->register();
        $scope = 'agents:read agents:investigate';
        foreach ([null, false] as $approval) {
            $tokens = $this->exchange($this->code(scope: $scope, canInvestigate: $approval), ['scope' => $scope])
                ->assertOk()->assertJsonPath('scope', 'agents:read')->json();
            $this->assertFalse(AgentConnection::latest('id')->firstOrFail()->can_investigate);
            $this->post('/mcp/token', [
                'grant_type' => 'refresh_token', 'client_id' => $this->client,
                'refresh_token' => $tokens['refresh_token'], 'scope' => $scope,
            ])->assertBadRequest()->assertJsonPath('error', 'invalid_scope');
            $fresh = $this->refreshToken($tokens['refresh_token'])->assertOk()->assertJsonPath('scope', 'agents:read')->json();
            $this->rpc($fresh['access_token'], 'tools/list')->assertOk()->assertJsonCount(5, 'result.tools');
            $this->tool($fresh['access_token'], 'ask_marketing_manager', ['question' => 'Why are visits down?'])
                ->assertJsonPath('error.code', -32602);
            AgentConnection::latest('id')->firstOrFail()->forceFill(['can_investigate' => true])->save();
            $this->rpc($fresh['access_token'], 'tools/list')->assertUnauthorized();
        }
        Queue::assertNothingPushed();
    }

    public function test_consent_cannot_add_investigations_to_a_read_only_request_or_omit_read_scope(): void
    {
        $this->register();
        $this->actingAs($this->owner);
        foreach (['agents:investigate', 'agents:creative', 'agents:read agents:creative agents:creative', 'agents:read agents:investigate agents:write', 'agents:read agents:read'] as $scope) {
            $this->postJson('/mcp/register', ['redirect_uris' => [$this->callback], 'scope' => $scope])->assertBadRequest();
            $this->get('/mcp/authorize?'.http_build_query(['scope' => $scope] + $this->params()))
                ->assertBadRequest()->assertJsonPath('error', 'invalid_scope');
        }
        $id = $this->consent();
        $this->postJson('/mcp/authorize', [
            'request_id' => $id, 'business' => $this->business->uuid, 'decision' => 'allow',
            'agents' => $this->business->agentHires()->pluck('uuid')->all(),
            'can_investigate' => true, 'can_create' => true, 'scope' => 'agents:read agents:investigate agents:creative',
        ])->assertUnprocessable()->assertJsonValidationErrors(['can_investigate', 'can_create']);
        $this->assertDatabaseCount('agent_connections', 0);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_generic_clients_register_with_a_callback_identity_and_cannot_swap_recipients(): void
    {
        $this->actingAs($this->owner);
        foreach ([
            'https://assistant.example.org/oauth/complete' => 'assistant.example.org',
            'http://127.0.0.1:45301/callback' => '127.0.0.1',
            'http://[::1]:8172/callback' => '[::1]',
            'http://localhost:3000/return' => 'localhost',
            'https://chatgpt.com/connector/oauth/specific_123-456' => 'ChatGPT',
        ] as $callback => $recipient) {
            $this->callback = $callback;
            $this->recipient = $recipient;
            $this->register();
            $this->get('/mcp/authorize?'.http_build_query(['redirect_uri' => 'https://other.example.org/login'] + $this->params()))
                ->assertBadRequest();
            $token = $this->exchange($this->code())->assertOk()->json('access_token');
            $this->tool($token, 'list_agents')->assertOk()->assertJsonCount(10, 'result.structuredContent.agents');
            $this->get(route('agents.connections.index', $this->business))
                ->assertInertia(fn (Assert $page) => $page->where('connections.0.client', $recipient));
        }
    }

    public function test_editor_registration_supports_its_exact_callback_set_and_displays_the_real_recipient(): void
    {
        $uris = ['https://vscode.dev/redirect', 'http://127.0.0.1:33418/', 'https://insiders.vscode.dev/redirect', 'http://127.0.0.1/'];
        $this->postJson('/mcp/register', ['redirect_uris' => [...$uris, 'https://other.example.org/']])->assertBadRequest();
        $this->postJson('/mcp/register', ['redirect_uris' => array_replace($uris, ['https://other.example.org/'])])->assertBadRequest();
        $this->client = $this->postJson('/mcp/register', ['redirect_uris' => $uris])
            ->assertCreated()->assertJsonPath('client_name', 'vscode.dev / 127.0.0.1')->json('client_id');

        foreach (['https://vscode.dev/redirect' => 'vscode.dev', 'http://127.0.0.1:35000/' => '127.0.0.1'] as $uri => $recipient) {
            $this->callback = $uri;
            $this->recipient = $recipient;
            $token = $this->exchange($this->code())->assertOk()->json('access_token');
            $this->tool($token, 'list_agents')->assertOk()->assertJsonCount(10, 'result.structuredContent.agents');
        }
    }

    public function test_callback_registration_rejects_unsafe_destinations_and_mixed_recipients(): void
    {
        foreach ([
            ['http://assistant.example.com/callback'], ['https://chatgpt.com@evil.example/callback'],
            ['https://example.com/callback#fragment'], ['https://example.com/callback?state=fake'],
            ['https://chatgpt.com/something-else'], ['https://*.example.org/callback'],
            ['https://one.example.com/return', 'https://two.example.com/return'],
            ['javascript:alert(1)'], [[]],
        ] as $invalid) {
            $this->postJson('/mcp/register', ['redirect_uris' => $invalid])
                ->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
        }
    }

    public function test_failed_paid_media_run_flags_the_previous_report_until_a_new_success(): void
    {
        $this->register();
        $hire = $this->business->agentHires()->where('role', 'paid_media_manager')->sole();
        $run = fn (string $status) => $hire->workItems()->create([
            'customer_id' => $hire->customer_id, 'action' => 'review', 'status' => $status,
            'trigger' => 'manual', 'request_key' => (string) Str::uuid(), 'scope_version' => 1,
            'target' => 'https://example.com', 'deadline_at' => now()->addDay(),
        ]);
        $original = $run('completed');
        $original->record('completed', null, ['title' => 'Previous review']);
        $failed = $run('failed');
        $when = now()->startOfSecond();
        $failed->forceFill(['finished_at' => $when, 'failure' => ['message' => 'private-error']])->save();

        $token = $this->exchange($this->code([$hire->uuid]))->assertOk()->json('access_token');
        auth()->forgetGuards();
        $args = ['agent_uuid' => $hire->uuid];
        $work = $this->tool($token, 'get_latest_report', $args)->assertOk()->assertDontSee('private-error')
            ->assertJsonPath('result.structuredContent.report.title', 'Previous review')
            ->assertJsonPath('result.structuredContent.work.work_uuid', $original->uuid)
            ->assertJsonPath('result.structuredContent.work.status', 'completed')
            ->assertJsonPath('result.structuredContent.work.outdated', true)
            ->assertJsonPath('result.structuredContent.work.outdated_reason', 'newer_run_failed')
            ->assertJsonPath('result.structuredContent.work.failed_work_uuid', $failed->uuid)
            ->assertJsonPath('result.structuredContent.work.failed_at', $when->toIso8601ZuluString())
            ->json('result.structuredContent.work');
        $this->tool($token, 'get_report', $args + ['work_uuid' => $original->uuid])->assertOk()
            ->assertJsonPath('result.structuredContent.work', $work);
        $this->tool($token, 'get_work_history', $args + ['before' => $failed->uuid])->assertOk()
            ->assertJsonPath('result.structuredContent.items.0', $work);

        $fresh = $run('completed');
        $fresh->record('completed', null, ['title' => 'No ad activity']);
        $this->tool($token, 'get_latest_report', $args)->assertOk()
            ->assertJsonPath('result.structuredContent.work.work_uuid', $fresh->uuid)
            ->assertJsonPath('result.structuredContent.work.outdated', false)
            ->assertJsonMissingPath('result.structuredContent.work.failed_work_uuid')
            ->assertJsonMissingPath('result.structuredContent.work.outdated_reason');
        $this->tool($token, 'get_work_history', $args)->assertOk()->assertDontSee('private-error')
            ->assertJsonPath('result.structuredContent.items.0.outdated', false)
            ->assertJsonPath('result.structuredContent.items.1.status', 'failed')
            ->assertJsonPath('result.structuredContent.items.1.outdated', false)
            ->assertJsonPath('result.structuredContent.items.2', $work);
    }

    public function test_chatgpt_reads_only_selected_agents_history_and_public_reports_without_a_session(): void
    {
        $this->callback = 'https://chatgpt.com/connector_platform_oauth_redirect';
        $this->recipient = 'ChatGPT';
        $this->withHeader('Origin', 'https://chatgpt.com');
        $this->register();
        $hires = $this->business->agentHires()->orderBy('id')->get();
        $hires->first()->forceFill(['status' => 'paused'])->save();
        foreach ($hires as $hire) {
            $item = $hire->workItems()->create([
                'customer_id' => $this->business->id, 'action' => app(AgentCatalogue::class)->role($hire->role)->actions()[0],
                'status' => 'completed', 'trigger' => 'manual', 'request_key' => (string) Str::uuid(),
                'scope_version' => 1, 'target' => 'https://example.com/?token=secret', 'deadline_at' => now()->addDay(),
            ]);
            $item->record('completed', null, [
                'title' => 'Result for '.$hire->role, 'summary' => 'Summary', 'knowledge_guidance' => 'private-guidance',
                'knowledge_sources' => [['title' => 'private-knowledge']], 'metrics' => [['label' => 'Total', 'value' => 42]],
                'findings' => [['title' => 'Finding', 'detail' => 'An observation', 'internal' => 'private-note']],
            ]);
        }
        $token = $this->exchange($this->code())->assertOk()->json('access_token');
        $single = $this->exchange($this->code([$hires->last()->uuid]))->assertOk()->json('access_token');
        auth()->forgetGuards();
        $this->assertGuest();
        foreach ($hires as $hire) {
            $args = ['agent_uuid' => $hire->uuid];
            $this->tool($token, 'get_agent_capabilities', $args)->assertOk()->assertJsonPath('result.structuredContent.read_only', true);
            $history = $this->tool($token, 'get_work_history', $args)->assertOk()
                ->assertJsonPath('result.structuredContent.items.0.status', 'completed')->assertDontSee('secret');
            $work = $history->json('result.structuredContent.items.0.work_uuid');
            $this->tool($token, 'get_latest_report', $args)->assertOk()
                ->assertJsonPath('result.structuredContent.report.title', 'Result for '.$hire->role)
                ->assertDontSee('private-');
            $this->tool($token, 'get_report', $args + ['work_uuid' => $work])->assertOk()
                ->assertJsonPath('result.structuredContent.report.findings.0.detail', 'An observation')->assertDontSee('private-');
        }
        $this->tool($single, 'list_agents')->assertJsonCount(1, 'result.structuredContent.agents');
        $this->tool($single, 'get_latest_report', ['agent_uuid' => $hires->first()->uuid])->assertJsonPath('result.isError', true);
        $this->tool($single, 'get_report', ['agent_uuid' => $hires->last()->uuid, 'work_uuid' => $hires->first()->workItems()->sole()->uuid])
            ->assertJsonPath('result.isError', true)->assertDontSee('Result for');
        $this->tool($token, 'get_work_history', ['agent_uuid' => $hires->first()->uuid, 'limit' => 500])
            ->assertJsonPath('result.isError', true);
        $this->tool($single, 'list_agents', ['customer_id' => $this->business->id])->assertJsonPath('result.isError', true);
        $this->tool($single, 'run_agent')->assertJsonPath('error.code', -32602);
        $this->tool($single, 'approve')->assertJsonPath('error.code', -32602);
        $this->tool($single, 'search_business_knowledge')->assertJsonPath('error.code', -32602);
        $hires->last()->forceFill(['status' => 'cancelled'])->save();
        $this->tool($single, 'list_agents')->assertJsonCount(0, 'result.structuredContent.agents');
        $this->assertDatabaseCount('agent_work_items', 10);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_revocation_disables_bearer_refresh_and_unredeemed_codes_only_for_this_business(): void
    {
        $this->register();
        $other = app(WorkspaceInvitations::class)->create('other@example.com', ['seo_auditor']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        $first = $this->exchange($this->code())->assertOk()->json();
        $otherToken = $this->exchange($this->code(null, $other))->assertOk()->json('access_token');
        $this->tool($otherToken, 'list_agents')->assertJsonCount(1, 'result.structuredContent.agents');
        $this->tool($first['access_token'], 'get_latest_report', ['agent_uuid' => $other->agentHires()->sole()->uuid])
            ->assertJsonPath('result.isError', true);
        $grant = AgentConnection::forCustomer($this->business)->sole();
        $this->get(route('agents.connections.index', $this->business))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Agents/Connections')->where('endpoint', url('/mcp'))
                ->has('connections', 1)->has('connections.0.agents', 10)->where('connections.0.uuid', $grant->uuid)
                ->whereNot('connections.0.last_used_at', null)->missing('connections.0.client_id'));
        $this->delete(route('agents.connections.destroy', [$other, $grant]))->assertNotFound();
        $this->delete(route('agents.connections.destroy', [$this->business, $grant]))->assertRedirect();
        $this->rpc($first['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($first['refresh_token'])->assertBadRequest();
        $this->rpc($otherToken, 'tools/list')->assertOk();
        $code = $this->code();
        $unredeemed = AgentConnection::forCustomer($this->business)->whereNull('revoked_at')->sole();
        $this->delete(route('agents.connections.destroy', [$this->business, $unredeemed]))->assertRedirect();
        $this->exchange($code)->assertBadRequest();
    }

    private function refreshToken(string $token): TestResponse
    {
        return $this->post('/mcp/token', ['grant_type' => 'refresh_token', 'client_id' => $this->client, 'refresh_token' => $token]);
    }

    public function test_pkce_single_use_codes_resource_binding_and_rotating_tokens(): void
    {
        $this->register();
        $code = $this->code();
        $this->exchange($code, ['resource' => 'https://different.invalid/mcp'])->assertBadRequest();
        $this->exchange($code, ['code_verifier' => Str::random(64)])->assertBadRequest();
        $this->exchange($code, ['redirect_uri' => 'https://different.invalid'])->assertBadRequest();
        $tokens = $this->exchange($code)->assertOk()->json();
        $this->exchange($code)->assertBadRequest();
        $fresh = $this->refreshToken($tokens['refresh_token'])->assertOk()->json();
        $this->assertNotSame($tokens['access_token'], $fresh['access_token']);
        $this->rpc($tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($tokens['refresh_token'])->assertBadRequest();
        $this->rpc($fresh['access_token'], 'tools/list')->assertOk();
        AgentConnection::sole()->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->rpc($fresh['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($fresh['refresh_token'])->assertBadRequest();
    }

    public function test_denial_is_final_and_untrusted_clients_scopes_and_callback_urls_are_rejected(): void
    {
        $this->postJson('/mcp/register', ['redirect_uris' => [$this->callback.'.invalid']])->assertBadRequest();
        $this->postJson('/mcp/register', ['redirect_uris' => [$this->callback, 'http://localhost/test']])->assertBadRequest();
        $this->register();
        $url = '/mcp/authorize?'.http_build_query($this->params());
        $this->get($url)->assertRedirect(route('login'));
        $this->actingAs($this->owner);
        foreach ([
            ['redirect_uri' => 'https://claude.ai.invalid/callback'], ['scope' => 'agents:write'],
            ['resource' => 'https://other.invalid/mcp'], ['code_challenge_method' => 'plain'],
            ['client_id' => (string) Str::uuid()], ['code_challenge' => ''],
        ] as $invalid) {
            $this->get('/mcp/authorize?'.http_build_query($invalid + $this->params()))->assertBadRequest();
        }
        $id = $this->consent();
        $this->post('/mcp/authorize', ['decision' => 'deny', 'request_id' => $id])
            ->assertRedirect($this->callback.'?'.http_build_query(['error' => 'access_denied', 'state' => $this->params()['state'], 'iss' => url('/')]));
        $this->post('/mcp/authorize', ['decision' => 'allow', 'request_id' => $id])->assertStatus(419);
        $this->assertDatabaseCount('agent_connections', 0);
        $this->assertDatabaseCount('oauth_auth_codes', 0);
        $this->post('/mcp/token', ['grant_type' => 'client_credentials', 'client_id' => $this->client])->assertBadRequest();
        $this->post('/mcp/token', ['grant_type' => 'password', 'client_id' => $this->client])->assertBadRequest();
    }

    public function test_owner_membership_is_checked_again_on_every_request_and_on_refresh(): void
    {
        $this->register();
        $other = app(WorkspaceInvitations::class)->create('other@example.com', ['seo_auditor']);
        $foreignAgent = $other->agentHires()->sole()->uuid;
        $id = $this->consent();
        $this->post('/mcp/authorize', [
            'decision' => 'allow', 'request_id' => $id, 'business' => $this->business->uuid, 'agents' => [$foreignAgent],
        ])->assertNotFound();
        $tokens = $this->exchange($this->code())->assertOk()->json();
        $grant = AgentConnection::sole();
        $this->business->users()->updateExistingPivot($this->owner->id, ['role' => 'member']);
        $this->get(route('agents.connections.index', $this->business))->assertNotFound();
        $this->delete(route('agents.connections.destroy', [$this->business, $grant]))->assertNotFound();
        auth()->forgetGuards();
        $this->rpc($tokens['access_token'], 'tools/list')->assertUnauthorized();
        $this->refreshToken($tokens['refresh_token'])->assertBadRequest();
    }

    public function test_disabling_connector_or_changing_authority_blocks_access_including_impersonation(): void
    {
        $this->register();
        $token = $this->exchange($this->code())->assertOk()->json('access_token');
        $this->postJson('/mcp', ['method' => 'tools/list', 'jsonrpc' => '2.0', 'id' => 1])->assertUnauthorized();
        $this->rpc('invalid', 'tools/list')->assertUnauthorized();
        $this->withSession(['impersonate_user_id' => 1])->get(route('agents.connections.index', $this->business))->assertForbidden();
        $this->get('/mcp/authorize?'.http_build_query($this->params()))->assertForbidden();
        $this->flushSession();
        $this->owner->forceFill(['banned_at' => now()])->save();
        $this->rpc($token, 'tools/list')->assertUnauthorized();
        $this->owner->forceFill(['banned_at' => null])->save();
        $this->business->forceFill(['advertising_enabled' => true])->save();
        $this->rpc($token, 'tools/list')->assertUnauthorized();
        config(['agent_work.enabled' => false]);
        $this->rpc($token, 'tools/list')->assertNotFound();
    }

    public function test_confidential_clients_require_their_registered_secret_even_with_pkce(): void
    {
        $registration = $this->register('client_secret_post');
        $code = $this->code();
        $this->exchange($code)->assertBadRequest();
        $this->exchange($code, ['client_secret' => $registration['client_secret']])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_connector_is_hidden_without_keys_and_wrong_origins_are_rejected(): void
    {
        $this->postJson('/mcp', ['id' => 1, 'method' => 'tools/list', 'jsonrpc' => '2.0'], ['Origin' => 'https://untrusted.invalid'])->assertForbidden();
        $original = Passport::$keyPath;
        Passport::loadKeysFrom(storage_path('framework/testing/no-mcp-keys'));
        try {
            config(['passport.public_key' => null, 'passport.private_key' => null]);
            $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
            $this->actingAs($this->owner)->get(route('agents.workspace', $this->business))->assertInertia(
                fn (Assert $page) => $page->where('connectionsUrl', null)
            );
            $this->get(route('agents.connections.index', $this->business))->assertNotFound();
        } finally {
            Passport::$keyPath = $original;
        }
    }

    public function test_basic_client_auth_and_explicit_approval_can_be_used_without_requesting_extra_scopes(): void
    {
        $client = $this->register('client_secret_basic');
        $code = $this->code();
        $response = $this->post('/mcp/token', [
            'code' => $code, 'grant_type' => 'authorization_code', 'code_verifier' => $this->verifier,
            'redirect_uri' => $this->callback,
        ], ['Authorization' => 'Basic '.base64_encode($client['client_id'].':'.$client['client_secret'])]);
        $response->assertOk()->assertJsonPath('scope', Connections::SCOPE);
    }

    public function test_authorization_is_bound_to_the_approving_owner_and_expires(): void
    {
        $this->register();
        $id = $this->consent();
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $data = ['decision' => 'allow', 'request_id' => $id, 'business' => $this->business->uuid,
            'agents' => $this->business->agentHires()->pluck('uuid')->all()];
        $this->actingAs($other)->post('/mcp/authorize', $data)->assertStatus(419);
        $this->travel(11)->minutes();
        $this->actingAs($this->owner)->post('/mcp/authorize', $data)->assertStatus(419);
        $this->assertDatabaseCount('agent_connections', 0);
    }
}
