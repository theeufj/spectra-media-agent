<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentHires;
use App\Services\Customers\CreateBusinessWorkspace;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SeoAuditorOnboardingTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/services?region=sydney';

    private User $admin;

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->owner = User::factory()->create(['subscription_status' => 'active']);
        $this->business = Customer::factory()->create(['advertising_enabled' => false, 'website' => 'https://1.1.1.1']);
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        Mail::fake();
        Queue::fake();
        Http::fake();
    }

    public function test_invited_owner_sees_the_assignment_but_cannot_start_ad_setup_or_edit_it(): void
    {
        $hire = app(AgentHires::class)->assign($this->admin, $this->business, 'seo_auditor',
            ['url' => self::URL], ['audit' => 'automatic'], false, null, null);
        $this->actingAs($this->owner)->get(route('dashboard'))->assertRedirect(route('agents.workspace', $this->business));
        $this->put(route('customers.update', $this->business), ['name' => 'Changed', 'website' => 'https://8.8.8.8', 'advertising_enabled' => true])->assertNotFound();
        $this->assertSame(self::URL, $hire->fresh()->settings['url']);
        $this->assertFalse($this->business->fresh()->hasAdvertising());
        $this->post(route('customers.store'), ['name' => 'Self service'])->assertNotFound();
        config(['agent_work.enabled' => false]);
        $this->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page
            ->where('enabled', false)->where('hires.0.url', self::URL)->where('canApprove', false));
        $this->get(route('quick-start'))->assertRedirect(route('dashboard'));
        $this->post(route('quick-start.process'), ['website_url' => 'https://1.1.1.1'])->assertNotFound();
        $this->post(route('setup-fee.checkout'))->assertNotFound();
        $this->post(route('customers.gtm.provision', $this->business))->assertNotFound();
        $this->get(route('knowledge-base.index'))->assertRedirect(route('dashboard'));
        $this->post(route('seo.audit'), ['url' => self::URL])->assertNotFound();
        $this->assertFalse($this->business->campaigns()->exists());
        $this->assertFalse($this->owner->subscriptions()->exists());
        Queue::assertNothingPushed();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_an_existing_business_is_explicitly_selected_and_advertising_is_unchanged(): void
    {
        $ad = Customer::factory()->create(['website' => 'https://1.1.1.1']);
        $other = Customer::factory()->create();
        $this->owner->customers()->attach([$ad->id, $other->id], ['role' => 'owner']);
        config(['agent_work.customer_ids' => [$ad->id]]);
        Queue::fake();
        $before = $ad->fresh()->getAttributes();
        $payload = ['role' => 'seo_auditor', 'url' => self::URL, 'actions' => ['audit' => 'automatic']];
        $this->actingAs($this->admin)->post(route('admin.agents.assign', $ad), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('admin.agents.assign', $other), $payload)->assertNotFound();
        $this->assertSame($before, $ad->fresh()->getAttributes());
        $this->assertTrue($ad->agentHires()->exists());
        $this->assertFalse($other->agentHires()->exists());
        $this->assertTrue($ad->hasAdvertising());
        $this->assertTrue($ad->hasPaidDeploymentAccess());
        $this->actingAs($this->owner)->withSession(['active_customer_id' => $other->id])->get(route('agents.workspace', $ad))
            ->assertInertia(fn (Assert $page) => $page->where('business.uuid', $ad->uuid)->where('hires.0.url', self::URL));
        $this->post(route('admin.agents.assign', $ad), $payload)->assertForbidden();
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_an_agent_only_business_has_no_ad_rights_and_takes_no_ad_plan_slot(): void
    {
        $this->assertFalse($this->owner->hasSubscriptionAccess($this->business));
        $this->assertFalse($this->business->hasPaidDeploymentAccess());
        $ads = app(CreateBusinessWorkspace::class)->create($this->owner, ['name' => 'Advertising', 'website' => $this->business->website]);
        $this->assertFalse($ads->is($this->business));
        $this->assertTrue($ads->hasAdvertising());
        $this->actingAs($this->owner)->withSession(['active_customer_id' => $ads->id])
            ->post(route('customers.gtm.provision', $this->business))->assertNotFound();
    }

    public function test_private_urls_create_no_partial_workspace_or_hire(): void
    {
        $this->actingAs($this->admin)->post(route('admin.agents.store'), ['name' => 'Private website',
            'website' => 'http://127.0.0.1', 'timezone' => 'UTC'])->assertSessionHasErrors('website');
        $this->assertDatabaseMissing('customers', ['name' => 'Private website']);
        $this->post(route('admin.agents.assign', $this->business), ['url' => 'http://127.0.0.1', 'role' => 'seo_auditor',
            'actions' => ['audit' => 'automatic']])->assertSessionHasErrors('url');
        $this->assertFalse($this->business->agentHires()->exists());
        $this->actingAs(User::factory()->create())->get(route('agents.workspace', $this->business))->assertNotFound();
    }
}
