<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketingDestination;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\GooglePublishing;
use App\Services\AgentWork\Execution\MetaPublishing;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class PublishingAccessTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        config(['agent_work.enabled' => true, 'services.agent_meta_publish.client_id' => '123456',
            'services.agent_meta_publish.client_secret' => 'secret', 'services.facebook.graph_version' => 'v25.0',
            'services.agent_google_business.client_id' => 'publishing', 'services.agent_google_business.client_secret' => 'publishing-secret']);
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['ad_creative_producer', 'seo_auditor']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh()->agentHires()->update(['status' => 'active']);
    }

    private function url(string $action, ?string $provider = null): string
    {
        return route('agents.publishing.'.$action, array_filter([$this->business, $provider]));
    }

    private function start(string $provider = 'meta'): string
    {
        $channels = $provider === 'meta' ? ['facebook', 'instagram'] : ['google_business_profile'];
        $response = $this->post($this->url('connect', $provider), compact('channels'), ['X-Inertia' => 'true'])->assertStatus(409);
        parse_str(parse_url($response->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $params);
        $this->assertSame(route('agents.publishing.callback', $provider), $params['redirect_uri']);
        $this->assertSame('S256', $params['code_challenge_method']);

        return $params['state'];
    }

    private function oauthCallback(string $provider, string $state): string
    {
        return route('agents.publishing.callback', [$provider, 'state' => $state, 'code' => 'private-code']);
    }

    private function picker(string $provider = 'meta'): array
    {
        $state = $this->start($provider);
        $meta = $provider === 'meta';
        $options = $meta ? [
            ['channel' => 'facebook', 'label' => 'Page A', 'binding' => ['page_id' => '123', 'page_token' => 'private-page']],
            ['channel' => 'instagram', 'label' => '@local', 'binding' => ['page_id' => '123', 'instagram_id' => '789', 'page_token' => 'private-page']],
            ['channel' => 'facebook', 'label' => 'Page B', 'binding' => ['page_id' => '124', 'page_token' => 'private-other']],
        ] : [
            ['channel' => 'google_business_profile', 'label' => 'Shop A', 'binding' => ['account_id' => '111', 'location_id' => '222', 'refresh_token' => 'private-refresh']],
        ];
        $class = $meta ? MetaPublishing::class : GooglePublishing::class;
        $service = $this->getMockBuilder($class)->onlyMethods(['choices'])->getMock();
        $service->expects($this->once())->method('choices')->with(route('agents.publishing.callback', $provider), 'private-code',
            $meta ? ['facebook', 'instagram'] : ['google_business_profile'], $this->isType('string'))->willReturn($options);
        $this->app->instance($class, $service);
        $callback = $this->oauthCallback($provider, $state);
        $this->get($callback)->assertRedirect(route('agents.content.index', $this->business))->assertSessionMissing('publishingError');
        $this->get($callback)->assertForbidden();
        $result = $this->get(route('agents.content.index', $this->business))->assertOk()
            ->assertDontSee('private-page')->assertDontSee('private-refresh')->assertDontSee('private-code')
            ->assertInertia(fn (Assert $page) => $page->has('publishing.pending.options', count($options))->missing('publishing.pending.options.0.binding'));
        $this->assertFalse(MarketingDestination::forCustomer($this->business)->exists());

        return $result->inertiaProps('publishing.pending');
    }

    public function test_only_the_owners_original_meta_request_can_opt_in_to_business_portfolio_access(): void
    {
        $channels = ['facebook'];
        $this->post($this->url('connect', 'google'), ['channels' => ['google_business_profile'], 'business_portfolio' => true])
            ->assertSessionHasErrors('business_portfolio');
        $this->post($this->url('connect', 'meta'), ['channels' => $channels, 'business_portfolio' => 'yes'])
            ->assertSessionHasErrors('business_portfolio');

        foreach ([false, true] as $optedIn) {
            $response = $this->post($this->url('connect', 'meta'), ['channels' => $channels, 'business_portfolio' => $optedIn],
                ['X-Inertia' => 'true'])->assertStatus(409);
            parse_str(parse_url($response->headers->get('X-Inertia-Location'), PHP_URL_QUERY), $params);
            $this->assertSame($optedIn, in_array('business_management', explode(',', $params['scope']), true));
            $service = $this->getMockBuilder(MetaPublishing::class)->onlyMethods(['choices'])->getMock();
            $service->expects($this->once())->method('choices')->with(route('agents.publishing.callback', 'meta'), 'private-code',
                $channels, $this->isType('string'), $optedIn)->willReturn([]);
            $this->app->instance(MetaPublishing::class, $service);
            $this->get($this->oauthCallback('meta', $params['state']).'&business_portfolio='.(int) ! $optedIn)
                ->assertRedirect()->assertSessionHas('publishingError');
        }
        $this->assertFalse(MarketingDestination::forCustomer($this->business)->exists());
        Http::assertNothingSent();
    }

    public function test_one_meta_consent_can_connect_two_accounts_and_disconnect_only_one(): void
    {
        $picker = $this->picker();
        $selection = ['id' => $picker['id'], 'choices' => array_column(array_slice($picker['options'], 0, 2), 'id')];
        $this->post($this->url('select'), $selection)->assertSessionMissing('publishingError')->assertRedirect();
        $bound = MarketingDestination::forCustomer($this->business)->get()->keyBy('channel');
        $this->assertCount(2, $bound);
        $this->assertSame('private-page', $bound['facebook']->binding['page_token']);
        $this->assertSame($this->owner->id, $bound['instagram']->binding['authorized_by']);
        $this->assertStringNotContainsString('private-page', $bound['facebook']->getRawOriginal('binding'));
        $this->get(route('agents.content.index', $this->business))->assertDontSee('private-page')->assertInertia(fn (Assert $page) => $page
            ->where('publishing.pending', null)->where('channels.instagram.connected', true)->where('channels.facebook.destination', 'Page #123'));
        $this->post($this->url('select'), $selection)->assertSessionHas('publishingError');
        $data = ['channel' => 'facebook', 'revision' => $bound['facebook']->revision];
        $this->post($this->url('disconnect'), $data)->assertSessionHasErrors('confirm');
        $this->post($this->url('disconnect'), ['confirm' => true, 'revision' => 999] + $data)->assertSessionHas('publishingError');
        $this->assertNotNull($bound['facebook']->refresh()->binding);
        $this->post($this->url('disconnect'), ['confirm' => true] + $data)->assertSessionMissing('publishingError');
        $this->assertNull($bound['facebook']->refresh()->binding);
        $this->assertNotNull($bound['instagram']->refresh()->binding);
        $this->assertFalse(MarketingExecution::forCustomer($this->business)->exists());
        $this->business->users()->detach($this->owner);
        $this->assertNull(app(Destinations::class)->hire($this->business, $bound['instagram']));
        Http::assertNothingSent();
    }

    public function test_google_connects_only_the_offered_location_and_never_exposes_refresh_credentials(): void
    {
        $picker = $this->picker('google');
        $this->post($this->url('select'), ['id' => $picker['id'], 'choices' => [$picker['options'][0]['id']],
            'binding' => ['location_id' => '444']])->assertSessionMissing('publishingError');
        $saved = MarketingDestination::forCustomer($this->business)->sole();
        $this->assertSame('222', $saved->binding['location_id']);
        $this->assertSame('private-refresh', $saved->binding['refresh_token']);
        $this->get(route('agents.content.index', $this->business))->assertDontSee('private-refresh')
            ->assertInertia(fn (Assert $page) => $page->where('channels.google_business_profile.connected', true)->where('channels.facebook.connected', false));
        Http::assertNothingSent();
    }

    public function test_channel_identity_and_state_are_restricted_to_the_authorising_owner(): void
    {
        $this->post($this->url('connect', 'meta'), ['channels' => ['google_business_profile']])->assertSessionHasErrors('channels.0');
        $this->post($this->url('connect', 'google'), ['channels' => ['google_ads']])->assertSessionHasErrors('channels.0');
        $state = $this->start();
        $this->get($this->oauthCallback('google', $state))->assertForbidden();
        $this->get($this->oauthCallback('meta', 'wrong-state'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->oauthCallback('meta', $state))->assertForbidden();
        $this->post($this->url('connect', 'meta'), ['channels' => ['facebook']])->assertNotFound();
        $this->actingAs($this->owner);
        $this->travel(11)->minutes();
        $this->get($this->oauthCallback('meta', $state))->assertSessionHas('publishingError');
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['cancel'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['expire'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['duplicate'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['fabricated'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['changed'])]
    public function test_rejected_selections_never_create_partial_connections(string $case): void
    {
        $picker = $this->picker();
        $id = $picker['id'];
        $choices = [$picker['options'][0]['id']];
        match ($case) {
            'cancel' => $this->post($this->url('cancel'), compact('id'))->assertSessionMissing('publishingError'),
            'expire' => $this->travel(11)->minutes(),
            'duplicate' => $choices[] = $picker['options'][2]['id'],
            'fabricated' => $choices[] = Str::uuid()->toString(),
            'changed' => $this->business->agentHires()->update(['status' => 'paused']),
            default => $this->fail('Unexpected test case'),
        };
        $this->post($this->url('select'), compact('id', 'choices'))->assertSessionHas('publishingError');
        $this->assertFalse(MarketingDestination::forCustomer($this->business)->exists());
    }
}
