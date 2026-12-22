<?php

namespace Tests\Feature;

use App\Jobs\GenerateStudioImage;
use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\Scopes\CustomerScope;
use App\Models\StudioAsset;
use App\Models\StudioBrand;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Creative\StudioImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

class CreativeStudioTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    private AgentHire $hire;

    private const REQUEST = ['prompt' => 'Show a blue road bike near the coast', 'format' => 'square', 'count' => 1];

    private const BRAND = ['name' => 'Coastal Bikes', 'colour' => '#2468ab', 'voice' => 'Relaxed, natural light'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'filesystems.private_disk' => 'local']);
        Storage::fake('local');
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->hire = $this->business->refresh()->agentHires()->sole();
    }

    private function url(string $action, ?StudioAsset $asset = null): string
    {
        return route('agents.studio.'.$action, $asset ? [$this->business, $asset] : [$this->business]);
    }

    private function upload(): StudioAsset
    {
        $this->post($this->url('upload'), [
            'image' => UploadedFile::fake()->image('bike.png', 640, 480), 'title' => 'Bike',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return StudioAsset::forCustomer($this->business)->where('kind', 'upload')->sole();
    }

    private function generate(array $fields = []): StudioAsset
    {
        $this->post($this->url('generate'), $fields + self::REQUEST)->assertSessionHasNoErrors()->assertRedirect();

        return StudioAsset::forCustomer($this->business)->where('status', 'queued')->latest('id')->firstOrFail();
    }

    private function runJob(StudioAsset $asset): void
    {
        app()->call([new GenerateStudioImage($this->business->id, $asset->id), 'handle']);
        $asset->refresh();
    }

    public function test_invited_owner_can_work_without_advertising_or_a_copy_brief(): void
    {
        $this->assertSame('pending', $this->hire->status);
        $this->get($this->url('index'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('assets', 0)->has('brand')->has('formats')->where('copy.brief', ''));
        $asset = $this->generate();
        Queue::assertPushed(GenerateStudioImage::class, 1);
        Queue::assertPushed(GenerateStudioImage::class, fn (GenerateStudioImage $job) => $job->customerId === $this->business->id
            && $job->assetId === $asset->id && ! str_contains(serialize($job), self::REQUEST['prompt']));
        Queue::assertNotPushed(RunAgentWork::class);
        $this->assertSame('generate', $asset->kind);
        $this->assertSame($this->hire->id, $asset->agent_hire_id);
        $this->assertSame($this->owner->id, $asset->user_id);
        $this->assertStringNotContainsString(self::REQUEST['prompt'], $asset->getRawOriginal('settings'));
        $this->assertFalse($this->business->refresh()->hasAdvertising());
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
        Http::assertNothingSent();
    }

    public function test_brief_only_uses_existing_owner_grant_and_copy_workflow(): void
    {
        $this->post($this->url('brief'), ['brief' => 'Bicycle repairs'])
            ->assertSessionHasNoErrors()->assertSessionMissing('success')->assertRedirect();
        $grants = app(AgentTools::class)->forHire($this->hire->refresh(), $this->business);
        $this->assertSame(['brief'], array_keys($grants));
        $this->assertSame('Bicycle repairs', $grants['brief']->credentials['brief']);
        $this->assertSame('draft', $this->hire->workItems()->sole()->action);
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('copy.brief', 'Bicycle repairs')->where('copy.status', 'queued'));
        Queue::assertPushed(RunAgentWork::class, 1);
        Queue::assertNotPushed(GenerateStudioImage::class);
        $this->assertFalse($this->business->refresh()->hasAdvertising());
        Http::assertNothingSent();
    }

    public function test_other_users_cannot_access_workspace_images_or_reviews(): void
    {
        $asset = $this->upload();
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        foreach ([$member, User::factory()->create()] as $user) {
            $this->actingAs($user);
            $this->get($this->url('index'))->assertNotFound();
            $this->get($this->url('image', $asset))->assertNotFound();
            $this->get($this->url('download', $asset).'?format=original')->assertNotFound();
            $this->post($this->url('review', $asset), ['approved' => true])->assertNotFound();
            $this->post($this->url('generate'), self::REQUEST)->assertNotFound();
        }
        $this->actingAs($this->owner);
        $this->assertNull($asset->refresh()->approved_at);
        Queue::assertNotPushed(GenerateStudioImage::class);
    }

    public function test_access_requires_an_unpaused_creative_assignment(): void
    {
        $this->hire->forceFill(['status' => 'paused'])->save();
        $this->get($this->url('index'))->assertNotFound();
        $this->post($this->url('generate'), self::REQUEST)->assertNotFound();
        $this->hire->forceFill(['role' => 'seo_auditor', 'status' => 'pending'])->save();
        $this->get($this->url('index'))->assertNotFound();
        $this->post($this->url('generate'), self::REQUEST)->assertNotFound();
        Queue::assertNotPushed(GenerateStudioImage::class);
    }

    public function test_owner_of_two_businesses_cannot_mix_assets_between_them(): void
    {
        $source = $this->upload();
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->post(route('agents.setup', $other), ['website' => '8.8.8.8', 'timezone' => 'UTC'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('agents.studio.index', $other))->assertOk()->assertInertia(fn (Assert $page) => $page->has('assets', 0));
        $this->get(route('agents.studio.image', [$other, $source]))->assertNotFound();
        $this->post(route('agents.studio.review', [$other, $source]), ['approved' => true])->assertNotFound();
        $this->post(route('agents.studio.generate', $other), self::REQUEST + ['parent_uuid' => $source->uuid])->assertNotFound();
        Queue::assertNotPushed(GenerateStudioImage::class);
    }

    public function test_invalid_images_are_rejected_before_storage_or_generation(): void
    {
        $this->post($this->url('upload'), ['image' => UploadedFile::fake()->createWithContent('not-an-image.jpg', 'invalid')])
            ->assertSessionHasErrors('image');
        $this->post($this->url('brand'), self::BRAND + ['logo' => UploadedFile::fake()->image('logo.png')->size(10241)])
            ->assertSessionHasErrors('logo');
        $this->from($this->url('logo'))->post($this->url('generate'), self::REQUEST + ['use_logo' => true])
            ->assertSessionHasErrors('studio')->assertRedirect($this->url('index'))->assertSessionMissing('_old_input.prompt');
        $this->assertFalse(StudioAsset::forCustomer($this->business)->exists());
        $this->assertSame([], Storage::disk('local')->allFiles());
        Queue::assertNotPushed(GenerateStudioImage::class);
    }

    public function test_website_import_is_a_suggestion_and_saved_logos_are_private_and_removable(): void
    {
        Http::fake([$this->business->website => Http::response('<html><head><title>Bikes</title></head><body><p>Ride today</p></body></html>')]);
        $this->post($this->url('import'), ['website' => 'https://8.8.8.8/'])->assertSessionHasNoErrors()->assertRedirect();
        Http::assertSentCount(1);
        $this->assertFalse(StudioBrand::forCustomer($this->business)->exists());
        $this->post($this->url('brand'), self::BRAND + ['logo' => UploadedFile::fake()->image('logo.png', 64, 64)])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('brand.name', self::BRAND['name'])->where('brand.voice', self::BRAND['voice'])->has('brand.logoUrl'));
        $this->get($this->url('logo'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs(User::factory()->create())->get($this->url('logo'))->assertNotFound();
        $this->actingAs($this->owner)->post($this->url('brand'), self::BRAND + ['remove_logo' => true])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get($this->url('logo'))->assertNotFound();
    }

    public function test_a_reference_can_be_edited_once_even_if_the_same_job_is_delivered_twice(): void
    {
        Cache::put('gcp_vertex_access_token', 'test-token', 300);
        $image = UploadedFile::fake()->image('generated.png', 480, 480)->getContent();
        Http::fake(['https://aiplatform.googleapis.com/*' => Http::response([
            ['candidates' => [['content' => ['parts' => [
                ['inlineData' => ['data' => base64_encode($image), 'mimeType' => 'image/png']],
            ]]]]],
        ])]);
        $this->post($this->url('brand'), self::BRAND + ['logo' => UploadedFile::fake()->image('logo.png', 64, 64)])
            ->assertSessionHasNoErrors();
        $source = $this->upload();
        $edit = $this->generate(['parent_uuid' => $source->uuid, 'use_logo' => true]);
        $this->assertSame($source->uuid, $edit->parent_uuid);
        $this->assertSame('edit', $edit->kind);
        Queue::assertPushed(GenerateStudioImage::class, 1);
        Auth::logout();
        $this->runJob($edit);
        $this->assertSame('ready', $edit->status, (string) $edit->error);
        $this->runJob($edit);
        Http::assertSentCount(1);
        $this->assertCount(3, Http::recorded()->first()[0]['contents'][0]['parts']);
        Storage::disk('local')->assertExists([$edit->path(), $edit->path(true), $source->path()]);
        $this->actingAs($this->owner)->get($this->url('image', $edit))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->has('assets', 2)->where('assets.0.parentUuid', $source->uuid)->where('assets.0.status', 'ready')
            ->has('assets.0.imageUrl')->has('assets.0.thumbnailUrl')->missing('assets.0.settings'));
    }

    public function test_job_checks_owner_and_assignment_again_before_contacting_the_provider(): void
    {
        $first = $this->generate();
        $second = $this->generate();
        Auth::logout();
        $this->hire->forceFill(['status' => 'paused'])->save();
        $this->runJob($first);
        $this->assertSame('failed', $first->status);
        $this->hire->forceFill(['status' => 'pending'])->save();
        $this->business->users()->detach($this->owner);
        $this->runJob($second);
        $this->assertSame('failed', $second->status);
        Http::assertNothingSent();
        Storage::disk('local')->assertMissing([$first->path(), $second->path()]);
    }

    public function test_limits_cover_all_variations_and_do_not_queue_partial_batches(): void
    {
        config(['ai.gemini_images.interval_seconds' => 15]);
        $asset = $this->generate(['count' => 3, 'title' => str_repeat('a', 100)]);
        foreach ([0, 15, 30] as $delay) {
            Queue::assertPushed(GenerateStudioImage::class, fn (GenerateStudioImage $job) => $job->delay === $delay);
        }
        $this->assertSame(100, mb_strlen($asset->settings['title']));
        $this->post($this->url('generate'), self::REQUEST)->assertSessionHasErrors('studio');
        Queue::assertPushed(GenerateStudioImage::class, 3);
        $this->assertSame(3, StudioAsset::forCustomer($this->business)->count());
        StudioAsset::forCustomer($this->business)->update(['status' => 'ready']);
        for ($i = 3; $i < 99; $i++) {
            $asset->replicate(['uuid'])->forceFill(['status' => 'ready'])->save();
        }
        $this->post($this->url('generate'), ['count' => 2] + self::REQUEST)->assertSessionHasErrors('studio');
        $this->generate();
        $this->post($this->url('generate'), self::REQUEST)->assertSessionHasErrors('studio');
        Queue::assertPushed(GenerateStudioImage::class, 4);
        $this->assertSame(100, StudioAsset::forCustomer($this->business)->count());
    }

    public function test_review_is_private_and_exports_are_correctly_sized_jpegs(): void
    {
        $asset = $this->upload();
        $review = $this->url('review', $asset);
        $this->post($review, ['favourite' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($review, ['approved' => true])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue($asset->refresh()->favourite);
        $this->assertSame($this->owner->id, $asset->approved_by);
        $this->assertNotNull($asset->approved_at);
        $this->post($review, ['approved' => false])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($asset->refresh()->approved_by);
        $this->assertNull($asset->approved_at);
        $this->assertTrue($asset->favourite);
        $download = $this->url('download', $asset);
        $jpg = $this->get($download.'?format=square')->assertOk()->assertDownload()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertSame([1080, 1080, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($jpg->getContent()), 0, 3));
        $this->post($this->url('brand'), self::BRAND)->assertSessionHasNoErrors();
        $pack = $this->post($download, ['format' => 'pack', 'overlay' => true, 'headline' => 'Road bikes', 'cta' => 'Shop now'])
            ->assertOk()->assertDownload()->assertHeader('Content-Type', 'application/zip');
        $file = tmpfile();
        fwrite($file, $pack->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(stream_get_meta_data($file)['uri']));
        $this->assertSame(Storage::disk('local')->get($asset->path()), $zip->getFromName('original.jpg'));
        $this->assertStringContainsString("Coastal Bikes\nRoad bikes\nShop now", $zip->getFromName('ad-copy.txt'));
        foreach (StudioImages::formats() as $name => ['width' => $width, 'height' => $height]) {
            $bytes = $zip->getFromName("{$name}-{$width}x{$height}.jpg");
            $this->assertSame([$width, $height, IMAGETYPE_JPEG], array_slice(getimagesizefromstring($bytes), 0, 3));
        }
        $zip->close();
        fclose($file);
        Queue::assertNotPushed(GenerateStudioImage::class);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
        Http::assertNothingSent();
    }
}
