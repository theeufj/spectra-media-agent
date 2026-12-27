<?php

namespace Tests\Feature;

use App\Jobs\GenerateStudioImage;
use App\Models\AgentConnection;
use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class CreativeStudioMcpTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    private string $token;

    private array $brief;

    private const URI = 'ui://sitetospend/creative-studio-v1.html';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'filesystems.private_disk' => 'local',
            'passport.private_key' => 'unused', 'passport.public_key' => 'unused']);
        Storage::fake('local');
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->token = $this->issue(true);
        $this->brief = ['request_id' => (string) Str::uuid(), 'prompt' => 'Confidential brief showing the blue bike',
            'format' => 'square', 'count' => 1, 'caption' => 'Ride this weekend'];
    }

    private function issue(bool $create): string
    {
        return $this->actingAs($this->owner)->postJson(route('agents.connections.tokens.store', $this->business), [
            'name' => 'Studio client', 'days' => 7, 'can_create' => $create, 'agents' => [$this->business->agentHires()->sole()->uuid],
        ])->assertCreated()->json('token');
    }

    private function rpc(string $method, array $params = []): TestResponse
    {
        auth()->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params,
        ], ['Authorization' => 'Bearer '.$this->token]);
    }

    private function tool(array $arguments = [], string $name = 'open_creative_studio'): TestResponse
    {
        return $this->rpc('tools/call', compact('name', 'arguments'))->assertOk();
    }

    private function create(array $changes = []): TestResponse
    {
        return $this->tool($changes + $this->brief, 'create_creative_drafts');
    }

    public function test_ui_is_discoverable_and_has_no_embedded_credentials_or_data_and_is_not_available_to_report_readers(): void
    {
        $this->rpc('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => [],
            'clientInfo' => ['name' => 'Test host', 'version' => '1.0']])
            ->assertOk()->assertJsonStructure(['result' => ['capabilities' => ['resources', 'extensions' => ['io.modelcontextprotocol/ui']]]]);
        $tools = collect($this->rpc('tools/list')->assertOk()->json('result.tools'))->keyBy('name');
        foreach (['open_creative_studio', 'create_creative_drafts'] as $name) {
            $this->assertStringContainsString('interactive', $tools[$name]['description']);
            $this->assertSame(self::URI, $tools[$name]['_meta']['ui']['resourceUri']);
            $this->assertSame(['agents:read', 'agents:creative'], $tools[$name]['securitySchemes'][0]['scopes']);
            $this->assertSame($name === 'open_creative_studio', $tools[$name]['annotations']['readOnlyHint']);
        }
        $this->rpc('resources/list')->assertJsonPath('result.resources.0.uri', self::URI);
        $this->rpc('resources/read', ['uri' => self::URI])->assertOk()
            ->assertJsonPath('result.contents.0.mimeType', 'text/html;profile=mcp-app')
            ->assertJsonPath('result.contents.0._meta.openai/widgetDescription', fn ($value) => is_string($value) && str_contains($value, 'inline'))
            ->assertSee('Creative Studio')->assertDontSee($this->token)->assertDontSee($this->owner->email);
        $this->tool()->assertJsonCount(0, 'result.structuredContent.assets');
        $this->token = $this->issue(false);
        $this->rpc('tools/list')->assertJsonCount(5, 'result.tools');
        $this->rpc('resources/read', ['uri' => self::URI])->assertDontSee('Creative Studio')->assertJsonStructure(['error']);
        $this->rpc('tools/call', ['name' => 'create_creative_drafts', 'arguments' => $this->brief])->assertStatus(400)->assertJsonStructure(['error']);
        Queue::assertNothingPushed();
    }

    public function test_studio_explains_inline_display_in_both_result_formats_and_keeps_the_portal_fallback(): void
    {
        foreach ([$this->tool(), $this->create()] as $response) {
            $data = $response->json('result.structuredContent');
            $text = json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(route('agents.studio.index', $this->business), $text['studio_url']);
            $this->assertStringContainsString('inline', $data['presentation'] ?? '');
            $this->assertStringContainsString('only if the user or host reports one', $data['presentation']);
            $this->assertSame($data['presentation'], $text['presentation']);
        }

        $this->create(['count' => 4])->assertJsonPath('result.isError', true)
            ->assertJsonMissingPath('result.structuredContent.presentation');
    }

    public function test_private_batch_is_retry_safe_and_counts_against_existing_portal_limits(): void
    {
        $batch = $this->create(['count' => 2])->assertJsonPath('result.structuredContent.quota.used', 2)
            ->assertJsonPath('result.structuredContent.available_slots', 1)
            ->assertJsonPath('result.structuredContent.assets.0.status', 'queued')
            ->assertJsonPath('result.structuredContent.next_call.name', 'open_creative_studio')
            ->assertDontSee($this->brief['prompt'])->json('result.structuredContent.assets');
        $this->create(['count' => 2])->assertJsonPath('result.structuredContent.assets', $batch);
        $this->create()->assertJsonPath('result.isError', true);
        $this->create(['count' => 2, 'request_id' => (string) Str::uuid()])->assertJsonPath('result.isError', true);
        $this->tool(['asset_uuids' => array_reverse(array_column($batch, 'uuid'))])
            ->assertJsonPath('result.structuredContent.assets.0.uuid', $batch[1]['uuid']);
        $this->assertDatabaseCount('studio_assets', 2);
        Queue::assertPushed(GenerateStudioImage::class, 2);
        Http::assertNothingSent();
    }

    public function test_rejects_unselected_or_invalid_references_and_unsupported_actions(): void
    {
        auth()->forgetGuards();
        $other = app(WorkspaceInvitations::class)->create('other@example.test', ['ad_creative_producer']);
        $foreign = new StudioAsset;
        $foreign->forceFill(['customer_id' => $other->id, 'agent_hire_id' => $other->agentHires()->sole()->id,
            'user_id' => $this->owner->id, 'kind' => 'upload', 'format' => 'original', 'status' => 'ready', 'settings' => ['title' => 'Other design']])->save();
        foreach ([['count' => '2'], ['count' => 4], ['use_logo' => true], ['parent_uuid' => $foreign->uuid], ['customer_id' => $other->id],
            ['publish' => true], ['approved' => true], ['request_id' => ''], ['prompt' => '     ']] as $fields) {
            $this->create($fields)->assertJsonPath('result.isError', true)->assertDontSee('Other design');
        }
        foreach ([['asset_uuids' => [$foreign->uuid]], ['before_uuid' => $foreign->uuid], ['asset_uuids' => []], ['asset_uuids' => '*']] as $fields) {
            $this->tool($fields)->assertJsonPath('result.isError', true)->assertDontSee('Other design');
        }
        Queue::assertNothingPushed();
    }

    public function test_revoked_connection_cancels_background_work_before_any_provider_request(): void
    {
        $this->create()->assertJsonPath('result.structuredContent.assets.0.status', 'queued');
        $asset = StudioAsset::sole();
        AgentConnection::sole()->forceFill(['revoked_at' => now()])->save();
        app()->call([new GenerateStudioImage($this->business->id, $asset->id), 'handle']);
        $this->assertSame('failed', $asset->fresh()->status);
        Http::assertNothingSent();
        $this->rpc('tools/list')->assertUnauthorized();
    }

    public function test_revocation_during_generation_discards_the_result(): void
    {
        $this->fakeProvider(revoke: true);
        $this->create()->assertJsonPath('result.structuredContent.assets.0.status', 'queued');
        $asset = StudioAsset::sole();
        app()->call([new GenerateStudioImage($this->business->id, $asset->id), 'handle']);
        Http::assertSentCount(1);
        $this->assertSame('failed', $asset->fresh()->status);
        Storage::disk('local')->assertMissing([$asset->path(), $asset->path(true)]);
    }

    public function test_latest_and_older_pages_are_disjoint_and_a_timed_out_batch_does_not_block_new_drafts(): void
    {
        $first = $this->create(['count' => 3])->json('result.structuredContent.assets');
        $this->travel(16)->minutes();
        $this->tool()->assertJsonPath('result.structuredContent.available_slots', 3)
            ->assertJsonPath('result.structuredContent.assets.0.status', 'failed')
            ->assertJsonMissingPath('result.structuredContent.next_call');
        $this->create(['request_id' => (string) Str::uuid()])->assertJsonPath('result.structuredContent.assets.0.status', 'queued');
        $this->tool()->assertJsonCount(3, 'result.structuredContent.assets')
            ->assertJsonPath('result.structuredContent.next_before_uuid', $first[1]['uuid']);
        $this->tool(['before_uuid' => $first[1]['uuid']])->assertJsonCount(1, 'result.structuredContent.assets')
            ->assertJsonPath('result.structuredContent.assets.0.uuid', $first[0]['uuid'])
            ->assertJsonPath('result.structuredContent.next_before_uuid', null);
        $this->assertSame(3, StudioAsset::where('status', 'failed')->count());
        Queue::assertPushed(GenerateStudioImage::class, 4);
    }

    private function fakeProvider(bool $revoke = false): void
    {
        Cache::put('gcp_vertex_access_token', 'test-token', 300);
        $image = UploadedFile::fake()->image('bike.png', 480, 480)->getContent();
        Http::fake(['https://aiplatform.googleapis.com/*' => function () use ($image, $revoke) {
            if ($revoke) {
                AgentConnection::sole()->forceFill(['revoked_at' => now()])->save();
            }

            return Http::response([
                ['candidates' => [['content' => ['parts' => [['inlineData' => ['data' => base64_encode($image), 'mimeType' => 'image/png']]]]]]],
            ]);
        }]);
    }

    public function test_owner_shares_a_version_and_only_active_feedback_can_drive_a_private_revision(): void
    {
        $this->fakeProvider();
        $this->create()->assertJsonPath('result.structuredContent.assets.0.status', 'queued');
        $asset = StudioAsset::sole();
        app()->call([new GenerateStudioImage($this->business->id, $asset->id), 'handle']);
        $this->assertSame('ready', $asset->fresh()->status);
        $result = $this->tool()->assertJsonPath('result.structuredContent.assets.0.caption', 'Ride this weekend')
            ->assertDontSee($this->brief['prompt'])->json('result');
        $this->assertStringContainsString('inline', $result['structuredContent']['presentation'] ?? '');
        $this->assertStringStartsWith('data:image/jpeg;base64,', $result['_meta']['previews'][$asset->uuid]);
        $this->assertStringNotContainsString('base64', json_encode([$result['content'], $result['structuredContent']]));
        $reviewer = User::factory()->create();
        $this->business->users()->attach($reviewer, ['role' => 'member']);
        $this->actingAs($this->owner)->get($result['structuredContent']['assets'][0]['review_url'])->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('composer.uuid', $asset->uuid)->where('composer.caption', 'Ride this weekend'));
        $share = ['asset' => $asset->uuid, 'caption' => 'Edited caption', 'reviewers' => [$reviewer->uuid]];
        $this->post(route('agents.creative-reviews.store', $this->business), $share)->assertSessionHasNoErrors()->assertRedirect();
        $review = CreativeReview::sole();
        $this->actingAs($reviewer)->post(route('agents.creative-reviews.feedback', [$this->business, $review]),
            ['status' => 'changes_requested', 'comment' => 'Use a lighter background'])->assertSessionHasNoErrors()->assertRedirect();
        $this->tool()->assertJsonPath('result.structuredContent.assets.0.feedback.0.comment', 'Use a lighter background')
            ->assertJsonPath('result.structuredContent.assets.0.feedback.0.caption', 'Edited caption')
            ->assertDontSee($reviewer->email)->assertDontSee($reviewer->name);
        $this->create(['parent_uuid' => $asset->uuid, 'request_id' => (string) Str::uuid(), 'prompt' => 'Use a lighter background'])
            ->assertJsonPath('result.structuredContent.assets.0.parent_uuid', $asset->uuid);
        $edit = StudioAsset::where('kind', 'edit')->sole();
        app()->call([new GenerateStudioImage($this->business->id, $edit->id), 'handle']);
        $this->assertSame('ready', $edit->fresh()->status);
        $this->assertDatabaseCount('creative_reviews', 1);
        $this->actingAs($this->owner)->post(route('agents.creative-reviews.store', $this->business), ['asset' => $edit->uuid] + $share)
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, CreativeReview::where('asset_id', $edit->id)->sole()->version);
        $this->get(route('agents.creative-reviews.index', $this->business))->assertInertia(fn (Assert $page) => $page
            ->where('reviews.1.revisionShared', true)->where('reviews.0.revisionShared', false));
        $this->delete(route('agents.creative-reviews.destroy', [$this->business, $review]))->assertRedirect();
        $this->tool(['asset_uuids' => [$asset->uuid]])->assertJsonCount(0, 'result.structuredContent.assets.0.feedback')
            ->assertDontSee('Use a lighter background');
        Http::assertSentCount(2);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
    }
}
