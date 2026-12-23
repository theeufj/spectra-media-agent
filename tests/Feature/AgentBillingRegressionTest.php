<?php

namespace Tests\Feature;

use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\User;
use App\Services\AdSpendBillingService;
use App\Services\Billing\AdSpendQuote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\LegacyTestCase;

class AgentBillingRegressionTest extends LegacyTestCase
{
    use DatabaseTransactions;

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_retired_ad_price_still_covers_the_business_and_its_team_without_a_hire(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        $plan = Plan::updateOrCreate(['slug' => 'growth'], [
            'name' => 'Growth', 'price_cents' => 24900, 'billing_interval' => 'month',
            'is_active' => false, 'stripe_price_id' => 'price_growth_current',
        ]);
        $plan->forceFill(['legacy_stripe_price_ids' => ['price_growth_retired']])->save();
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $business = Customer::factory()->create(['service_type' => 'managed']);
        $owner->customers()->attach($business->id, ['role' => 'owner']);
        $member->customers()->attach($business->id, ['role' => 'member']);
        $this->subscribe($owner, 'price_growth_retired');
        AdSpendCredit::factory()->for($business)->create(['current_balance' => '117.25']);

        $this->assertTrue($business->hasPaidDeploymentAccess());
        $this->assertSame(['google', 'facebook', 'microsoft', 'linkedin'], $business->allowedPlatforms());
        $this->actingAs($member)->withSession(['active_customer_id' => $business->id])
            ->getJson(route('billing.ad-spend.balance'))->assertOk()->assertJsonPath('balance', '117.25');
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_the_setup_fee_unlocks_deployment_without_authorising_prepaid_ad_spend(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        $this->mock(AdSpendBillingService::class);
        $owner = User::factory()->create();
        $business = Customer::factory()->create(['service_type' => 'setup_only']);
        $owner->customers()->attach($business->id, ['role' => 'owner']);
        $campaign = Campaign::factory()->for($business)->create(['daily_budget' => 20]);
        $quote = AdSpendQuote::deployment($business, $campaign, null);
        $route = route('billing.ad-spend.setup-for-deployment');

        $this->assertFalse($business->hasPaidDeploymentAccess());
        $this->actingAs($owner)->withSession(['active_customer_id' => $business->id])
            ->postJson($route, $quote)->assertForbidden();

        $business->update(['setup_fee_paid_at' => now()]);
        $this->assertTrue($business->hasPaidDeploymentAccess());
        $response = $this->postJson($route, $quote)->assertUnprocessable();
        $this->assertStringContainsString('no prepayment', $response->json('error'));
        $this->assertFalse($business->adSpendCredit()->exists());
        $this->assertFalse($owner->subscriptions()->exists());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_switching_businesses_cannot_transfer_starter_funding_access_or_ad_credit(bool $enabled): void
    {
        config(['agent_work.enabled' => $enabled]);
        Setting::set('deployment_enabled', true, 'boolean');
        $this->mock(AdSpendBillingService::class);
        Plan::updateOrCreate(['slug' => 'starter'], [
            'name' => 'Starter', 'price_cents' => Plan::STARTER_MONTHLY_PRICE_CENTS,
            'billing_interval' => 'month', 'stripe_price_id' => 'price_starter_ads',
        ]);
        $owner = User::factory()->create(['subscription_status' => 'active']);
        $other = Customer::factory()->create();
        $ads = Customer::factory()->create();
        $owner->customers()->attach([$other->id, $ads->id], ['role' => 'owner']);
        $this->subscribe($owner, 'price_starter_ads', $ads);
        $credit = AdSpendCredit::factory()->for($ads)->create(['current_balance' => '39.50']);
        $campaign = Campaign::factory()->for($other)->create(['daily_budget' => 20]);

        $this->actingAs($owner)->withSession(['active_customer_id' => $ads->id])
            ->getJson(route('billing.ad-spend.balance'))->assertOk()->assertJsonPath('balance', '39.50');
        $this->withSession(['active_customer_id' => $other->id])
            ->getJson(route('billing.ad-spend.balance'))->assertNotFound();
        $this->postJson(route('billing.ad-spend.setup-for-deployment'), AdSpendQuote::deployment($other, $campaign, null))
            ->assertUnprocessable()->assertJsonPath('error', 'Choose a paid campaign plan before funding ads.');
        $this->assertFalse($other->adSpendCredit()->exists());
        $this->assertSame('39.50', $credit->fresh()->current_balance);
        $this->assertFalse($credit->transactions()->exists());
    }

    private function subscribe(User $owner, string $price, ?Customer $starterBusiness = null): void
    {
        DB::table('subscriptions')->insert([
            'user_id' => $owner->id, 'type' => 'default', 'stripe_id' => 'sub_ads_'.$owner->id,
            'stripe_status' => 'active', 'stripe_price' => $price, 'quantity' => 1,
            'starter_customer_id' => $starterBusiness?->id,
        ]);
    }
}
