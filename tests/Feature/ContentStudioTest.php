<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Jobs\Scheduled\DispatchScheduledPosts;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\MarketingPlan;
use App\Models\Scopes\CustomerScope;
use App\Models\StudioAsset;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionChannel;
use App\Services\AgentWork\Execution\MailchimpCampaign;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\Creative\StudioImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class ContentStudioTest extends TestCase
{
    use DatabaseTransactions;

    private const CAPTION = 'Private repair workshop invitation';

    private const POST = ['channel' => 'facebook', 'message' => self::CAPTION];

    // Sydney is eleven hours ahead of UTC in January.
    private const SCHEDULE = '2027-01-15T11:00';

    private const DUE = '2027-01-15 00:00:00 UTC';

    private const GRAPH = 'https://graph.facebook.com/v25.0/';

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-14 00:00:00 UTC');
        config([
            'agent_work.enabled' => true, 'filesystems.private_disk' => 'content-studio-private',
            'services.facebook.graph_version' => 'v25.0', 'services.facebook.system_user_token' => 'fake-platform-token',
        ]);
        Mail::fake();
        Storage::fake('content-studio-private');
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer', 'seo_auditor']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh()->agentHires()->update(['status' => 'active']);
        app(Destinations::class)->bind($this->business, 'facebook', ['page_id' => '123']);
        Queue::fake();
        // Exercise the real adapter and worker. Only the provider responses are simulated.
        Http::fake([
            self::GRAPH.'123?*' => Http::response(['id' => '123', 'name' => 'City Bikes', 'is_published' => true, 'access_token' => 'fake-page-token',
                'instagram_business_account' => ['id' => '456', 'username' => 'citybikes']]),
            self::GRAPH.'me?*' => Http::response(['id' => '123']),
            self::GRAPH.'123/feed' => Http::response(['id' => '123_987']),
            self::GRAPH.'123_987?*' => Http::response(['id' => '123_987', 'from' => ['id' => '123'], 'message' => self::CAPTION, 'is_published' => true]),
        ]);
    }

    private function url(string $action, ?ContentPost $post = null): string
    {
        return route('agents.content.'.$action, $post ? [$this->business, $post] : $this->business);
    }

    private function draft(?string $when = self::SCHEDULE, array $post = self::POST): ContentPost
    {
        $this->post($this->url('store'), ['schedule' => $when, 'posts' => [$post]])
            ->assertSessionHasNoErrors()->assertRedirect();

        return ContentPost::forCustomer($this->business)->latest('id')->firstOrFail();
    }

    private function preview(ContentPost $post): MarketingExecution
    {
        $this->post($this->url('preview', $post), ['revision' => $post->revision])
            ->assertSessionHasNoErrors()->assertRedirect();

        return MarketingExecution::forCustomer($this->business)->where('content_post_id', $post->id)->sole();
    }

    private function decide(ContentPost $post, MarketingExecution $action, string $decision = 'approve'): void
    {
        $this->post($this->url('decide', $post), [
            'decision' => $decision, 'confirm' => $decision === 'approve', 'execution_uuid' => $action->uuid,
        ])->assertSessionHasNoErrors()->assertRedirect();
    }

    private function runJob(MarketingExecution $action): void
    {
        (new ExecuteMarketingAction($this->business->id, $action->id))->handle(app(MarketingActions::class));
    }

    private function noWrites(): void
    {
        Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    }

    private function publishedOnce(MarketingExecution $action): void
    {
        $this->assertSame('succeeded', $action->refresh()->status);
        $this->assertNull($action->payload);
        $this->assertSame('123_987', $action->receipt['reference']);
        $writes = Http::recorded(fn (Request $request) => $request->method() === 'POST');
        $this->assertCount(1, $writes);
        $this->assertSame(self::GRAPH.'123/feed', $writes->sole()[0]->url());
        $this->assertSame(['message' => self::CAPTION, 'published' => 'true'], $writes->sole()[0]->data());
    }

    public function test_only_the_original_owner_can_access_or_change_a_post_even_across_businesses(): void
    {
        $post = $this->draft();
        $action = $this->preview($post);
        $approve = ['decision' => 'approve', 'confirm' => true, 'execution_uuid' => $action->uuid];
        $this->get(route('agents.execution.index', $this->business))->assertOk()->assertDontSee(self::CAPTION);
        $this->post(route('agents.execution.decide', [$this->business, $action]), $approve)->assertNotFound();
        $other = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer']);
        $other->users()->attach($this->owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->post(route('agents.content.decide', [$other, $post]), $approve)->assertNotFound();
        foreach (['member', 'owner'] as $role) {
            $user = User::factory()->create();
            $this->business->users()->attach($user, ['role' => $role]);
            $this->actingAs($user);
            if ($role === 'owner') {
                $this->get($this->url('index'))->assertOk()->assertDontSee(self::CAPTION);
            } else {
                $this->get($this->url('index'))->assertNotFound();
                $this->post($this->url('store'), ['posts' => [self::POST]])->assertNotFound();
            }
            $this->put($this->url('update', $post), ['revision' => 1, 'posts' => [self::POST]])->assertNotFound();
            $this->delete($this->url('destroy', $post), ['revision' => 1])->assertNotFound();
            $this->post($this->url('preview', $post), ['revision' => 1])->assertNotFound();
            $this->post($this->url('decide', $post), $approve)->assertNotFound();
        }
        $this->actingAs($this->owner);
        $this->assertSame('review', $action->refresh()->status);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->noWrites();
    }

    public function test_multi_channel_drafts_are_private_and_appear_in_the_correct_local_calendar_month(): void
    {
        $posts = [
            self::POST, ['channel' => 'instagram', 'message' => 'Our workshop'],
            ['channel' => 'google_business_profile', 'message' => 'Visit the shop', 'cta_url' => 'https://1.1.1.1/shop'],
        ];
        $schedule = '2027-02-01T00:15';
        $response = $this->post($this->url('store'), compact('posts', 'schedule'))->assertSessionHasNoErrors();
        $drafts = ContentPost::forCustomer($this->business)->orderBy('id')->get();
        $this->assertSame(array_column($posts, 'channel'), $drafts->pluck('channel')->all());
        $this->assertStringNotContainsString(self::CAPTION, $drafts[0]->getRawOriginal('content'));
        $this->assertSame('2027-01-31 13:15:00', $drafts[0]->publish_at->toDateTimeString());
        $index = route('agents.content.index', [$this->business, 'month' => '2027-02', 'focus' => $drafts[0]->uuid]);
        $response->assertRedirect($index);
        $this->get($index)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('month', '2027-02')->where('timezone', 'Australia/Sydney')->where('focus', $drafts[0]->uuid)
            ->where('channels.facebook.connected', true)->where('channels.instagram.connected', false)
            ->has('posts', 3)->where('posts.0.schedule', $schedule)->where('posts.0.day', '2027-02-01')
            ->where('posts.0.status', 'draft')->where('posts.0.input.message', self::CAPTION)
            ->where('posts.2.input.cta_url', 'https://1.1.1.1/shop'));
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('posts', 0));
        $this->assertFalse(MarketingExecution::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }

    public function test_one_batch_publishes_at_three_destinations_after_individual_approvals(): void
    {
        config(['app.url' => 'https://portal.example', 'services.agent_google_business.client_id' => 'publishing',
            'services.agent_google_business.client_secret' => 'publishing-secret']);
        $this->post(route('agents.studio.upload', $this->business), [
            'image' => UploadedFile::fake()->image('bike.jpg', 640, 480), 'title' => 'Bike',
        ])->assertSessionHasNoErrors();
        $asset = StudioAsset::forCustomer($this->business)->sole();
        $this->post(route('agents.studio.review', [$this->business, $asset]), ['approved' => true])->assertSessionHasNoErrors();
        $destinations = app(Destinations::class);
        $destinations->bind($this->business, 'instagram', ['page_id' => '123', 'instagram_id' => '456']);
        $destinations->bind($this->business, 'google_business_profile', ['account_id' => '111', 'location_id' => '222', 'refresh_token' => 'local-test']);
        $parent = 'accounts/111/locations/222/localPosts';
        $updates = 'https://mybusiness.googleapis.com/v4/'.$parent;
        Http::fake([
            self::GRAPH.'456/media' => Http::response(['id' => '789']),
            self::GRAPH.'789?*' => Http::response(['id' => '789', 'status_code' => 'FINISHED']),
            self::GRAPH.'456/media_publish' => Http::response(['id' => '999']),
            self::GRAPH.'999?*' => Http::response(['id' => '999', 'owner' => ['id' => '456'], 'media_type' => 'IMAGE',
                'media_product_type' => 'FEED', 'caption' => 'Workshop photo']),
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'local-token', 'token_type' => 'Bearer',
                'scope' => 'https://www.googleapis.com/auth/business.manage']),
            'https://mybusinessaccountmanagement.googleapis.com/v1/accounts/111' => Http::response(['name' => 'accounts/111', 'role' => 'MANAGER']),
            'https://mybusinessbusinessinformation.googleapis.com/v1/locations/222?*' => Http::response(['name' => 'locations/222',
                'title' => 'City Bikes', 'metadata' => ['hasVoiceOfMerchant' => true], 'openInfo' => ['status' => 'OPEN']]),
            $updates.'?*' => Http::response([]),
            $updates => Http::response(['name' => $parent.'/333']),
            $updates.'/333' => Http::response(['name' => $parent.'/333', 'state' => 'LIVE', 'topicType' => 'STANDARD', 'summary' => 'Workshop hours']),
        ]);
        $this->post($this->url('store'), ['schedule' => self::SCHEDULE, 'posts' => [
            self::POST, ['channel' => 'instagram', 'message' => 'Workshop photo', 'asset_uuid' => $asset->uuid],
            ['channel' => 'google_business_profile', 'message' => 'Workshop hours'],
        ]])->assertSessionHasNoErrors()->assertRedirect();
        $drafts = ContentPost::forCustomer($this->business)->orderBy('id')->get();
        $this->assertCount(3, $drafts);
        $actions = $drafts->map(fn ($post) => $this->preview($post));
        foreach ($drafts as $i => $post) {
            $this->assertSame('review', $actions[$i]->refresh()->status);
            $this->decide($post, $actions[$i]);
        }
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && $request->url() !== 'https://oauth2.googleapis.com/token');
        $this->travelTo(self::DUE);
        (new DispatchScheduledPosts)->handle();
        Queue::assertPushed(ExecuteMarketingAction::class, 3);
        Sleep::fake();
        try {
            foreach ($actions as $action) {
                $this->runJob($action);
                $this->assertSame('succeeded', $action->refresh()->status, $action->channel);
                $this->assertNotEmpty($action->receipt['reference']);
            }
        } finally {
            Sleep::fake(false);
        }
        Http::assertSent(fn (Request $r) => $r->url() === self::GRAPH.'456/media' && str_starts_with($r['image_url'], 'https://portal.example/agent-post-image.jpg?'));
        Http::assertSent(fn (Request $r) => $r->url() === $updates && $r['summary'] === 'Workshop hours');
        Http::assertSent(fn (Request $r) => $r->url() === self::GRAPH.'123/feed' && $r['message'] === self::CAPTION);
    }

    public function test_instagram_rounding_export_is_identical_in_private_review_and_scheduled_delivery(): void
    {
        config(['app.url' => 'https://portal.example']);
        app(Destinations::class)->bind($this->business, 'instagram', ['page_id' => '123', 'instagram_id' => '456']);
        $this->post(route('agents.studio.upload', $this->business), [
            'image' => UploadedFile::fake()->image('portrait.jpg', 895, 1120), 'title' => 'Workshop',
        ])->assertSessionHasNoErrors();
        $asset = StudioAsset::forCustomer($this->business)->sole();
        $original = Storage::disk('content-studio-private')->get($asset->path());
        $expected = app(StudioImages::class)->export($original, 'portrait', []);
        $this->post(route('agents.studio.review', [$this->business, $asset]), ['approved' => true])->assertSessionHasNoErrors();
        $post = $this->draft(self::SCHEDULE, ['channel' => 'instagram', 'message' => 'Workshop photo', 'asset_uuid' => $asset->uuid]);
        $action = $this->preview($post);
        $this->assertStringContainsString('1080 × 1350 px · 4:5 portrait export', $action->preview['Creative Studio photo']);
        $review = route('agents.content.review-image', [$this->business, $post, $action->uuid]);
        $this->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('posts.0.reviewImageUrl', $review)->missing('posts.0.execution.payload'));
        $this->get($review)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertContent($expected);
        $this->get(route('agents.content.review-image', [$this->business, $post, Str::uuid()]))->assertNotFound();
        $this->actingAs(User::factory()->create())->get($review)->assertNotFound();
        $this->actingAs($this->owner);
        $this->get(route('agents.studio.image', [$this->business, $asset]))->assertOk()->assertContent($original);
        $this->decide($post, $action);
        $this->get($review)->assertNotFound();
        $this->noWrites();

        Http::fake([
            self::GRAPH.'456/media' => Http::response(['id' => '789']),
            self::GRAPH.'789?*' => Http::response(['id' => '789', 'status_code' => 'FINISHED']),
            self::GRAPH.'456/media_publish' => Http::response(['id' => '999']),
            self::GRAPH.'999?*' => Http::response(['id' => '999', 'owner' => ['id' => '456'], 'media_type' => 'IMAGE',
                'media_product_type' => 'FEED', 'caption' => 'Workshop photo']),
        ]);
        $this->travelTo(self::DUE);
        Sleep::fake();
        try {
            $this->runJob($action);
        } finally {
            Sleep::fake(false);
        }

        $this->assertSame('succeeded', $action->refresh()->status);
        $delivery = Http::recorded(fn (Request $request) => $request->url() === self::GRAPH.'456/media')->sole()[0]['image_url'];
        $this->get($delivery)->assertOk()->assertContent($expected);
        $this->assertSame($original, Storage::disk('content-studio-private')->get($asset->path()));
        $this->post(route('agents.studio.review', [$this->business, $asset]), ['approved' => false])->assertSessionHasNoErrors();
        $this->get($delivery)->assertNotFound();
    }

    public function test_an_invalid_channel_rolls_back_the_entire_batch(): void
    {
        $bad = ['channel' => 'google_business_profile', 'message' => 'Book', 'cta_url' => 'https://another.example/shop'];
        $this->post($this->url('store'), ['posts' => [self::POST, $bad]])->assertSessionHasErrors('posts.1.cta_url');
        $this->post($this->url('store'), ['posts' => [self::POST, self::POST]])->assertSessionHasErrors('posts.1.channel');
        $this->assertFalse(ContentPost::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }

    public function test_revision_conflicts_require_refresh_before_edit_preview_or_deletion(): void
    {
        $draft = $this->draft();
        $save = ['revision' => 1, 'posts' => [['message' => 'Updated invitation'] + self::POST], 'schedule' => null];
        $this->put($this->url('update', $draft), $save)->assertSessionHasNoErrors()->assertRedirect();
        $this->put($this->url('update', $draft), $save)->assertSessionHasErrors('post');
        $this->post($this->url('preview', $draft), ['revision' => 1])->assertSessionHasErrors('post');
        $this->delete($this->url('destroy', $draft), ['revision' => 1])->assertSessionHasErrors('post');
        $this->assertSame(2, $draft->refresh()->revision);
        $this->assertSame('Updated invitation', $draft->content['message']);
        $this->assertNull($draft->publish_at);
        $this->delete($this->url('destroy', $draft), ['revision' => 2])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($draft->fresh());
        Http::assertNothingSent();
    }

    public function test_a_scheduled_post_runs_only_once_when_due_even_after_duplicate_approval_and_delivery(): void
    {
        $post = $this->draft();
        $action = $this->preview($post);
        $this->assertSame('review', $action->status);
        $this->assertStringContainsString('11:00 AEDT (+11:00)', $action->preview['Publish time']);
        $this->assertSame(self::CAPTION, $action->preview['Post text']);
        $this->put($this->url('update', $post), ['revision' => 1, 'posts' => [self::POST]])->assertSessionHasErrors('post');
        $this->delete($this->url('destroy', $post), ['revision' => 1])->assertSessionHasErrors('post');
        $this->post($this->url('decide', $post), ['decision' => 'approve', 'execution_uuid' => $action->uuid])->assertSessionHasErrors('confirm');
        $this->post($this->url('decide', $post), ['decision' => 'approve', 'confirm' => true, 'execution_uuid' => Str::uuid()->toString()])->assertNotFound();
        $this->decide($post, $action);
        $this->decide($post, $action);
        $this->assertSame('scheduled', $action->refresh()->status);
        $this->assertNotNull($action->approved_at);
        $this->assertSame('2027-01-15 00:15:00', $action->expires_at->toDateTimeString());
        $this->get($this->url('index'))->assertOk()->assertDontSee('fake-page-token')->assertInertia(fn (Assert $page) => $page
            ->where('posts.0.status', 'scheduled')->where('posts.0.execution.uuid', $action->uuid)->missing('posts.0.execution.payload'));
        $this->runJob($action);
        (new DispatchScheduledPosts)->handle();
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->noWrites();
        $this->travelTo(self::DUE);
        (new DispatchScheduledPosts)->handle();
        Queue::assertPushed(ExecuteMarketingAction::class, fn ($job) => $job->executionId === $action->id && $job->customerId === $this->business->id);
        $this->runJob($action);
        $this->runJob($action);
        (new DispatchScheduledPosts)->handle();
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        $this->publishedOnce($action);
    }

    public function test_an_immediate_post_queues_after_confirmation_and_never_runs_through_the_calendar_dispatcher(): void
    {
        $post = $this->draft(null);
        $action = $this->preview($post);
        $this->assertNull($action->publish_at);
        $this->assertSame('As soon as you approve', $action->preview['Publish time']);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->decide($post, $action);
        $this->decide($post, $action);
        $this->assertSame('queued', $action->refresh()->status);
        (new DispatchScheduledPosts)->handle();
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        $this->noWrites();
        $this->runJob($action);
        $this->runJob($action);
        $this->publishedOnce($action);
    }

    #[TestWith(['cancel'])]
    #[TestWith(['revoke'])]
    #[TestWith(['pause'])]
    public function test_cancelled_or_revoked_work_cannot_be_published_by_an_already_dispatched_job(string $event): void
    {
        $post = $this->draft();
        $action = $this->preview($post);
        $this->decide($post, $action);
        $this->travelTo(self::DUE);
        (new DispatchScheduledPosts)->handle();
        Queue::assertPushed(ExecuteMarketingAction::class, 1);
        if ($event === 'revoke') {
            app(Destinations::class)->bind($this->business, 'facebook', null);
        } elseif ($event === 'pause') {
            $this->business->agentHires()->update(['status' => 'paused']);
        } else {
            $this->decide($post, $action, 'cancel');
        }
        $this->runJob($action);
        $this->assertSame($event === 'pause' ? 'blocked' : 'cancelled', $action->refresh()->status);
        $this->assertNull($action->payload);
        $this->assertNotNull($action->finished_at);
        $this->noWrites();
    }

    #[TestWith(['2027-04-04T02:30'])] // Repeated when daylight saving ends.
    #[TestWith(['2027-10-03T02:30'])] // Skipped when daylight saving starts.
    #[TestWith(['2027-01-14T11:00'])] // Now.
    #[TestWith(['2027-01-13T11:00'])] // In the past.
    public function test_invalid_or_ambiguous_business_local_time_never_creates_a_draft(string $at): void
    {
        $this->post($this->url('store'), ['schedule' => $at, 'posts' => [self::POST]])->assertSessionHasErrors('schedule');
        $this->assertFalse(ContentPost::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }

    public function test_distinct_slots_across_a_clock_change_keep_the_correct_utc_instants_and_cannot_double_book(): void
    {
        $first = $this->draft('2027-04-04T01:30');
        $second = $this->draft('2027-04-04T03:30');
        $duplicate = $this->draft('2027-04-04T03:30');
        $this->assertSame('2027-04-03 14:30:00', $first->publish_at->toDateTimeString());
        $this->assertSame('2027-04-03 17:30:00', $second->publish_at->toDateTimeString());
        $this->decide($first, $this->preview($first));
        $this->decide($second, $this->preview($second));
        $this->post($this->url('preview', $duplicate), ['revision' => 1])->assertSessionHasErrors('post');
        $this->assertFalse($duplicate->execution()->exists());
        $this->assertSame(2, MarketingExecution::forCustomer($this->business)->where('status', 'scheduled')->count());
        $this->noWrites();
    }

    public function test_approval_expires_at_the_earlier_of_the_publish_time_and_the_review_deadline(): void
    {
        $soon = $this->draft('2027-01-14T11:03');
        $later = $this->draft();
        $first = $this->preview($soon);
        $second = $this->preview($later);
        $this->assertSame('2027-01-14 00:03:00', $first->expires_at->toDateTimeString());
        $this->assertSame('2027-01-14 00:15:00', $second->expires_at->toDateTimeString());
        $this->travel(3)->minutes();
        $this->decide($soon, $first);
        $this->assertSame('expired', $first->refresh()->status);
        $this->travel(12)->minutes();
        $this->decide($later, $second);
        $this->assertSame('expired', $second->refresh()->status);
        $this->assertNull($second->payload);
        Queue::assertNotPushed(ExecuteMarketingAction::class);
        $this->noWrites();
    }

    #[TestWith([899])]
    #[TestWith([900])]
    public function test_dispatcher_and_worker_apply_the_same_fifteen_minute_lateness_bound(int $secondsLate): void
    {
        $post = $this->draft();
        $action = $this->preview($post);
        $this->decide($post, $action);
        $this->travelTo(self::DUE);
        $this->travel($secondsLate)->seconds();
        (new DispatchScheduledPosts)->handle();
        $this->runJob($action);
        if ($secondsLate === 899) {
            Queue::assertPushed(ExecuteMarketingAction::class, 1);
            $this->publishedOnce($action);
        } else {
            Queue::assertNotPushed(ExecuteMarketingAction::class);
            $this->assertSame('expired', $action->refresh()->status);
            $this->assertNull($action->payload);
            $this->noWrites();
        }
    }

    public function test_sweeper_expires_undelivered_posts_without_touching_later_schedules(): void
    {
        $post = $this->draft();
        $later = $this->draft('2027-01-15T12:00');
        $action = $this->preview($post);
        $next = $this->preview($later);
        $this->decide($post, $action);
        $this->decide($later, $next);
        $this->travelTo('2027-01-15 00:15:00 UTC');
        ExecuteMarketingAction::expire();
        $this->assertSame('expired', $action->refresh()->status);
        $this->assertNull($action->payload);
        $this->assertSame('scheduled', $next->refresh()->status);
        $this->assertNotNull($next->payload);
        $this->runJob($action);
        $this->noWrites();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_revoked_studio_photo_blocks_approval_or_the_scheduled_write(bool $alreadyApproved): void
    {
        $this->post(route('agents.studio.upload', $this->business), [
            'image' => UploadedFile::fake()->image('bike.jpg', 640, 480), 'title' => 'Bike',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $asset = StudioAsset::forCustomer($this->business)->sole();
        $input = self::POST + ['asset_uuid' => $asset->uuid];
        $this->post($this->url('store'), ['posts' => [$input]])->assertSessionHasErrors('posts.0.asset_uuid');
        $review = route('agents.studio.review', [$this->business, $asset]);
        $this->post($review, ['approved' => true])->assertSessionHasNoErrors()->assertRedirect();
        $post = $this->draft(self::SCHEDULE, $input);
        $action = $this->preview($post);
        $this->assertSame($asset->uuid, $action->payload['image']['uuid']);
        if ($alreadyApproved) {
            $this->decide($post, $action);
        }
        $this->post($review, ['approved' => false])->assertSessionHasNoErrors()->assertRedirect();
        if ($alreadyApproved) {
            $this->travelTo(self::DUE);
            $this->runJob($action);
            $this->assertSame('blocked', $action->refresh()->status);
            $this->assertNotEmpty($action->receipt['summary']);
            $this->assertNull($action->payload);
        } else {
            $this->post($this->url('decide', $post), [
                'decision' => 'approve', 'confirm' => true, 'execution_uuid' => $action->uuid,
            ])->assertSessionHasErrors('post');
            $this->assertSame('review', $action->refresh()->status);
            $this->assertNull($action->approved_at);
        }
        $this->noWrites();
    }

    public function test_a_scheduled_post_is_blocked_if_the_draft_changes_without_a_new_revision(): void
    {
        $post = $this->draft();
        $action = $this->preview($post);
        $this->decide($post, $action);
        $post->update(['content' => ['message' => 'Substituted caption']]);
        $this->travelTo(self::DUE);
        $this->runJob($action);
        $this->assertSame('blocked', $action->refresh()->status);
        $this->noWrites();
    }

    public function test_brand_rules_apply_to_customer_copy_and_are_rechecked_on_scheduled_delivery(): void
    {
        $plan = MarketingPlan::create([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id, 'revision' => 1,
            'status' => 'active', 'timezone' => 'Australia/Sydney', 'team' => [],
            'settings' => ['automation' => ['blocked_terms' => ['PRIVATE repair']]]]);
        $post = $this->draft();
        $url = $this->url('preview', $post);
        $this->post($url, ['revision' => $post->revision])->assertSessionHasErrors('post');
        // The target is named City Bikes but that does not satisfy a required phrase in the copy.
        $plan->update(['settings' => ['automation' => ['required_terms' => ['City Bikes']]]]);
        $this->post($url, ['revision' => $post->revision])->assertSessionHasErrors('post');
        $plan->update(['settings' => ['automation' => ['required_terms' => ['WORKSHOP']]]]);
        $action = $this->preview($post);
        $this->decide($post, $action);
        $plan->update(['settings' => ['automation' => ['blocked_terms' => ['repair']]]]);
        $this->travelTo(self::DUE);
        $this->runJob($action);
        $this->assertSame('blocked', $action->refresh()->status);
        $this->noWrites();
    }

    public function test_public_exposure_can_be_escalated_but_never_marked_rolled_back(): void
    {
        $post = $this->draft(null);
        $action = $this->preview($post);
        $this->decide($post, $action);
        $this->runJob($action);
        $args = ['business' => $this->business->uuid, 'action' => $action->uuid, '--case' => 'OPS-27', '--confirm-checked' => true];
        $this->artisan('agents:execution-reconcile', ['outcome' => 'rolled-back'] + $args)->assertFailed();
        $this->artisan('agents:execution-reconcile', ['outcome' => 'escalated'] + $args)->assertSuccessful();
        $this->runJob($action);
        $this->publishedOnce($action);
        $this->assertSame('OPS-27', $action->recovery['escalated']['reference']);
    }

    public function test_mailchimp_rules_cover_each_copy_format_and_exclude_non_message_fields(): void
    {
        MarketingPlan::create([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id, 'revision' => 1,
            'status' => 'active', 'timezone' => 'Australia/Sydney', 'team' => [],
            'settings' => ['automation' => ['required_terms' => ['Terms apply'], 'blocked_terms' => ['Guaranteed']]]]);
        app(Destinations::class)->bind($this->business, 'mailchimp', [
            'list_id' => 'list12', 'max_recipients' => 25, 'api_key' => 'fake-us18',
        ]);
        $driver = $this->createMock(ExecutionChannel::class);
        $driver->expects(self::never())->method('execute');
        $driver->method('prepare')->willReturnCallback(static function ($business, $binding, $input) {
            $copy = match ($input['campaign_id']) {
                'markup' => ['HTML source' => '<head>Terms apply</head><p>Book now</p>'],
                'html' => ['HTML source' => '<p>Guaran<b>teed</b>. Terms apply</p>'],
                'plain' => ['Plain text' => 'Book now'],
                'subject' => ['Subject' => 'Guaranteed results'],
                default => [],
            };

            return ['preview' => $copy + ['HTML source' => '<p>Terms&nbsp;apply</p>', 'Plain text' => 'Terms apply',
                'Audience' => 'Terms apply', 'Subject' => 'Book now'], 'payload' => $input];
        });
        $this->app->instance(MailchimpCampaign::class, $driver);
        $url = route('agents.execution.preview', $this->business);
        foreach (['markup', 'html', 'plain', 'subject'] as $id) {
            $this->post($url, ['channel' => 'mailchimp', 'input' => ['campaign_id' => $id]])->assertSessionHasErrors('preview');
        }
        $this->post($url, ['channel' => 'mailchimp', 'input' => ['campaign_id' => 'good']])->assertSessionHasNoErrors();
        $this->assertSame('review', MarketingExecution::forCustomer($this->business)->sole()->status);
        $this->noWrites();
    }
}
