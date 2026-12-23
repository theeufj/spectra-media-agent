<?php

namespace Tests\Feature;

use App\Jobs\SyncAgentDocument;
use App\Models\AgentHire;
use App\Models\AgentKnowledgeConnection;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentCloudOAuthTest extends TestCase
{
    use DatabaseTransactions;

    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/drive/';

    private const MICROSOFT = 'https://login.microsoftonline.com/common/oauth2/v2.0/';

    private const NOTION = 'https://api.notion.com/v1/';

    private const ITEM = '4477043e-30a1-49f5-b226-97a63c819802';

    private const FIRST = 'The sandstone workshop opens on Mondays.';

    private const SECOND = 'The sandstone workshop now opens on Saturdays.';

    private User $owner;

    private Customer $business;

    private AgentHire $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        config(['agent_work.enabled' => true]);
        foreach (['onedrive', 'notion'] as $provider) {
            config(['knowledge_cloud.'.$provider => [
                'client_id' => $provider.'-client', 'client_secret' => 'private-secret',
                'redirect_uri' => route('agents.knowledge.cloud.callback', $provider),
            ]]);
        }
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['reporting_analyst', 'conversion_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), ['website' => 'https://1.1.1.1', 'timezone' => 'UTC'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->agent = $this->business->refresh()->agentHires()->where('role', 'reporting_analyst')->sole();
    }

    private function start(string $provider): string
    {
        $response = $this->post(route('agents.knowledge.cloud.connect', [$this->business, $provider]),
            ['scope' => 'Files.ReadWrite.All'], ['X-Inertia' => 'true'])->assertStatus(409)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $url = $response->headers->get('X-Inertia-Location');
        $this->assertStringStartsWith($provider === 'notion' ? self::NOTION.'oauth/authorize?' : self::MICROSOFT.'authorize?', $url);
        $this->assertStringNotContainsString('private-secret', $url);
        $this->assertStringNotContainsString('Files.ReadWrite', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $this->assertSame($provider.'-client', $params['client_id']);
        $this->assertSame(route('agents.knowledge.cloud.callback', $provider), $params['redirect_uri']);
        $this->assertSame(64, strlen($params['state']));

        return $params['state'];
    }

    private function callbackUrl(string $provider, string $state, array $params = ['code' => 'use-once']): string
    {
        return route('agents.knowledge.cloud.callback', ['provider' => $provider, 'state' => $state] + $params);
    }

    private function form(string $selection): array
    {
        return ['selection' => $selection, 'enabled' => true, 'roles' => [$this->agent->role],
            'assignments' => [$this->agent->uuid], 'title' => 'Opening hours', 'category' => 'profile', 'semantic' => false];
    }

    private function sync(AgentKnowledgeSource $source): void
    {
        $queue = Queue::getFacadeRoot();
        $this->assertInstanceOf(QueueFake::class, $queue);
        $job = $queue->pushed(SyncAgentDocument::class)->last();
        $this->assertInstanceOf(SyncAgentDocument::class, $job);
        $this->assertSame($this->business->id, $job->customerId);
        $this->assertSame($source->id, $job->sourceId);
        $this->assertSame($source->version, $job->version);
        $this->assertStringNotContainsString(self::ITEM, serialize($job));
        $this->assertStringNotContainsString('private-access', serialize($job));
        Auth::logout();
        app()->call([$job, 'handle']);
        $this->actingAs($this->owner);
        $source->refresh();
    }

    private function fakeService(string $provider): void
    {
        $token = ['access_token' => 'private-access', 'refresh_token' => 'private-refresh', 'token_type' => 'bearer', 'expires_in' => 1800];
        $rotated = ['access_token' => 'new-access', 'refresh_token' => 'new-refresh'];
        if ($provider === 'onedrive') {
            $token['scope'] = 'Files.Read';
            $file = ['id' => self::ITEM, 'name' => 'Opening hours.md', 'file' => ['mimeType' => 'text/markdown']];
            Http::fake([
                self::MICROSOFT.'token' => Http::sequence()->push($token)->push($rotated + $token),
                self::GRAPH.'root/children*' => Http::response(['value' => [$file]]),
                self::GRAPH.'items/'.self::ITEM.'/content' => Http::sequence()
                    ->push('', 302, ['Location' => 'https://tenant.sharepoint.com/file?sig=private'])
                    ->push(self::SECOND),
                'https://tenant.sharepoint.com/file?sig=private' => Http::response(self::FIRST),
                self::GRAPH.'items/'.self::ITEM.'?*' => Http::sequence()->push($file)->push($file)
                    ->push(['error' => 'private-details'], 403),
            ]);
        } else {
            $token += ['bot_id' => '4bd14812-4821-4af4-8c5e-8721bfea38ed', 'workspace_id' => 'af540b4b-19b6-462d-a621-b11f98a2c299'];
            $page = ['object' => 'page', 'id' => self::ITEM, 'in_trash' => false,
                'properties' => ['title' => ['type' => 'title', 'title' => [['plain_text' => 'Opening hours']]]]];
            $markdown = ['object' => 'page_markdown', 'id' => self::ITEM, 'truncated' => false, 'unknown_block_ids' => []];
            Http::fake([
                self::NOTION.'oauth/token' => Http::sequence()->push($token)->push($rotated + $token),
                self::NOTION.'search' => Http::response(['results' => [$page], 'has_more' => false]),
                self::NOTION.'pages/'.self::ITEM => Http::sequence()->push($page)->push($page)
                    ->push(['message' => 'private-details'], 404),
                self::NOTION.'pages/'.self::ITEM.'/markdown' => Http::sequence()
                    ->push(['markdown' => self::FIRST] + $markdown)->push(['markdown' => self::SECOND] + $markdown),
            ]);
        }
    }

    public static function providers(): array
    {
        return [['onedrive'], ['notion']];
    }

    #[DataProvider('providers')]
    public function test_owner_can_authorise_browse_select_refresh_and_revoke_a_single_document(string $provider): void
    {
        $this->fakeService($provider);
        $index = route('agents.knowledge.index', $this->business);
        $callback = $this->callbackUrl($provider, $this->start($provider));
        $this->get($callback)->assertRedirect($index)->assertSessionHasNoErrors()
            ->assertSessionHas('cloudConnected', $provider)->assertSessionMissing('knowledge_oauth')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($callback)->assertForbidden();
        Http::assertSentCount(1);
        $connection = AgentKnowledgeConnection::forCustomer($this->business)->sole();
        $this->assertSame($provider, $connection->provider);
        $this->assertSame($this->owner->id, $connection->user_id);
        $this->assertStringNotContainsString('private-access', $connection->getRawOriginal('credentials'));
        $this->assertArrayNotHasKey('credentials', $connection->toArray());
        $this->get($index)->assertOk()->assertDontSee('private-access')->assertDontSee('private-refresh');
        $listing = $this->postJson(route('agents.knowledge.cloud.browse', [$this->business, $connection]))
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.folder', false)
            ->assertDontSee(self::ITEM)->assertDontSee('private-access');
        $selection = $listing->json('items.0.id');
        $this->assertNotEmpty($selection);
        $import = route('agents.knowledge.cloud.import', [$this->business, $connection]);
        $this->postJson($import, $this->form(self::ITEM))->assertUnprocessable()->assertJsonValidationErrors('cloud');
        $this->postJson($import, ['assignments' => [self::ITEM]] + $this->form($selection))
            ->assertUnprocessable()->assertJsonValidationErrors('roles');
        Queue::assertNotPushed(SyncAgentDocument::class);
        $this->post($import, $this->form($selection))->assertSessionHasNoErrors()->assertRedirect($index);
        Http::assertSentCount(2);
        Queue::assertPushed(SyncAgentDocument::class, 1);
        $source = AgentKnowledgeSource::forCustomer($this->business)->sole();
        $this->assertSame($connection->id, $source->cloud_connection_id);
        $this->assertSame('processing', $source->status);
        $this->assertStringNotContainsString(self::ITEM, $source->getRawOriginal('details'));

        $this->sync($source);
        $this->assertSame('ready', $source->status, $source->error ?? '');
        $this->assertSame('Opening hours.md', $source->filename);
        $this->assertNotNull($source->synced_at);
        $this->assertSame(self::FIRST, $source->chunks()->sole()->content);
        $this->post(route('agents.knowledge.preview', $this->business), ['role' => $this->agent->role, 'query' => 'sandstone'])
            ->assertRedirect($index)->assertSessionHasNoErrors();
        $this->get($index)->assertInertia(fn (Assert $page) => $page->has('preview.results', 1)
            ->where('preview.results.0.uuid', $source->uuid)->where('preview.results.0.excerpt', self::FIRST));
        $other = $this->business->agentHires()->where('role', 'conversion_manager')->sole();
        $knowledge = app(BusinessKnowledge::class);
        $this->assertSame([], $knowledge->resolve($other, 'sandstone')['results']);

        $this->travel(61)->minutes();
        $refresh = route('agents.knowledge.cloud.refresh', [$this->business, $source]);
        $this->post($refresh, ['version' => $source->version])->assertRedirect($index)->assertSessionHasNoErrors();
        Queue::assertPushed(SyncAgentDocument::class, 2);
        $this->sync($source);
        $this->assertSame(2, $source->version);
        $this->assertSame('new-refresh', $connection->refresh()->credentials['refresh_token']);
        $this->assertSame(self::SECOND, $knowledge->resolve($this->agent, 'sandstone')['results'][0]['excerpt']);
        $this->assertSame([], $knowledge->resolve($this->agent, 'Mondays')['results']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r->hasHeader('Authorization', 'Bearer new-access'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET' && ! in_array($r->url(), [
            self::MICROSOFT.'token', self::NOTION.'search', self::NOTION.'oauth/token',
        ], true));

        $this->post($refresh, ['version' => $source->version])->assertRedirect($index);
        $this->sync($source);
        $this->assertSame('failed', $source->status);
        $this->assertFalse($source->chunks()->exists());
        $this->assertSame([], $knowledge->resolve($this->agent, 'sandstone')['results']);
        $this->get($index)->assertDontSee('private-details')->assertDontSee('new-refresh')->assertDontSee(self::ITEM);
        $this->delete(route('agents.knowledge.cloud.disconnect', [$this->business, $connection]))
            ->assertSessionHasNoErrors()->assertRedirect($index);
        $this->assertModelMissing($connection);
        $this->assertModelMissing($source);
    }

    public function test_callback_is_bound_to_the_original_user_provider_client_and_time_window(): void
    {
        $state = $this->start('onedrive');
        $this->get($this->callbackUrl('notion', $state))->assertForbidden();
        $this->get($this->callbackUrl('onedrive', 'wrong-state'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->callbackUrl('onedrive', $state))->assertForbidden();
        $this->actingAs($this->owner);
        config(['knowledge_cloud.onedrive.client_id' => 'replacement-client']);
        $this->get($this->callbackUrl('onedrive', $state))->assertSessionHasErrors('cloud')->assertSessionMissing('knowledge_oauth');

        $expired = $this->callbackUrl('notion', $this->start('notion'));
        $this->travel(11)->minutes();
        $this->get($expired)->assertSessionHasErrors('cloud')->assertSessionMissing('knowledge_oauth');
        $this->assertFalse(AgentKnowledgeConnection::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }

    #[DataProvider('providers')]
    public function test_cancelled_and_failed_exchanges_are_private_and_do_not_grant_access(string $provider): void
    {
        $index = route('agents.knowledge.index', $this->business);
        $denied = $this->callbackUrl($provider, $this->start($provider), ['error' => 'access_denied', 'error_description' => 'sensitive-details']);
        $this->get($denied)->assertRedirect($index)->assertSessionHasErrors('cloud')->assertSessionMissing('knowledge_oauth');
        Http::assertNothingSent();

        Http::fake(['*' => Http::response(['error' => 'invalid_grant', 'error_description' => 'sensitive-details'], 400)]);
        $callback = $this->callbackUrl($provider, $this->start($provider));
        $this->get($callback)->assertRedirect($index)->assertSessionHasErrors('cloud')->assertSessionMissing('knowledge_oauth');
        $this->get($index)->assertDontSee('sensitive-details')->assertDontSee('use-once');
        $this->get($callback)->assertForbidden();
        $this->assertFalse(AgentKnowledgeConnection::forCustomer($this->business)->exists());
        Http::assertSentCount(1);
    }
}
