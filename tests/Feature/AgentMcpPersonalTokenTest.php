<?php

namespace Tests\Feature;

use App\Models\AgentConnection;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class AgentMcpPersonalTokenTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    private string $store;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'passport.private_key' => 'unused', 'passport.public_key' => 'unused']);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'tag_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->store = route('agents.connections.tokens.store', $this->business);
        $this->input = [
            'name' => 'My assistant', 'days' => 7,
            'agents' => [$this->business->agentHires()->where('role', 'seo_auditor')->sole()->uuid],
        ];
    }

    private function issue(): array
    {
        return $this->actingAs($this->owner)->postJson($this->store, $this->input)
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['token', 'uuid', 'expires_at', 'testUrl'])->json();
    }

    private function rpc(?string $token, string $method = 'tools/call', array $params = ['name' => 'list_agents']): TestResponse
    {
        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ], $token ? ['Authorization' => 'Bearer '.$token] : []);
    }

    public function test_plaintext_is_returned_once_only_to_the_json_caller(): void
    {
        $this->freezeSecond();
        $this->actingAs($this->owner)->post($this->store, $this->input)->assertStatus(406);
        $this->postJson($this->store, $this->input, ['X-Inertia' => 'true'])->assertStatus(406);
        $issued = $this->issue();
        $grant = AgentConnection::sole();
        $this->assertNull($grant->client_id);
        $this->assertFalse($grant->can_investigate);
        $this->assertFalse($issued['can_investigate']);
        $this->assertFalse($grant->can_create);
        $this->assertFalse($issued['can_create']);
        $this->assertSame(hash('sha256', $issued['token']), $grant->token_hash);
        $this->assertArrayNotHasKey('token_hash', $grant->toArray());
        $this->assertTrue($grant->expires_at->equalTo(now()->addDays(7)));
        $this->assertDatabaseCount('oauth_clients', 0);
        $this->get(route('agents.connections.index', $this->business))->assertOk()
            ->assertDontSee($issued['token'])->assertDontSee($grant->token_hash)
            ->assertInertia(fn (Assert $page) => $page->where('tokenUrl', $this->store)->has('business.agents', 2)
                ->where('connections.0.type', 'token')->where('connections.0.client', 'My assistant')
                ->where('connections.0.testUrl', $issued['testUrl'])->where('connections.0.agents', ['SEO Auditor']));
    }

    public function test_investigations_are_opt_in_for_one_token_and_only_its_selected_agents(): void
    {
        $this->actingAs($this->owner);
        $this->postJson($this->store, ['scope' => 'agents:read agents:investigate'] + $this->input)->assertUnprocessable();
        $this->postJson($this->store, ['can_investigate' => 'yes'] + $this->input)->assertUnprocessable();
        $first = $this->issue();
        $this->input['can_investigate'] = true;
        $second = $this->issue();
        $this->assertTrue($second['can_investigate']);
        $this->get(route('agents.connections.index', $this->business))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('connections.0.can_investigate', true)
                ->where('connections.0.agents', ['SEO Auditor'])->where('connections.1.can_investigate', false));
        auth()->forgetGuards();
        $this->rpc($second['token'], 'tools/list', [])->assertOk()->assertJsonCount(7, 'result.tools');
        $this->rpc($first['token'], 'tools/list', [])->assertOk()->assertJsonCount(5, 'result.tools');
        Queue::assertNothingPushed();
    }

    public function test_personal_token_studio_access_requires_the_approved_producer_to_be_eligible_now(): void
    {
        $this->actingAs($this->owner);
        $input = ['can_create' => true] + $this->input;
        $this->postJson($this->store, $input)->assertUnprocessable()->assertJsonValidationErrors('can_create');
        app(WorkspaceInvitations::class)->addAgent($this->business, 'ad_creative_producer');
        $producer = $this->business->agentHires()->where('role', 'ad_creative_producer')->sole();
        $input['agents'] = [$producer->uuid];
        $this->postJson($this->store, $input)->assertUnprocessable()->assertJsonValidationErrors('can_create');
        $this->post(route('agents.setup', $this->business), ['website' => '1.1.1.1/shop', 'timezone' => 'UTC'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $issued = $this->postJson($this->store, $input)->assertCreated()
            ->assertJsonPath('can_create', true)->assertJsonPath('can_investigate', false)->json();
        $grant = AgentConnection::sole();
        $this->assertTrue(app(Connections::class)->creativeHire($grant)->is($producer));
        $producer->forceFill(['status' => 'paused'])->save();
        $this->assertNull(app(Connections::class)->creativeHire($grant));
        $this->postJson($this->store, $input)->assertUnprocessable()->assertJsonValidationErrors('can_create');
        auth()->forgetGuards();
        $this->rpc($issued['token'], 'tools/list', [])->assertOk()->assertJsonCount(5, 'result.tools');
    }

    public function test_only_fresh_successful_agent_lists_advance_the_test_for_that_token(): void
    {
        $first = $this->issue();
        $other = $this->issue();
        $token = $first['token'];
        $excluded = $this->business->agentHires()->where('role', 'tag_manager')->sole()->uuid;
        $this->rpc(null)->assertUnauthorized();
        $this->rpc('sts_mcp_'.str_repeat('a', 64))->assertUnauthorized();
        auth()->forgetGuards();
        $this->rpc($token, 'tools/list', [])->assertOk()->assertJsonCount(5, 'result.tools');
        $this->rpc($token, 'tools/call', ['name' => 'get_latest_report', 'arguments' => ['agent_uuid' => $excluded]])
            ->assertJsonPath('result.isError', true);
        $this->rpc($token, 'tools/call', ['name' => 'list_agents', 'arguments' => ['customer_id' => 1]])
            ->assertJsonPath('result.isError', true);
        $this->assertGuest();
        $this->actingAs($this->owner)->getJson($first['testUrl'])->assertExactJson(['revision' => 0, 'agents' => ['SEO Auditor']]);

        $this->assertDatabaseMissing('agent_connections', ['customer_id' => $this->business->id, 'list_revision' => 1]);
        $this->assertFalse(\App\Models\AgentConnection::forCustomer($this->business)->whereNotNull('last_listed_at')->exists());
        foreach ([1, 2] as $revision) {
            $this->rpc($token)->assertOk()->assertJsonCount(1, 'result.structuredContent.agents')
                ->assertJsonPath('result.structuredContent.agents.0.agent_uuid', $this->input['agents'][0]);
            $this->getJson($first['testUrl'])->assertJsonPath('revision', $revision);
        }
        $this->getJson($other['testUrl'])->assertJsonPath('revision', 0);
        $listed = \App\Models\AgentConnection::forCustomer($this->business)->whereNotNull('last_listed_at')->sole();
        $this->assertSame(2, $listed->list_revision);
        $this->assertNotNull($listed->last_listed_at);
        $this->assertTrue($listed->last_listed_at->isToday());
        $this->business->agentHires()->where('role', 'seo_auditor')->update(['status' => 'cancelled']);
        $this->rpc($token)->assertJsonCount(0, 'result.structuredContent.agents');
        $this->getJson($first['testUrl'])->assertExactJson(['revision' => 2, 'agents' => []]);
        Queue::assertNothingPushed();
    }

    public function test_tokens_stop_working_on_revocation_and_expiry(): void
    {
        $first = $this->issue();
        $other = $this->issue();
        $grant = AgentConnection::where('uuid', $first['uuid'])->sole();
        $this->delete(route('agents.connections.destroy', [$this->business, $grant]))->assertRedirect();
        $this->assertNull($grant->refresh()->token_hash);
        $this->rpc($first['token'])->assertUnauthorized();
        $this->getJson($first['testUrl'])->assertNotFound();
        $this->rpc($other['token'])->assertOk();
        $this->travel(7)->days();
        $this->rpc($other['token'])->assertUnauthorized();
        $this->getJson($other['testUrl'])->assertNotFound();
    }

    public function test_invalid_or_write_access_requests_never_issue_tokens(): void
    {
        $this->actingAs($this->owner);
        foreach ([
            ['name' => "bad\nname"], ['days' => 365], ['agents' => []],
            ['agents' => array_fill(0, 2, $this->input['agents'][0])], ['scope' => 'agents:write'],
        ] as $bad) {
            $this->postJson($this->store, $bad + $this->input)->assertUnprocessable();
        }
        $this->assertDatabaseCount('agent_connections', 0);
    }

    public function test_selection_and_test_status_are_bound_to_the_business_and_token_creator(): void
    {
        $other = app(WorkspaceInvitations::class)->create('second@example.com', ['seo_auditor']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        $foreign = $other->agentHires()->sole()->uuid;
        $this->actingAs($this->owner)->postJson($this->store, ['agents' => [$foreign]] + $this->input)->assertNotFound();
        $issued = $this->issue();
        $this->getJson(route('agents.connections.test', [$other, $issued['uuid']]))->assertNotFound();
        $coOwner = User::factory()->create();
        $this->business->users()->attach($coOwner, ['role' => 'owner']);
        $this->actingAs($coOwner)->getJson($issued['testUrl'])->assertNotFound();
    }

    public function test_only_invited_workspace_owners_can_issue_and_keep_using_tokens(): void
    {
        $this->postJson($this->store, $this->input)->assertUnauthorized();
        $issued = $this->issue();
        $this->withSession(['impersonate_user_id' => 1])->postJson($this->store, $this->input)->assertForbidden();
        $this->flushSession();
        $this->business->forceFill(['agent_invite_only' => false])->save();
        $this->postJson($this->store, $this->input)->assertNotFound();
        $this->rpc($issued['token'])->assertUnauthorized();
        $this->business->forceFill(['agent_invite_only' => true])->save();
        $this->business->users()->updateExistingPivot($this->owner->id, ['role' => 'member']);
        $this->postJson($this->store, $this->input)->assertNotFound();
        $this->getJson($issued['testUrl'])->assertNotFound();
        $this->rpc($issued['token'])->assertUnauthorized();
    }
}
