<?php

namespace Tests\Feature;

use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class OwnerReviewCountsTest extends TestCase
{
    use DatabaseTransactions;

    private const POST = ['channel' => 'facebook', 'message' => 'Confidential February launch'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo('2027-01-25 00:00:00 UTC');
        config(['agent_work.enabled' => true, 'services.facebook.graph_version' => 'v25.0',
            'services.facebook.system_user_token' => 'fake-platform-token']);
        Mail::fake();
        Http::fake([
            'https://graph.facebook.com/v25.0/123?*' => Http::response([
                'id' => '123', 'name' => 'City Bikes', 'is_published' => true, 'access_token' => 'fake-page-token',
            ]),
            'https://graph.facebook.com/v25.0/me?*' => Http::response(['id' => '123']),
        ]);
    }

    private function workspace(User $owner): Customer
    {
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['ad_creative_producer']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $business->refresh()->agentHires()->update(['status' => 'active']);

        return $business;
    }

    private function counts(Customer $business): array
    {
        $previous = Http::recorded()->count();
        $props = $this->get(route('agents.workspace', $business))->assertOk()
            ->assertDontSee(self::POST['message'])->assertDontSee('fake-page-token')->viewData('page')['props'];
        Http::assertSentCount($previous);

        return $props['ownerReviews'];
    }

    public function test_only_the_owners_unexpired_decisions_appear_in_the_right_calendar_month_once(): void
    {
        $owner = User::factory()->create();
        $business = $this->workspace($owner);
        app(Destinations::class)->bind($business, 'facebook', ['page_id' => '123']);
        $this->post(route('agents.content.store', $business), ['posts' => [self::POST]])->assertSessionHasNoErrors();
        $this->post(route('agents.content.store', $business), [
            'schedule' => '2027-02-01T00:15', 'posts' => [self::POST],
        ])->assertSessionHasNoErrors();
        $post = ContentPost::forCustomer($business)->latest('id')->firstOrFail();
        $this->post(route('agents.content.preview', [$business, $post]), ['revision' => $post->revision])->assertSessionHasNoErrors();
        $this->post(route('agents.execution.preview', $business), [
            'channel' => 'facebook', 'input' => ['message' => 'Another private message'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['live' => 1, 'posts' => ['2027-02' => 1], 'drafts' => ['2027-01' => 1]], $this->counts($business));
        $other = User::factory()->create();
        $business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other);
        $this->assertSame(['live' => 0, 'posts' => [], 'drafts' => []], $this->counts($business));
        $this->travel(16)->minutes();
        $this->actingAs($owner);
        $this->assertSame(['live' => 0, 'posts' => [], 'drafts' => ['2027-01' => 1]], $this->counts($business));
    }

    public function test_the_same_owner_sees_each_business_separately_and_foreign_users_see_nothing(): void
    {
        $owner = User::factory()->create();
        $business = $this->workspace($owner);
        $this->post(route('agents.content.store', $business), ['posts' => [self::POST]])->assertSessionHasNoErrors();
        $other = $this->workspace(User::factory()->create());
        $other->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);
        $this->assertSame(['2027-01' => 1], $this->counts($business)['drafts']);
        $this->assertSame([], $this->counts($other)['drafts']);
        $this->actingAs(User::factory()->create())->get(route('agents.workspace', $business))->assertNotFound();
    }
}
