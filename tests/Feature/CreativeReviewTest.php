<?php

namespace Tests\Feature;

use App\Jobs\GenerateStudioImage;
use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\Scopes\CustomerScope;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Creative\CreativeReviews;
use App\Services\Creative\StudioFiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CreativeReviewTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private User $member;

    private Customer $business;

    private StudioAsset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'filesystems.private_disk' => 'local']);
        Storage::fake('local');
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->member = User::factory()->create();
        $this->business = $this->workspace('1.1.1.1');
        $this->post(route('agents.studio.upload', $this->business), [
            'image' => UploadedFile::fake()->image('bike.png', 640, 480), 'title' => 'Bike',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->asset = StudioAsset::forCustomer($this->business)->sole();
    }

    private function workspace(string $website): Customer
    {
        $business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $business->users()->attach($this->owner, ['role' => 'owner']);
        $business->users()->attach($this->member, ['role' => 'member']);
        CustomerScope::flush();
        $this->actingAs($this->owner)->post(route('agents.setup', $business), [
            'website' => $website, 'timezone' => 'UTC',
        ])->assertSessionHasNoErrors()->assertRedirect();

        return $business->refresh();
    }

    private function url(string $action, ?CreativeReview $review = null): string
    {
        return route('agents.creative-reviews.'.$action, $review ? [$this->business, $review] : $this->business);
    }

    private function share(?StudioAsset $asset = null): CreativeReview
    {
        $asset ??= $this->asset;
        $this->actingAs($this->owner)->post($this->url('store'), [
            'asset' => $asset->uuid, 'reviewers' => [$this->member->uuid], 'caption' => 'Ride to the coast',
        ])->assertSessionHasNoErrors()->assertRedirect($this->url('index'));

        return CreativeReview::forCustomer($this->business)->where('asset_id', $asset->id)->sole();
    }

    public function test_reviewers_can_only_preview_the_selected_version_and_send_private_feedback_once(): void
    {
        $this->asset->settings = ['caption' => 'From the assistant', 'prompt' => 'Secret brief'] + $this->asset->settings;
        $this->asset->save();
        $composer = $this->url('index').'?asset='.$this->asset->uuid;
        $this->get($composer)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Agents/CreativeReviews')
            ->where('composer.caption', 'From the assistant')->has('composer.reviewers', 1)
            ->where('composer.reviewers.0.uuid', $this->member->uuid));
        $review = $this->share();
        $preview = $this->url('preview', $review);
        $feedback = $this->url('feedback', $review);
        $this->assertNotSame('Ride to the coast', $review->getRawOriginal('caption'));
        $this->post($feedback, ['status' => 'recommended'])->assertNotFound();

        $this->actingAs($this->member)->get(route('agents.workspace', $this->business))
            ->assertInertia(fn (Assert $page) => $page->where('creativeReviewsUrl', $this->url('index'))->where('pendingCreativeReviews', 1)->missing('studioUrl'));
        $this->get($composer)->assertNotFound();
        $this->get(route('agents.studio.image', [$this->business, $this->asset]))->assertNotFound();
        $this->get($this->url('index'))->assertOk()->assertDontSee('Secret brief')->assertDontSee($this->asset->uuid)
            ->assertInertia(fn (Assert $page) => $page->where('studioUrl', null)->where('composer', null)
                ->has('reviews', 1)->where('reviews.0.feedbackUrl', $feedback)->where('reviews.0.caption', 'Ride to the coast')
                ->missing('reviews.0.revision')->missing('reviews.0.revokeUrl'));
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'image/jpeg')
            ->assertContent(app(StudioFiles::class)->read($this->asset->path(true)));
        $this->post($feedback, ['status' => 'changes_requested'])->assertSessionHasErrors('comment');
        $this->post($feedback, ['status' => 'recommended', 'comment' => 'Great colours'])->assertSessionHasNoErrors();
        $this->post($feedback, ['status' => 'recommended'])->assertSessionHasErrors('status');
        $this->delete($this->url('destroy', $review))->assertNotFound();
        $this->assertNotSame('Great colours', $review->refresh()->getRawOriginal('comment'));
        $this->assertNull($this->asset->refresh()->approved_at);

        $this->actingAs($this->owner);
        $service = app(CreativeReviews::class);
        $hire = $this->business->agentHires()->sole();
        $feedbackData = $service->feedbackByAsset($this->owner, $this->business, $hire, [$this->asset->id])[$this->asset->id];
        $this->assertSame('Ride to the coast', $feedbackData[0]['caption']);
        $this->assertSame('Great colours', $feedbackData[0]['comment']);
        $this->assertSame(['review_uuid', 'status', 'caption', 'comment', 'updated_at'], array_keys($feedbackData[0]));
        $this->delete($this->url('destroy', $review))->assertRedirect();
        $this->assertSame([], $service->feedbackByAsset($this->owner, $this->business, $hire, [$this->asset->id]));
        $this->actingAs($this->member)->get($preview)->assertNotFound();
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('reviews', 0));
        Queue::assertNotPushed(GenerateStudioImage::class);
    }

    public function test_requested_changes_use_studio_and_a_new_version_requires_a_fresh_share(): void
    {
        $review = $this->share();
        $this->actingAs($this->member)->post($this->url('feedback', $review), [
            'status' => 'changes_requested', 'comment' => 'Try a brighter sky',
        ])->assertSessionHasNoErrors();
        $data = ['prompt' => 'Make the sky a brighter blue'];
        $this->post($this->url('revision', $review), $data)->assertNotFound();
        Queue::assertNotPushed(GenerateStudioImage::class);
        $this->actingAs($this->owner)->post($this->url('revision', $review), $data)->assertSessionHasNoErrors()->assertRedirect();
        $this->post($this->url('revision', $review), $data)->assertSessionHasErrors('prompt');
        Queue::assertPushed(GenerateStudioImage::class, 1);
        $revision = $review->refresh()->revision;
        $this->assertSame($this->asset->uuid, $revision->parent_uuid);
        $this->assertSame($data['prompt'], $revision->settings['prompt']);
        $this->assertSame('Ride to the coast', $revision->settings['caption']);
        $this->assertSame('queued', $revision->status);
        $this->get($this->url('index').'?asset='.$revision->uuid)->assertNotFound();
        $revision->forceFill(['status' => 'running'])->save();
        $files = app(StudioFiles::class);
        $files->finish($revision, $files->read($this->asset->path()));
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('reviews.0.revision.url', $this->url('index').'?asset='.$revision->uuid));
        $this->actingAs($this->member)->get($this->url('index'))->assertDontSee($revision->uuid)
            ->assertInertia(fn (Assert $page) => $page->has('reviews', 1)->missing('reviews.0.revision'));
        $next = $this->share($revision);
        $this->assertSame(2, $next->version);
        $this->assertSame('pending', $next->status);
        $this->assertNull($next->comment);
        $this->assertSame('changes_requested', $review->refresh()->status);
    }

    public function test_verify_participants_and_scope_even_with_multiple_businesses_and_owners(): void
    {
        $inactive = User::factory()->unverified()->create();
        $otherOwner = User::factory()->create();
        $this->business->users()->attach($inactive, ['role' => 'member']);
        $this->business->users()->attach($otherOwner, ['role' => 'owner']);
        $other = $this->workspace('8.8.8.8');
        $payload = ['asset' => $this->asset->uuid];
        foreach ([$this->owner, $inactive, User::factory()->create()] as $unexpected) {
            $this->post($this->url('store'), $payload + ['reviewers' => [$this->member->uuid, $unexpected->uuid]])->assertSessionHasErrors('reviewers');
        }
        $this->assertSame(0, CreativeReview::forCustomer($this->business)->count());
        $review = $this->share();
        $payload['reviewers'] = [$this->member->uuid];
        $this->post($this->url('store'), $payload)->assertSessionHasErrors('reviewers');
        $this->post(route('agents.creative-reviews.store', $other), $payload)->assertNotFound();
        $this->get(route('agents.creative-reviews.preview', [$other, $review]))->assertNotFound();
        $this->actingAs($otherOwner)->get($this->url('preview', $review))->assertNotFound();
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('reviews', 0));
        $this->actingAs($this->member)->post($this->url('store'), $payload)->assertNotFound();
        $this->post(route('agents.creative-reviews.feedback', [$other, $review]), ['status' => 'recommended'])->assertNotFound();
    }

    public function test_recheck_membership_and_assignment_when_opening_preview_or_saving_feedback(): void
    {
        $review = $this->share();
        $hire = $this->business->agentHires()->sole();
        $hire->forceFill(['status' => 'paused'])->save();
        $this->actingAs($this->member)->get($this->url('index'))->assertNotFound();
        $this->get($this->url('preview', $review))->assertNotFound();
        $this->post($this->url('feedback', $review), ['status' => 'recommended'])->assertNotFound();
        $hire->forceFill(['status' => 'active'])->save();
        $this->business->users()->detach($this->member);
        CustomerScope::flush();
        $this->get($this->url('preview', $review))->assertNotFound();
        $this->post($this->url('feedback', $review), ['status' => 'recommended'])->assertNotFound();
        $this->actingAs($this->owner);
        $this->assertSame([], app(CreativeReviews::class)->feedbackByAsset($this->owner, $this->business, $hire, [$this->asset->id]));
    }
}
