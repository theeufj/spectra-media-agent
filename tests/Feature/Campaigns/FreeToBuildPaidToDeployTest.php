<?php

namespace Tests\Feature\Campaigns;

use App\Jobs\GenerateStrategy;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\User;
use App\Models\VideoCollateral;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\LegacyTestCase;

/**
 * Build a campaign for free; pay to put it live.
 *
 * Everything from the wizard to sign-off used to sit behind the `subscribed`
 * middleware, so a signed-up user was redirected to the pricing page before
 * they could open the wizard — asked for a card before the product had shown
 * them anything. In production 16 accounts reached "pasted their website" and
 * exactly one ever subscribed.
 *
 * CampaignController@store already capped free accounts at one campaign. That
 * code was unreachable, because the middleware redirected first. These tests
 * pin the new contract in both directions: a guest can build and review, and
 * cannot deploy.
 */
class FreeToBuildPaidToDeployTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private Customer $customer;

    private User $guest;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->withoutVite();
        Customer::unsetEventDispatcher();

        $this->customer = Customer::factory()->create();

        // Exactly what production has: verified, guest, no plan, no subscription.
        $this->guest = User::factory()->create([
            'email_verified_at' => now(),
            'subscription_status' => 'guest',
        ]);
        $this->guest->customers()->attach($this->customer->id, ['role' => 'owner']);
    }

    private function asGuest(): self
    {
        $this->actingAs($this->guest)->withSession(['active_customer_id' => $this->customer->id]);

        return $this;
    }

    /** @return array<string, mixed> */
    private function campaignPayload(string $name): array
    {
        return [
            'customer_uuid' => $this->customer->uuid,
            'name' => $name,
            'reason' => 'Launching a new product line',
            'goals' => 'Drive qualified traffic',
            'target_market' => 'Small businesses in Australia',
            'voice' => 'Direct and practical',
            'primary_kpi' => 'conversions',
            'total_budget' => 500,
            'daily_budget' => 25,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'platforms' => ['google'],
        ];
    }

    // ── Free ─────────────────────────────────────────────────────────────────

    public function test_a_guest_can_open_the_wizard(): void
    {
        $this->asGuest()->get(route('campaigns.wizard'))->assertStatus(200);
    }

    public function test_a_guest_can_create_a_campaign_and_a_strategy_is_generated(): void
    {
        Queue::fake();

        $this->asGuest()
            ->post(route('campaigns.store'), $this->campaignPayload('First campaign'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Campaign::where('customer_id', $this->customer->id)->count());

        // The point of the free tier: they see what the AI produces for their
        // own website before being asked for a card.
        Queue::assertPushed(GenerateStrategy::class);
    }

    public function test_a_guest_can_review_the_strategy_it_produced(): void
    {
        Queue::fake();
        $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('Reviewable'));

        $campaign = Campaign::where('customer_id', $this->customer->id)->firstOrFail();

        $this->asGuest()->get(route('campaigns.show', $campaign))->assertStatus(200);
    }

    public function test_a_failed_video_upload_removes_earlier_files_and_leaves_the_free_build_available(): void
    {
        config(['filesystems.disks.s3.bucket' => null]);
        $disk = Storage::fake('wizard');
        $flakyDisk = $this->createMock(FilesystemAdapter::class);
        $levels = [];
        $flakyDisk->expects($this->exactly(3))->method('put')->willReturnCallback(function ($path, $contents) use ($disk, &$levels) {
            $levels[] = DB::transactionLevel();
            $disk->put($path, $contents);

            return ! str_contains($path, '/videos/');
        });
        $flakyDisk->expects($this->exactly(3))->method('delete')->willReturnCallback($disk->delete(...));
        Storage::set('public', $flakyDisk);
        $payload = $this->campaignPayload('First campaign') + [
            'images' => [UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')],
            'seed_images' => [UploadedFile::fake()->create('reference.png', 10, 'image/png')],
            'videos' => [UploadedFile::fake()->create('ad.mp4', 20, 'video/mp4')],
        ];
        $level = DB::transactionLevel();
        $this->asGuest()->from(route('campaigns.wizard'))->post(route('campaigns.store'), $payload)
            ->assertRedirect(route('campaigns.wizard'))->assertSessionHasErrors('campaign');

        $this->assertSame([$level, $level, $level], $levels);
        $this->assertSame([], $disk->allFiles());
        $this->assertFalse($this->customer->campaigns()->exists());
        Queue::assertNotPushed(GenerateStrategy::class);

        Storage::set('public', $disk);
        $this->post(route('campaigns.store'), $payload)->assertSessionHasNoErrors();
        $campaign = $this->customer->campaigns()->sole();
        $this->assertCount(3, $disk->allFiles());
        $this->assertSame(2, $campaign->imageCollaterals()->count());
        $this->assertTrue($campaign->imageCollaterals()->where('is_seed', true)->where('should_deploy', false)->exists());
        $this->assertTrue($campaign->videoCollaterals()->where('status', 'completed')->whereNull('strategy_id')->exists());
        Queue::assertPushed(GenerateStrategy::class, 1);
    }

    public function test_a_database_failure_rolls_back_the_draft_and_cleans_up_uploaded_files(): void
    {
        config(['filesystems.disks.s3.bucket' => null]);
        $disk = Storage::fake('wizard');
        Storage::set('public', $disk);
        $failed = false;
        VideoCollateral::setEventDispatcher(app('events'));
        VideoCollateral::creating(function () use (&$failed) {
            $failed = true;
            throw new \RuntimeException('Video row failed');
        });

        $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('First campaign') + [
            'images' => [UploadedFile::fake()->create('photo.jpg', 10, 'image/jpeg')],
            'videos' => [UploadedFile::fake()->create('ad.mp4', 20, 'video/mp4')],
            'keywords' => [['text' => 'studio', 'match_type' => 'EXACT']],
        ])->assertSessionHasErrors('campaign');

        $this->assertTrue($failed);
        $this->assertSame([], $disk->allFiles());
        $this->assertFalse($this->customer->campaigns()->exists());
        $this->assertFalse($this->customer->keywords()->exists());
        $this->assertDatabaseMissing('activity_logs', ['action' => 'campaign_created', 'user_id' => $this->guest->id]);
        Queue::assertNotPushed(GenerateStrategy::class);
    }

    public function test_a_queue_failure_keeps_the_saved_draft_retryable(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects($this->once())->method('dispatch')->with($this->isInstanceOf(GenerateStrategy::class))
            ->willThrowException(new \RuntimeException('Queue unavailable'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        $response = $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('First campaign'));

        $campaign = $this->customer->campaigns()->sole();
        $response->assertRedirect(route('campaigns.show', $campaign));
        $this->assertFalse($campaign->isGeneratingStrategies());
        $this->assertNotEmpty($campaign->strategy_generation_error);
    }

    // ── The cost ceiling ─────────────────────────────────────────────────────

    public function test_a_second_free_campaign_is_refused(): void
    {
        Queue::fake();

        $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('First'));
        $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('Second'));

        // Creating a campaign dispatches GenerateStrategy, which spends real
        // money on a paid model. With the paywall moved, this cap is the only
        // ceiling on what an unsubscribed account can cost.
        $this->assertSame(1, Campaign::where('customer_id', $this->customer->id)->count());
        Queue::assertPushed(GenerateStrategy::class, 1);
    }

    public function test_regeneration_stays_behind_the_paywall(): void
    {
        Queue::fake();
        $this->asGuest()->post(route('campaigns.store'), $this->campaignPayload('Only one'));
        $campaign = Campaign::where('customer_id', $this->customer->id)->firstOrFail();

        // Otherwise the one-campaign cap is trivially bypassed by regenerating
        // the same campaign's strategies in a loop.
        $this->asGuest()
            ->post(route('campaigns.regenerate-strategies', $campaign))
            ->assertRedirect(route('subscription.pricing'));
    }

    public function test_a_failed_first_build_can_be_retried_once_without_paying(): void
    {
        $campaign = Campaign::factory()->create([
            'customer_id' => $this->customer->id,
            'strategy_generation_error' => 'An unexpected error occurred.',
        ]);
        $this->asGuest()->post(route('campaigns.retry-generation', $campaign))->assertRedirect();
        $this->assertNull($campaign->fresh()->strategy_generation_error);
        Queue::assertPushed(GenerateStrategy::class, 1);

        $this->post(route('campaigns.retry-generation', $campaign))->assertStatus(409);
        Queue::assertPushed(GenerateStrategy::class, 1);
    }

    public function test_retry_cannot_replace_existing_strategies_or_reach_another_tenant(): void
    {
        $campaign = Campaign::factory()->create([
            'customer_id' => $this->customer->id,
            'strategy_generation_error' => 'A later generation failed.',
        ]);
        \App\Models\Strategy::factory()->create(['campaign_id' => $campaign->id]);
        $this->asGuest()->post(route('campaigns.retry-generation', $campaign))->assertStatus(409);

        $other = Campaign::factory()->create();
        $this->post(route('campaigns.retry-generation', $other))->assertNotFound();
        Queue::assertNotPushed(GenerateStrategy::class);
    }

    public function test_the_copilot_stays_behind_the_paywall(): void
    {
        $campaign = Campaign::factory()->create(['customer_id' => $this->customer->id]);

        $this->asGuest()
            ->post(route('campaigns.copilot.chat', $campaign), ['message' => 'hello'])
            ->assertRedirect(route('subscription.pricing'));
    }

    // ── Paid ─────────────────────────────────────────────────────────────────

    public function test_a_guest_cannot_deploy(): void
    {
        $campaign = Campaign::factory()->create(['customer_id' => $this->customer->id]);

        // The gate, and the only one. It is also where the ad-spend credit
        // account is created and the first seven days are charged, so the
        // customer meets one payment moment rather than two.
        $this->asGuest()
            ->post(route('deployment.deploy'), ['campaign_id' => $campaign->id])
            ->assertRedirect(route('subscription.pricing'));
    }

    public function test_a_subscriber_reaches_deployment(): void
    {
        $subscriber = User::factory()->create([
            'email_verified_at' => now(),
            'subscription_status' => 'active',
        ]);
        $subscriber->customers()->attach($this->customer->id, ['role' => 'owner']);
        $campaign = Campaign::factory()->create(['customer_id' => $this->customer->id]);

        $response = $this->actingAs($subscriber)
            ->withSession(['active_customer_id' => $this->customer->id])
            ->post(route('deployment.deploy'), ['campaign_id' => $campaign->id]);

        // Whatever the controller decides about this campaign, the subscription
        // check is no longer what stopped it.
        $this->assertNotSame(
            route('subscription.pricing'),
            $response->headers->get('Location'),
            'a subscriber was still bounced to pricing',
        );
    }
}
