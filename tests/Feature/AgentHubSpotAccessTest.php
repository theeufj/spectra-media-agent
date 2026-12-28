<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\HubSpotAccess;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AgentHubSpotAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://api.hubapi.com/oauth/2026-03/token';

    private const DEALS = 'https://api.hubapi.com/crm/v3/objects/deals/search';

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_work.enabled' => true,
            'services.agent_hubspot.client_id' => 'hub-client',
            'services.agent_hubspot.client_secret' => 'hub-client-secret',
        ]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['reporting_analyst', 'conversion_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->post(route('agents.setup', $this->business), ['website' => 'https://1.1.1.1', 'timezone' => 'Australia/Sydney'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
    }

    private function start(array $sharing = []): string
    {
        if (empty($sharing['insights'])) {
            $sharing['recipientIds'] = app(AgentTools::class)->recipientIds($this->business, 'hubspot');
        }
        $response = $this->post(route('agents.hubspot.start', $this->business), $sharing + ['scope' => 'crm.objects.deals.write']);
        $url = $response->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://app.hubspot.com/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame('hub-client', $params['client_id']);
        $this->assertSame('oauth crm.objects.deals.read', $params['scope']);
        $this->assertSame(route('agents.hubspot.callback'), $params['redirect_uri']);
        $this->assertStringNotContainsString('hub-client-secret', $url);
        $this->assertSame(64, strlen($params['state']));

        return $params['state'];
    }

    private function callbackUrl(string $state): string
    {
        return route('agents.hubspot.callback', ['state' => $state, 'code' => 'one-use-code']);
    }

    private function tokens(array $override = []): array
    {
        return $override + [
            'access_token' => 'fixture-access', 'refresh_token' => 'fixture-refresh', 'expires_in' => 1800,
            'hub_id' => 12345678, 'scopes' => ['crm.objects.deals.read', 'oauth'], 'token_type' => 'bearer',
        ];
    }

    private function comparison(): array
    {
        $tool = collect(app(AgentTools::class)->checklist($this->business, $this->owner))->sole('key', 'hubspot');
        $this->assertSame(now('Australia/Sydney')->subWeek()->toDateString(), $tool['comparison']['start']);

        return ['connection' => $tool['connection'], 'timezone' => $this->business->timezone, 'end' => $tool['comparison']['end']];
    }

    public function test_private_comparison_refreshes_oauth_and_uses_report_window_without_sharing_or_sending(): void
    {
        $this->business->agentHires()->update(['status' => 'paused']);
        Mail::fake();
        Http::fake([
            self::TOKEN => Http::sequence()->push($this->tokens())->push($this->tokens(['access_token' => 'refreshed'])),
            self::DEALS => Http::response(['total' => 11, 'results' => [['name' => 'private-deal']]]),
        ]);
        $this->get($this->callbackUrl($this->start()))->assertSessionHasNoErrors();
        $this->travel(31)->minutes();
        $url = route('agents.hubspot.compare', $this->business);
        $data = $this->comparison();
        $this->post($url, ['expected' => 11] + $data)->assertStatus(415)->assertSessionMissing('_old_input');
        $this->postJson($url, ['expected' => 11] + $data)->assertOk()->assertExactJson(['actual' => 11, 'difference' => 0])
            ->assertDontSee('private-deal')->assertDontSee('refreshed');
        $this->postJson($url, ['expected' => 13] + $data)->assertOk()->assertExactJson(['actual' => 11, 'difference' => -2]);
        $today = today('Australia/Sydney');
        Http::assertSent(fn (Request $req) => $req->url() === self::DEALS && $req->hasHeader('Authorization', 'Bearer refreshed')
            && $req['limit'] === 1 && $req['properties'] === ['dealstage']
            && $req['filterGroups'][0]['filters'] === [
                ['propertyName' => 'hs_is_closed_won', 'operator' => 'EQ', 'value' => 'true'],
                ['propertyName' => 'closedate', 'operator' => 'GTE', 'value' => (string) $today->copy()->subWeek()->getTimestampMs()],
                ['propertyName' => 'closedate', 'operator' => 'LT', 'value' => (string) $today->getTimestampMs()],
            ]);
        $this->assertSame([], AgentToolGrant::forCustomer($this->business)->sole()->hire_ids);
        Http::assertSentCount(5);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_private_token_comparison_rejects_stale_dates_other_owners_errors_and_a_revoked_connection(): void
    {
        config(['services.agent_hubspot.client_secret' => null]);
        Mail::fake();
        $this->business->agentHires()->update(['status' => 'paused']);
        Http::fake([self::DEALS => Http::sequence()->push(['total' => 0])->push(['total' => 0])
            ->push(['total' => 0, 'error' => 'private detail'])->pushResponse(function () {
                AgentToolGrant::forCustomer($this->business)->where('tool', 'hubspot')->delete();

                return Http::response(['total' => 1234]);
            })]);
        $this->post(route('agents.tools.share', [$this->business, 'hubspot']), [
            'tool_token' => 'fixture-private', 'consent' => true, 'recipientIds' => [],
        ])->assertSessionHasNoErrors();
        $url = route('agents.hubspot.compare', $this->business);
        $data = ['expected' => 0] + $this->comparison();
        $this->postJson($url, $data)->assertOk()->assertExactJson(['actual' => 0, 'difference' => 0]);
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->postJson($url, $data)->assertJsonValidationErrors('connection');
        $this->actingAs($this->owner)->postJson($url, ['end' => '2021-01-01'] + $data)->assertJsonValidationErrors('end');
        $this->postJson($url, ['write' => true] + $data)->assertJsonValidationErrors('write');
        Http::assertSentCount(2);
        $this->postJson($url, $data)->assertJsonValidationErrors('hubspot')->assertDontSee('private detail');
        $this->postJson($url, $data)->assertJsonValidationErrors('connection')->assertDontSee('1234');
        Http::assertSentCount(4);
        Mail::assertNothingOutgoing();
        Queue::assertNothingPushed();
    }

    public function test_read_only_oauth_validates_deals_before_granting_both_assignments_and_prevents_replay(): void
    {
        Http::fake([self::TOKEN => Http::response($this->tokens()), self::DEALS => Http::response(['total' => 11])]);
        $callback = $this->callbackUrl($this->start()).'&insights=1';
        $this->get($callback)->assertRedirect(route('agents.workspace', $this->business))->assertSessionHasNoErrors()
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertSessionMissing('agent_hubspot_consent');
        $grant = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame('12345678', $grant->resource_id);
        $this->assertSame('hubspot', $grant->tool);
        $this->assertSame($this->owner->id, $grant->user_id);
        $this->assertCount(2, $grant->hire_ids);
        $this->assertArrayNotHasKey('insights', $grant->credentials);
        $this->assertTrue(HubSpotAccess::currentClient($grant));
        $this->assertStringNotContainsString('fixture-refresh', $grant->getRawOriginal('credentials'));
        $this->assertStringNotContainsString('fixture-access', json_encode($grant));
        $this->assertStringNotContainsString('hub-client-secret', json_encode($grant->credentials));
        $this->assertStringNotContainsString('fixture-access', json_encode(session()->all()));
        $this->get($callback)->assertForbidden();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r->method() === 'POST'
            && $r->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
            && $r['client_id'] === 'hub-client' && $r['client_secret'] === 'hub-client-secret'
            && $r['code'] === 'one-use-code' && $r['grant_type'] === 'authorization_code'
            && $r['redirect_uri'] === route('agents.hubspot.callback'));
        Queue::assertPushed(RunAgentWork::class, 2);
        foreach ($this->business->agentHires as $hire) {
            $item = $hire->workItems()->sole();
            (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
            $this->assertSame('completed', $item->refresh()->status);
            $metrics = $item->events()->where('event', 'completed')->sole()->evidence['metrics'];
            $this->assertSame('11', (string) collect($metrics)->firstWhere('label', 'HubSpot won deals')['value']);
        }
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => $r->url() === self::DEALS && $r->hasHeader('Authorization', 'Bearer fixture-access'));
    }

    public function test_only_the_owner_can_connect_hubspot_with_all_agents_paused_and_no_agent_receives_access(): void
    {
        $this->business->agentHires()->update(['status' => 'paused']);
        $url = route('agents.hubspot.start', $this->business);
        $this->post($url)->assertNotFound();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, ['recipientIds' => []])->assertNotFound();
        $this->actingAs($this->owner);
        Http::fake([self::TOKEN => Http::response($this->tokens()), self::DEALS => Http::response(['total' => 0])]);
        $this->get($this->callbackUrl($this->start()))->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
        $grant = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame('hubspot', $grant->tool);
        $this->assertSame([], $grant->hire_ids);
        $this->assertArrayNotHasKey('insights', $grant->credentials);
        $this->assertArrayNotHasKey('recipientIds', $grant->credentials);
        foreach ($this->business->agentHires()->get() as $hire) {
            $this->assertSame('paused', $hire->status);
            $this->assertSame([], app(AgentTools::class)->forHire($hire, $this->business));
            $this->assertFalse($hire->workItems()->exists());
        }
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_an_assignment_during_hubspot_sign_in_cannot_expand_a_saved_connection_with_no_recipients(): void
    {
        $this->business->agentHires()->delete();
        Http::fake([self::TOKEN => Http::response($this->tokens()), self::DEALS => Http::response(['total' => 0])]);
        $this->get($this->callbackUrl($this->start()))->assertSessionHasNoErrors();
        $original = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame([], $original->hire_ids);
        $state = $this->start();
        app(WorkspaceInvitations::class)->addAgent($this->business, 'reporting_analyst');
        $this->get($this->callbackUrl($state))->assertSessionHasErrors('hubspot_access');
        $this->assertTrue($original->is(AgentToolGrant::forCustomer($this->business)->sole()));
        $this->assertSame([], $original->refresh()->hire_ids);
        $hire = $this->business->agentHires()->sole();
        $this->assertSame('pending', $hire->status);
        $this->assertSame([], app(AgentTools::class)->forHire($hire, $this->business));
        Http::assertSentCount(2);
        Queue::assertNothingPushed();
    }

    public function test_hubspot_requires_the_recipients_shown_before_leaving_the_workspace(): void
    {
        $url = route('agents.hubspot.start', $this->business);
        $this->post($url, ['recipientIds' => [$this->business->agentHires()->firstOrFail()->uuid]])
            ->assertSessionHasErrors('recipientIds')->assertSessionMissing('agent_hubspot_consent');
        Http::assertNothingSent();
    }

    public function test_hubspot_rechecks_expanded_recipients_before_exchanging_the_code(): void
    {
        Http::fake();
        $this->business->agentHires()->where('role', 'conversion_manager')->update(['role' => 'competitor_analyst']);
        $sharing = ['insights' => true, 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all()];
        $state = $this->start($sharing);
        $this->business->agentHires()->where('role', 'competitor_analyst')->update(['status' => 'paused']);
        $this->get($this->callbackUrl($state))->assertSessionHasErrors('hubspot_access');
        $this->post(route('agents.hubspot.start', $this->business), $sharing)->assertSessionHasErrors('insights');
        Http::assertNothingSent();
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
    }

    public function test_callback_requires_original_session_current_owner_and_unexpired_intent(): void
    {
        Http::fake();
        $state = $this->start();
        $this->get($this->callbackUrl('another-state'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->callbackUrl($state))->assertForbidden();
        $this->actingAs($this->owner);
        $this->travel(11)->minutes();
        $this->get($this->callbackUrl($state))->assertRedirect(route('agents.workspace', $this->business))
            ->assertSessionHasErrors('hubspot_access');
        $this->get($this->callbackUrl($state))->assertForbidden();
        $this->get(route('agents.hubspot.callback', ['state' => $this->start(), 'error' => 'access_denied']))
            ->assertSessionHasErrors('hubspot_access');
        $this->business->users()->updateExistingPivot($this->owner, ['role' => 'member']);
        $this->post(route('agents.hubspot.start', $this->business))->assertNotFound();
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_an_assignment_or_client_change_cancels_consent_before_exchanging_a_code(): void
    {
        Http::fake();
        $state = $this->start();
        $this->business->agentHires()->where('role', 'conversion_manager')->update(['status' => 'paused']);
        $this->get($this->callbackUrl($state))->assertSessionHasErrors('hubspot_access');
        $state = $this->start();
        config(['services.agent_hubspot.client_id' => 'replacement']);
        $this->get($this->callbackUrl($state))->assertSessionHasErrors('hubspot_access');
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_replacement_grants_survive_stale_consent_and_private_tokens_do_not_require_oauth(): void
    {
        Http::fake([self::DEALS => Http::response(['total' => 0])]);
        $state = $this->start();
        $this->post(route('agents.tools.share', [$this->business, 'hubspot']), [
            'tool_token' => 'fixture-private', 'consent' => true,
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'hubspot'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->callbackUrl($state))->assertSessionHasErrors('hubspot_access');
        config(['services.agent_hubspot.client_secret' => null]);
        $this->assertFalse(HubSpotAccess::configured());
        $this->post(route('agents.hubspot.start', $this->business))->assertSessionHasErrors('hubspot_access');
        $grant = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertTrue(HubSpotAccess::currentClient($grant));
        $this->assertSame('fixture-private', app(HubSpotAccess::class)->token($grant));
        Http::assertSentCount(1);
    }

    public function test_invalid_scope_missing_refresh_token_and_inaccessible_deals_never_create_grants(): void
    {
        Http::fake([
            self::TOKEN => Http::sequence()
                ->push($this->tokens(['scopes' => ['crm.objects.deals.read', 'crm.objects.deals.write']]))
                ->push($this->tokens(['scopes' => ['oauth']]))
                ->push($this->tokens(['refresh_token' => '']))
                ->push($this->tokens()),
            self::DEALS => Http::response(['message' => 'private API error'], 403),
        ]);
        foreach (range(1, 4) as $_) {
            $this->get($this->callbackUrl($this->start()))->assertSessionHasErrors('hubspot_access');
            $this->assertStringNotContainsString('private API error', json_encode(session()->all()));
            $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        }
        Http::assertSentCount(5);
        Queue::assertNothingPushed();
    }

    public function test_refresh_rotates_tokens_once_for_stale_workers_and_rejects_another_portal(): void
    {
        $this->business->agentHires()->where('role', 'conversion_manager')->update(['role' => 'competitor_analyst']);
        $this->business->agentHires()->where('role', 'reporting_analyst')->update(['status' => 'paused']);
        $only = $this->business->agentHires()->where('role', 'competitor_analyst')->sole();
        $this->post(route('agents.hubspot.start', $this->business))->assertNotFound();
        Http::fake([
            self::TOKEN => Http::sequence()->push($this->tokens())
                ->push($this->tokens(['access_token' => 'new-access', 'refresh_token' => 'new-refresh']))
                ->push($this->tokens(['hub_id' => 987654])),
            self::DEALS => Http::response(['total' => 1]),
        ]);
        $state = $this->start(['insights' => true, 'insightIds' => [$only->uuid]]);
        $this->get($this->callbackUrl($state).'&insights=0')->assertSessionHasNoErrors();
        $grant = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame([$only->id], $grant->hire_ids);
        $this->assertTrue($grant->credentials['insights']);
        $this->assertArrayNotHasKey('insightIds', $grant->credentials);
        $stale = $grant->fresh();
        $access = app(HubSpotAccess::class);
        $this->assertSame('fixture-access', $access->token($grant));
        $this->travel(31)->minutes();
        $this->assertSame('new-access', $access->token($grant));
        $this->assertSame('new-access', $access->token($stale));
        $this->assertSame('new-refresh', $grant->refresh()->credentials['refresh_token']);
        $this->assertTrue($grant->credentials['insights']);
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === self::TOKEN && $r['grant_type'] === 'refresh_token'
            && $r['refresh_token'] === 'fixture-refresh' && ! isset($r['code']));
        $this->travel(31)->minutes();
        try {
            $access->token($grant);
            $this->fail('A refresh cannot change the selected account.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('hubspot_access', $e->issueCode);
        }
        $this->assertSame('new-refresh', $grant->refresh()->credentials['refresh_token']);
        config(['services.agent_hubspot.client_id' => 'a-different-portal']);
        $this->assertFalse(HubSpotAccess::currentClient($grant));
        $this->expectException(WorkUnavailable::class);
        $access->token($grant);
    }
}
