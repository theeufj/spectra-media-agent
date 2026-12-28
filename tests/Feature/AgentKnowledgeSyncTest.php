<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Jobs\SyncAgentDocument;
use App\Models\AgentHire;
use App\Models\AgentKnowledgeConnection as Connection;
use App\Models\AgentKnowledgeSource as Source;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\Knowledge\Cloud\CloudConnections;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\AgentWork\ManagedAdRead;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentKnowledgeSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEWER = 'drive-viewer-a@sample-project.iam.gserviceaccount.com';

    private const ITEM = ['id' => 'private-id', 'name' => 'Notes.txt', 'mimeType' => 'text/plain', 'sharedWithMeTime' => '2026-12-01T00:00:00.00Z',
        'trashed' => false, 'capabilities' => ['canEdit' => false, 'canComment' => false, 'canDownload' => true]];

    private Customer $business;

    private User $owner;

    private AgentHire $hire;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, array_keys(config('agent_work.roles')));
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->hire = $this->business->agentHires()->where('role', 'seo_auditor')->sole();
        config(['knowledge_cloud.google.viewers' => [$this->business->uuid => self::VIEWER]]);
        $this->actingAs($this->owner)->post($this->url('connect', 'google'))->assertSessionHasNoErrors()->assertSessionHas('cloudConnected', 'google');
        $this->connection = Connection::forCustomer($this->business)->sole();
        $this->connection->forceFill(['credentials' => ['viewer' => self::VIEWER, 'access_token' => 'private-credential', 'expires_at' => time() + 36000]])->save();
    }

    private function url(string $action, $target = null): string
    {
        return route('agents.knowledge.cloud.'.$action, [$this->business, $target ?? $this->connection]);
    }

    private function select(): string
    {
        $r = $this->postJson($this->url('browse'))->assertOk()->assertJsonPath('items.0.title', 'Notes.txt')
            ->assertDontSee('private-id')->assertDontSee('private-credential');

        return $r->json('items.0.id');
    }

    private function form(bool $enabled = true): array
    {
        return ['title' => 'Brand style', 'category' => 'brand', 'enabled' => $enabled, 'semantic' => false,
            'roles' => $enabled ? [$this->hire->role] : [], 'assignments' => $enabled ? [$this->hire->uuid] : []];
    }

    private function link(bool $enabled = true): Source
    {
        $this->post($this->url('import'), $this->form($enabled) + ['selection' => $this->select()])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.knowledge.index', $this->business));
        $source = Source::forCustomer($this->business)->sole();
        $this->assertSame('processing', $source->status);
        Queue::assertPushed(SyncAgentDocument::class, fn ($job) => $job->sourceId === $source->id && ! str_contains(serialize($job), 'private-'));

        return $source;
    }

    private function sync(Source $source, bool $scheduled = false): void
    {
        app()->call([new SyncAgentDocument($source->customer_id, $source->id, $source->version, $scheduled), 'handle']);
    }

    private function results(string $query = 'orange', ?AgentHire $agent = null): array
    {
        return app(BusinessKnowledge::class)->resolve($agent ?? $this->hire, $query)['results'];
    }

    #[TestWith(['google'])]
    #[TestWith(['onedrive'])]
    #[TestWith(['notion'])]
    public function test_only_shared_agent_receives_amended_document_and_loses_it_when_withdrawn(string $provider): void
    {
        Mail::fake();
        $this->business->forceFill(['website' => 'https://1.1.1.1/shop'])->saveQuietly();
        $tools = app(AgentTools::class);
        $tools->grant($this->owner, $this->business, 'hubspot', 'deals', 'HubSpot', ['token' => 'fixture']);
        $recipient = $this->business->agentHires()->where('role', 'conversion_manager')->sole();
        $other = $this->business->agentHires()->where('role', 'reporting_analyst')->sole();
        $before = 'HubSpot conversion tracking must distinguish phone bookings from website bookings.';
        $after = 'HubSpot conversion tracking must account for cancellations and refunds.';
        $page = ['id' => (string) Str::uuid(), 'object' => 'page', 'properties' => [
            'Name' => ['type' => 'title', 'title' => [['plain_text' => 'Policy']]],
        ]];
        $graph = 'https://graph.microsoft.com/v1.0/me/drive/';
        $file = ['id' => 'private-id', 'name' => 'Policy.txt', 'file' => ['mimeType' => 'text/plain']];
        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/deals/search' => Http::response(['total' => 4]),
            'https://www.googleapis.com/drive/v3/files*' => Http::sequence()
                ->push(['files' => [self::ITEM]])->push(self::ITEM)->push($before)->push(self::ITEM)->push($after),
            $graph.'root/children*' => Http::response(['value' => [$file]]),
            $graph.'items/private-id?*' => Http::response($file),
            $graph.'items/private-id/content' => Http::sequence()->push($before, 200, ['Content-Type' => 'text/plain'])
                ->push($after, 200, ['Content-Type' => 'text/plain']),
            'https://api.notion.com/v1/search' => Http::response(['results' => [$page]]),
            'https://api.notion.com/v1/pages/'.$page['id'] => Http::response($page),
            'https://api.notion.com/v1/pages/'.$page['id'].'/markdown' => Http::sequence()
                ->push(['id' => $page['id'], 'truncated' => false, 'markdown' => $before])
                ->push(['id' => $page['id'], 'truncated' => false, 'markdown' => $after]),
        ]);
        if ($provider !== 'google') {
            config(["knowledge_cloud.$provider.client_id" => 'test-client', "knowledge_cloud.$provider.client_secret" => 'test-secret',
                "knowledge_cloud.$provider.redirect_uri" => 'https://example.org/redirect']);
            app(CloudConnections::class)->connect($this->owner, $this->business, $provider, [
                'client_id' => 'test-client', 'access_token' => 'private-credential', 'expires_at' => time() + 3600,
            ]);
        }
        $connection = Connection::forCustomer($this->business)->where('provider', $provider)->sole();
        $selection = $this->postJson($this->url('browse', $connection))->assertOk()->assertDontSee('private-id')
            ->assertDontSee('private-credential')->assertDontSee($page['id'])->json('items.0.id');
        $this->post($this->url('import', $connection), [
            'title' => 'Conversion rules', 'category' => 'measurement', 'selection' => $selection,
            'enabled' => true, 'roles' => [$recipient->role], 'assignments' => [$recipient->uuid],
        ])->assertSessionHasNoErrors();
        $source = Source::forCustomer($this->business)->sole();
        $run = function (AgentHire $hire): array {
            $item = $hire->workItems()->where('status', 'queued')->sole();
            app()->call([new RunAgentWork($this->business->id, $hire->id, $item->id), 'handle']);
            $this->assertSame('completed', $item->refresh()->status);

            return $item->events()->where('event', 'completed')->sole()->evidence;
        };
        $cited = fn () => $this->get(route('agents.knowledge.index', $this->business))->assertOk()
            ->assertDontSee('private-credential')->viewData('page')['props']['sources'][0]['cloud']['citedRoles'];
        $visible = fn (array $report) => ReportKnowledge::present($report, app(BusinessKnowledge::class)->titles($recipient));
        foreach ([1 => 'Bookings across channels', 2 => 'Final conversion status'] as $version => $title) {
            if ($version === 2) {
                $this->post($this->url('refresh', $source), ['version' => 1])->assertSessionHasNoErrors();
            }
            $this->sync($source);
            $this->assertSame('ready', $source->refresh()->status);
            $this->assertSame($version, $source->version);
            $this->assertSame([], $cited());
            if (isset($report)) {
                $this->assertArrayNotHasKey('knowledge', $visible($report));
                $this->post(route('agents.tools.refresh', [$this->business, 'hubspot']))->assertSessionHasNoErrors();
            }
            $report = $run($recipient);
            $this->assertSame($version, $report['knowledge_sources'][0]['version']);
            $this->assertSame($title, $visible($report)['knowledge']['guidance'][0]['title']);
            $this->assertArrayNotHasKey('knowledge_sources', $run($other));
            $this->assertSame([$recipient->role], $cited());
        }
        $this->delete($this->url('disconnect', $connection))->assertSessionHasNoErrors();
        $this->assertModelMissing($source);
        $this->assertArrayNotHasKey('knowledge', $visible($report));
        $this->post(route('agents.tools.refresh', [$this->business, 'hubspot']))->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('knowledge_sources', $run($recipient));
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET' && ! in_array($r->url(), [
            'https://api.notion.com/v1/search', 'https://api.hubapi.com/crm/v3/objects/deals/search',
        ], true));
        Mail::assertNothingOutgoing();
    }

    public function test_hourly_refresh_is_independent_per_business_idempotent_and_read_only(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])
            ->push(self::ITEM)->push('Use orange on all brand materials.')
            ->push(self::ITEM)->push('Use orange on all brand materials.')
            ->push(self::ITEM)->push('Use pink on all brand materials.')
            ->push([], 403)]);
        $source = $this->link();
        $this->sync($source);
        $this->assertSame('ready', $source->refresh()->status);
        $this->assertSame(1, $source->version);
        $this->assertCount(1, $this->results());
        $this->assertSame([], $this->results('orange', $this->business->agentHires()->where('role', 'tag_manager')->sole()));
        $this->assertStringNotContainsString('private-id', $source->getRawOriginal('details'));
        $this->assertStringNotContainsString('private-credential', $this->connection->getRawOriginal('credentials'));
        $this->get(route('agents.knowledge.index', $this->business))->assertOk()->assertDontSee('private-credential')->assertDontSee('private-id');
        $this->travel(65)->minutes();
        SyncAgentDocument::dispatchDue();
        Queue::assertPushed(SyncAgentDocument::class, fn ($job) => $job->scheduled);
        $this->sync($source, true);
        $this->sync($source, true);
        $this->assertSame(1, $source->refresh()->version);
        Http::assertSentCount(5);
        $this->post($this->url('refresh', $source), ['version' => 1])->assertSessionHasNoErrors();
        $this->sync($source);
        $this->assertSame(2, $source->refresh()->version);
        $this->assertSame([], $this->results());
        $this->assertCount(1, $this->results('pink'));
        $this->sync($source);
        $this->assertSame('failed', $source->refresh()->status);
        $this->assertNull($source->sync_after);
        $this->assertTrue($source->chunks()->doesntExist());
        $this->assertSame([], $this->results('pink'));
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_manager_delegates_to_ten_agents_using_both_current_drive_documents(): void
    {
        $site = 'https://1.1.1.1/shop';
        $rival = 'https://8.8.8.8/shop';
        config(['services.xai.api_key' => null, 'services.openrouter.api_key' => null]);
        $this->business->forceFill(['website' => $site])->saveQuietly();
        $day = now('UTC')->subDay()->toDateString();
        $tools = app(AgentTools::class);
        foreach ([
            'competitor' => [$rival, []],
            'hubspot' => ['deals', ['token' => 'test-read-only']],
            'events' => ['events', ['events_csv' => "source,reference\nprovider,a\nwebsite,a"]],
            'budget' => ['budget', ['daily_budget' => '25.00']],
            'performance' => ['export', ['performance_csv' => "date,spend,clicks,conversions\n{$day},15.00,20,2"]],
            'brief' => ['brief', ['brief' => 'Search strategy services and weekly performance reports for local businesses.']],
        ] as $tool => [$resource, $data]) {
            $tools->grant($this->owner, $this->business, $tool, $resource, $tool, $data);
        }

        config(['knowledge_cloud.onedrive.client_id' => 'test-client', 'knowledge_cloud.onedrive.client_secret' => 'test-secret']);
        app(CloudConnections::class)->connect($this->owner, $this->business, 'onedrive', [
            'client_id' => 'test-client', 'access_token' => 'test-token', 'expires_at' => time() + 3600,
        ]);
        $profile = 'Quartz search positioning and services. Check GA4 cookies, phone bookings, qualified leads, audience and weekly spend.';
        $policy = 'Topaz search policy for services and positioning. Confirm GA4 purchase events, sales and refunds before reporting weekly conversions and spend.';
        $graph = 'https://graph.microsoft.com/v1.0/me/drive/';
        $file = ['id' => 'ms-item', 'name' => 'Policy.txt', 'file' => ['mimeType' => 'text/plain']];
        Http::fake([
            'https://api.hubapi.com/crm/v3/objects/deals/search' => Http::response(['total' => 4]),
            $site => Http::response('<html><body><h1>Search services</h1></body></html>'),
            $rival => Http::response('<html><body><h1>Compare positioning</h1></body></html>'),
            'https://www.googleapis.com/drive/v3/files*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push($profile),
            $graph.'root/children*' => Http::response(['value' => [$file]]),
            $graph.'items/ms-item?*' => Http::response($file),
            $graph.'items/ms-item/content' => Http::response($policy, 200, ['Content-Type' => 'text/plain']),
        ]);
        $writer = $this->createMock(GeminiService::class);
        $writer->method('isVertexConfigured')->willReturn(true);
        $writer->expects($this->once())->method('generateContent')->with($this->anything(), $this->callback(function ($prompt) use ($profile, $policy) {
            $refs = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR)['references'];
            $this->assertEqualsCanonicalizing([$profile, $policy], array_column($refs, 'text'));

            return true;
        }))->willReturn(['text' => json_encode([
            'headlines' => ['Search strategy services', 'SEO services for local teams', 'Review search positioning', 'Weekly performance reports', 'Request a strategy quote'],
            'descriptions' => ['Review your search strategy and track conversions. Request a quote today.',
                'Improve your search positioning with SEO and weekly performance reports.',
                'Compare your search strategy with a team that supports local businesses.'],
            'directions' => ['Show a team discussing search results in a local office.', 'Frame a close-up of a business owner reviewing a weekly chart.'],
        ])]);
        $this->instance(GeminiService::class, $writer);

        $hires = $this->business->agentHires()->get();
        $this->assertCount(10, $hires);
        $expected = [];
        foreach (['google' => 'profile', 'onedrive' => 'policy'] as $provider => $category) {
            $connection = Connection::forCustomer($this->business)->where('provider', $provider)->sole();
            $selection = $this->postJson($this->url('browse', $connection))->assertOk()->json('items.0.id');
            $this->post($this->url('import', $connection), [
                'title' => $provider, 'category' => $category, 'selection' => $selection, 'enabled' => true,
                'roles' => $hires->pluck('role')->all(), 'assignments' => $hires->pluck('uuid')->all(),
            ])->assertSessionHasNoErrors();
            $source = Source::forCustomer($this->business)->where('cloud_connection_id', $connection->id)->sole();
            $this->sync($source);
            $this->assertSame('ready', $source->refresh()->status);
            $expected[] = ['uuid' => $source->uuid, 'version' => $source->version, 'method' => 'text', 'position' => 1];
        }

        $url = route('agents.workspace', $this->business);
        $manager = fn () => $this->actingAs($this->owner)->get($url)->assertOk()->viewData('page')['props']['manager'];
        $overview = collect($manager()['goals'])->sole('key', 'overview');
        $this->assertCount(10, $overview['team']);
        $this->post(route('agents.investigations.store', $this->business), [
            'goal' => 'overview', 'team' => $overview['team'], 'request_id' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors();
        auth()->logout();
        foreach ($hires as $hire) {
            if (in_array($hire->role, ['social_media_manager', 'content_marketing_manager'], true)) {
                $localWriter = $this->createMock(GeminiService::class);
                $localWriter->method('isVertexConfigured')->willReturn(false);
                $this->instance(GeminiService::class, $localWriter);
            } else {
                $this->instance(GeminiService::class, $writer);
            }
            $item = $hire->workItems()->where('status', 'queued')->sole();
            app()->call([new RunAgentWork($this->business->id, $hire->id, $item->id), 'handle']);
            $this->assertSame('completed', $item->refresh()->status, $hire->role);
            $report = $item->events()->where('event', 'completed')->sole()->evidence;
            $this->assertEqualsCanonicalizing($expected, $report['knowledge_sources'], $hire->role);
            if ($hire->role !== 'ad_creative_producer') {
                $visible = ReportKnowledge::present($report, app(BusinessKnowledge::class)->titles($hire));
                $sources = collect($visible['knowledge']['guidance'])->pluck('sources')->collapse();
                $this->assertEqualsCanonicalizing(['google', 'onedrive'], $sources->pluck('title')->all(), $hire->role);
            }
        }
        $completed = $manager()['investigations'][0];
        $this->assertCount(10, $completed['tasks']);
        $this->assertStringContainsString('10 of 10', $completed['summary']);
        foreach (['crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager'] as $role) {
            $this->assertContains($role, array_column($completed['priorities'], 'role'));
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_paid_media_cites_a_synced_document_without_inventing_budget_pacing_or_combining_accounts(bool $dual): void
    {
        config(['microsoftads.manager_account_id' => '9999']);
        $this->business->forceFill(['website' => 'https://1.1.1.1/shop', 'google_ads_customer_id' => '1234567890',
            'google_ads_link_status' => 'managed', 'google_ads_customer_is_manager' => false,
            'microsoft_ads_customer_id' => '8888', 'microsoft_ads_account_id' => '7777'])->saveQuietly();
        $access = ['insights' => true, 'insightIds' => $this->business->agentHires()->orderBy('id')->pluck('uuid')->all()];
        $tools = app(AgentTools::class);
        $tools->grant($this->owner, $this->business, 'google_ads', '1234567890', 'Google Ads', $access);
        if ($dual) {
            $tools->grant($this->owner, $this->business, 'microsoft_ads', '8888:7777', 'Microsoft Advertising', $access);
        }
        $hire = $this->business->agentHires()->where('role', 'paid_media_manager')->sole();
        $day = now($hire->timezone)->subDay()->toDateString();
        $ads = $this->createMock(ManagedAdRead::class);
        $ads->expects($this->exactly($dual ? 2 : 1))->method('export')
            ->willReturn("date,spend,clicks,conversions\n{$day},75.20,25,2");
        $this->instance(ManagedAdRead::class, $ads);

        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)
            ->push('Compare weekly spend and conversions against confirmed sales.')]);
        $this->post($this->url('import'), ['selection' => $this->select(), 'title' => 'Outcome definitions',
            'category' => 'profile', 'enabled' => true, 'roles' => [$hire->role], 'assignments' => [$hire->uuid]])
            ->assertSessionHasNoErrors();
        $source = Source::forCustomer($this->business)->sole();
        $this->sync($source);
        $this->assertSame('ready', $source->refresh()->status);

        $item = $hire->workItems()->where('status', 'queued')->sole();
        app()->call([new RunAgentWork($this->business->id, $hire->id, $item->id), 'handle']);
        $report = $item->events()->where('event', 'completed')->sole()->evidence;
        $this->assertEquals([['uuid' => $source->uuid, 'version' => $source->version, 'method' => 'text', 'position' => 1]], $report['knowledge_sources']);
        $visible = ReportKnowledge::present($report, app(BusinessKnowledge::class)->titles($hire));
        $advice = $visible['knowledge']['guidance'][0];
        $this->assertSame('Outcome definitions', $advice['sources'][0]['title']);
        $this->assertStringContainsString('Budget pacing was unavailable.', $advice['detail']);
        $this->assertStringContainsString($dual ? 'Review cost per conversion for each account separately.' : 'Reported cost per conversion was 37.60.', $advice['detail']);
        $this->assertNotContains('Budget used', array_column($report['metrics'], 'label'));
    }

    public function test_private_drafts_and_edit_recheck_access_and_assignment_then_disconnect_erases_content(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange.')
            ->push(self::ITEM)->push('Use orange.')]);
        $source = $this->link(false);
        $this->sync($source);
        $this->assertFalse($source->refresh()->enabled);
        $this->assertTrue($source->chunks()->doesntExist());
        $this->assertSame([], $source->hire_ids);
        $url = route('agents.knowledge.update', [$this->business, $source]);
        $input = $this->form() + ['kind' => 'document', 'version' => 1];
        $this->post($url, ['assignments' => [(string) Str::uuid()]] + $input)->assertSessionHasErrors('roles');
        $this->post($url, $input)->assertSessionHasNoErrors();
        $this->sync($source);
        Http::assertSentCount(3);
        $this->sync($source->refresh());
        $this->assertCount(1, $this->results());
        $this->delete($this->url('disconnect'))->assertSessionHasNoErrors();
        $this->sync($source);
        $this->assertModelMissing($source);
        $this->assertModelMissing($this->connection);
        $this->assertTrue($source->chunks()->doesntExist());
        $this->assertSame([], $this->results());
        Http::assertSentCount(5);
    }

    public function test_only_the_original_owner_can_browse_and_only_a_selection_for_this_connection_can_be_linked(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])]);
        $selection = $this->select();
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->postJson($this->url('browse'))->assertNotFound();
        $this->post($this->url('import'), ['selection' => $selection] + $this->form())->assertNotFound();
        $this->actingAs($this->owner)->post($this->url('import'), ['selection' => 'private-id'] + $this->form())->assertSessionHasErrors('cloud');
        $input = ['selection' => $selection] + $this->form();
        $this->post($this->url('import'), $input)->assertSessionHasNoErrors();
        $this->post($this->url('import'), $input)->assertSessionHasErrors('cloud');
        $this->assertSame(1, Source::forCustomer($this->business)->count());
        $this->travel(21)->minutes();
        $this->post($this->url('import'), $input)->assertSessionHasErrors('cloud');
        Http::assertSentCount(1);
    }

    public function test_transient_error_expires_and_no_worker_can_publish_after_disconnect(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange.')
            ->push([], 503)->push(self::ITEM)->pushResponse(function () {
                $this->connection->delete();

                return Http::response('A late update');
            })]);
        $source = $this->link();
        $this->sync($source);
        $this->travel(65)->minutes();
        $this->sync($source->refresh(), true);
        $this->assertNotNull($source->refresh()->sync_error);
        $this->assertCount(1, $this->results());
        $this->travel(60)->minutes();
        $this->assertSame([], $this->results());
        $this->sync($source);
        $this->assertModelMissing($source);
        $this->assertTrue($source->chunks()->doesntExist());
    }

    public function test_revoked_viewer_mapping_suspends_access_immediately(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange.')]);
        $source = $this->link();
        $this->sync($source);
        config(['knowledge_cloud.google.viewers' => []]);
        $this->postJson($this->url('browse'))->assertUnprocessable();
        $this->assertSame('failed', $source->refresh()->status);
        $this->assertSame([], $this->results());
        Http::assertSentCount(3);
    }

    public function test_a_document_shared_with_all_ten_hires_is_searchable_only_while_the_original_owner_has_access(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange for your brand.')]);
        $hires = $this->business->agentHires()->get();
        $this->assertCount(10, $hires);
        $this->post($this->url('import'), [
            'selection' => $this->select(), 'roles' => $hires->pluck('role')->all(), 'assignments' => $hires->pluck('uuid')->all(),
        ] + $this->form())->assertSessionHasNoErrors();
        $source = Source::forCustomer($this->business)->sole();
        $this->sync($source);
        foreach ($hires as $hire) {
            $this->assertSame($source->uuid, $this->results('orange', $hire)[0]['uuid']);
        }
        $this->business->users()->detach($this->owner);
        auth()->logout();
        foreach ($hires as $hire) {
            $this->assertSame([], $this->results('orange', $hire));
        }
        $this->sync($source);
        Http::assertSentCount(3);
        $this->assertTrue($source->chunks()->doesntExist());
    }

    public function test_a_paused_agent_can_resume_with_the_same_assignment_but_cannot_read_expired_passages(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange.')
            ->push(self::ITEM)->push('Orange for every event.')]);
        $source = $this->link();
        $this->sync($source);
        $this->travel(121)->minutes();
        $this->get(route('agents.knowledge.index', $this->business))->assertOk()->assertSee('Sync is overdue.');
        $this->assertSame([], $this->results());
        $this->hire->forceFill(['status' => 'paused'])->save();
        $this->sync($source, true);
        $this->assertTrue($source->chunks()->doesntExist());
        Http::assertSentCount(3);
        $this->hire->forceFill(['status' => 'pending'])->save();
        $this->travel(65)->minutes();
        $this->sync($source, true);
        $this->assertCount(1, $this->results());
        Http::assertSentCount(5);
    }
}
