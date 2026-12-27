<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\PostImages;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Creative\StudioImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class PostImagesTest extends TestCase
{
    use DatabaseTransactions;

    private const DISK = 'post-images-private';

    private const ORIGIN = 'https://sitetospend.com';

    private Customer $business;

    private StudioAsset $asset;

    private User $owner;

    private PostImages $images;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->freezeSecond();
        config(['agent_work.enabled' => true, 'filesystems.private_disk' => self::DISK, 'app.url' => self::ORIGIN]);
        Storage::fake(self::DISK);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
        $this->post(route('agents.studio.upload', $this->business), [
            'image' => UploadedFile::fake()->image('bike.png', 640, 480), 'title' => 'Private client concept',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->asset = StudioAsset::forCustomer($this->business)->sole();
        $this->review(['approved' => true]);
        $this->images = app(PostImages::class);
    }

    private function review(array $settings): void
    {
        $this->actingAs($this->owner)->post(route('agents.studio.review', [$this->business, $this->asset]), $settings)
            ->assertSessionHasNoErrors()->assertRedirect();
        Auth::logout();
    }

    private function snapshot(): array
    {
        return $this->images->snapshot($this->business, $this->asset->uuid);
    }

    public function test_only_the_approved_private_original_is_served_statelessly_over_https(): void
    {
        $this->assertGuest();
        $image = $this->snapshot();
        $this->assertSame(['uuid', 'digest', 'width', 'height'], array_keys($image));
        $this->assertSame($this->asset->uuid, $image['uuid']);
        $this->assertSame([640, 480], [$image['width'], $image['height']]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $image['digest']);
        $disk = Storage::disk(self::DISK);
        $original = $disk->get($this->asset->path());
        $this->assertNotSame($original, $disk->get($this->asset->path(true)));
        $url = $this->images->url($this->business, array_reverse($image));
        $this->assertStringStartsWith(self::ORIGIN.'/agent-post-image.jpg?', $url);
        foreach ([$image['uuid'], $image['digest'], $this->business->uuid, $this->asset->path(), 'Private client'] as $secret) {
            $this->assertStringNotContainsString($secret, urldecode($url));
        }
        $result = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeaderMissing('Set-Cookie')->assertContent($original);
        $this->assertTrue($result->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($result->headers->hasCacheControlDirective('private'));
        $this->head($url)->assertOk()->assertHeader('Content-Length', (string) strlen($original));
        $this->get(route('agents.studio.image', [$this->business, $this->asset]))->assertRedirect();
        Http::assertNothingSent();
    }

    public function test_unsigned_forged_insecure_and_expired_links_all_return_an_empty_404(): void
    {
        $url = $this->images->url($this->business, $this->snapshot());
        $path = self::ORIGIN.'/agent-post-image.jpg';
        foreach ([
            $path, $path.'?uuid='.$this->asset->uuid, $url.'&thumbnail=1', $url.'0',
            str_replace('claim=', 'claim=bad', $url), str_replace('https:', 'http:', $url),
            str_replace('sitetospend.com', 'www.sitetospend.com', $url),
        ] as $bad) {
            $this->get($bad)->assertNotFound()->assertContent('');
        }
        $badClaim = URL::temporarySignedRoute('agents.post-image', now()->addMinute(), ['claim' => 'bad']);
        $this->get($badClaim)->assertNotFound()->assertContent('');
        $this->travel(599)->seconds();
        $this->get($url)->assertOk();
        $this->travel(1)->seconds();
        $this->get($url)->assertNotFound()->assertContent('');
    }

    public function test_other_businesses_and_altered_snapshots_are_rejected_before_link_creation(): void
    {
        $image = $this->snapshot();
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $this->assertThrows(fn () => $this->images->snapshot($other, $this->asset->uuid), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->images->url($other, $image), ExecutionBlocked::class);
        foreach ([['uuid' => '../../private'], ['digest' => 'different'], ['width' => 1], ['height' => 1], ['path' => 'preview.jpg']] as $changes) {
            $this->assertThrows(fn () => $this->images->url($this->business, $changes + $image), ExecutionBlocked::class);
        }
        config(['app.url' => 'http://sitetospend.com']);
        $this->assertThrows(fn () => $this->images->url($this->business, $image), ExecutionBlocked::class);
    }

    public function test_approval_is_checked_at_both_execution_and_delivery_even_after_reapproval_in_the_same_second(): void
    {
        $image = $this->snapshot();
        $url = $this->images->url($this->business, $image);
        $this->review(['favourite' => true]);
        $this->assertSame($image, $this->snapshot());
        $this->get($url)->assertOk();
        $this->review(['approved' => false]);
        $this->assertThrows(fn () => $this->snapshot(), ExecutionBlocked::class);
        $this->assertThrows(fn () => $this->images->url($this->business, $image), ExecutionBlocked::class);
        $this->get($url)->assertNotFound();
        $this->review(['approved' => true]);
        $this->assertNotSame($image['digest'], $this->snapshot()['digest']);
        $this->assertThrows(fn () => $this->images->url($this->business, $image), ExecutionBlocked::class);
        $this->get($url)->assertNotFound();
        $this->get($this->images->url($this->business, $this->snapshot()))->assertOk();
    }

    #[TestWith([895, 1120, true])]
    #[TestWith([895, 1119, true])]
    #[TestWith([896, 1120, false])]
    #[TestWith([894, 1120, false])]
    #[TestWith([1911, 1000, false])]
    #[TestWith([1, 2, false])]
    public function test_instagram_only_adjusts_photos_with_a_one_pixel_portrait_shortfall(int $width, int $height, bool $export): void
    {
        $bytes = UploadedFile::fake()->image('portrait.jpg', $width, $height)->get();
        Storage::disk(self::DISK)->put($this->asset->path(), $bytes);
        $original = $this->snapshot();
        $this->assertSame($bytes, $this->images->verifiedBytes($this->business, $original));
        $instagram = $this->images->snapshot($this->business, $this->asset->uuid, true);
        if ($export) {
            $this->assertSame([1080, 1350], [$instagram['width'], $instagram['height']]);
            $this->assertNotSame($original['digest'], $instagram['digest']);
        } else {
            $this->assertSame($original, $instagram);
        }
    }

    public function test_portrait_approval_binds_source_and_export_even_if_only_one_changes(): void
    {
        $disk = Storage::disk(self::DISK);
        $original = UploadedFile::fake()->image('portrait.jpg', 895, 1120)->get();
        $disk->put($this->asset->path(), $original);
        $image = $this->images->snapshot($this->business, $this->asset->uuid, true);
        $url = $this->images->url($this->business, $image);
        $approved = $this->images->verifiedBytes($this->business, $image);
        $this->get($url)->assertOk()->assertContent($approved);

        // A JPEG comment changes only the source bytes and is stripped on export.
        $changed = substr_replace($original, "\xff\xfe\x00\x03X", 2, 0);
        $disk->put($this->asset->path(), $changed);
        $this->assertSame($approved, app(StudioImages::class)->export($changed, 'portrait', []));
        $this->get($url)->assertNotFound();
        $disk->put($this->asset->path(), $original);
        $this->get($url)->assertOk();

        // Even an encoder change alone must invalidate the previously approved delivery.
        $renderer = $this->createMock(StudioImages::class);
        $renderer->method('export')->willReturn(substr_replace($approved, "\xff\xfe\x00\x03X", 2, 0));
        $this->instance(StudioImages::class, $renderer);
        $this->get($url)->assertNotFound();
        $this->assertThrows(fn () => $this->images->url($this->business, $image), ExecutionBlocked::class);
    }

    #[TestWith(['paused'])]
    #[TestWith(['removed'])]
    #[TestWith(['failed'])]
    #[TestWith(['unverified'])]
    #[TestWith(['approval_changed'])]
    #[TestWith(['missing'])]
    #[TestWith(['invalid'])]
    #[TestWith(['oversized'])]
    #[TestWith(['different'])]
    public function test_changes_to_access_approval_or_original_bytes_invalidate_delivery(string $reason): void
    {
        $image = $this->snapshot();
        $url = $this->images->url($this->business, $image);
        $disk = Storage::disk(self::DISK);
        $path = $this->asset->path();
        match ($reason) {
            'paused' => $this->business->agentHires()->update(['status' => 'paused']),
            'removed' => $this->business->users()->detach($this->owner->id),
            'failed' => $this->asset->forceFill(['status' => 'failed'])->save(),
            'unverified' => $this->owner->forceFill(['email_verified_at' => null])->save(),
            'approval_changed' => $this->asset->forceFill(['approved_at' => now()->addSecond()])->save(),
            'missing' => $disk->delete($path),
            'invalid' => $disk->put($path, UploadedFile::fake()->image('invalid.png', 640, 480)->get()),
            'oversized' => $disk->put($path, str_repeat('x', 8 * 1024 * 1024).$disk->get($path)),
            'different' => $disk->put($path, $disk->get($this->asset->path(true))),
            default => throw new \LogicException,
        };
        if (! in_array($reason, ['approval_changed', 'different'], true)) {
            $this->assertThrows(fn () => $this->snapshot(), ExecutionBlocked::class);
        }
        $this->assertThrows(fn () => $this->images->url($this->business, $image), ExecutionBlocked::class);
        $this->get($url)->assertNotFound()->assertContent('');
    }
}
