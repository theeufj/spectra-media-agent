<?php

namespace Tests\Feature;

use App\Jobs\SyncAgentDocument;
use App\Models\AgentHire;
use App\Models\AgentKnowledgeConnection as Connection;
use App\Models\AgentKnowledgeSource as Source;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Knowledge\BusinessKnowledge;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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

    public function test_a_document_shared_with_all_seven_hires_is_searchable_only_while_the_original_owner_has_access(): void
    {
        Http::fake(['*' => Http::sequence()->push(['files' => [self::ITEM]])->push(self::ITEM)->push('Use orange for your brand.')]);
        $hires = $this->business->agentHires()->get();
        $this->assertCount(7, $hires);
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
