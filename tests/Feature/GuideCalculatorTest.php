<?php

namespace Tests\Feature;

use App\Models\Plan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\LegacyTestCase;

class GuideCalculatorTest extends LegacyTestCase
{
    use DatabaseTransactions;

    public function test_only_the_site_to_spend_cost_guide_receives_a_purchasable_monthly_price(): void
    {
        $guide = '/blog/true-cost-of-managing-google-ads-yourself';
        $plan = Plan::updateOrCreate(['slug' => 'starter'], [
            'name' => 'Starter',
            'is_active' => true,
            'is_free' => false,
            'billing_interval' => 'month',
            'price_cents' => Plan::STARTER_MONTHLY_PRICE_CENTS,
            'stripe_price_id' => 'price_starter_guide',
        ]);
        $props = $this->get('https://sitetospend.com'.$guide)->assertOk()->viewData('page')['props'];
        $this->assertSame(Plan::STARTER_MONTHLY_PRICE_CENTS, $props['publicContent']['starterPriceCents']);
        $this->assertSame('Site to Spend', $props['meta']['schema'][0]['publisher']['name']);
        $this->assertSame('Site to Spend', $props['meta']['schema'][0]['author']['name']);

        $this->get('https://realpropertyads.com'.$guide)->assertStatus(301)->assertRedirect('https://sitetospend.com'.$guide);
        $otherProps = $this->get('https://sitetospend.com/blog/getting-started')->assertOk()->viewData('page')['props'];
        $this->assertArrayNotHasKey('starterPriceCents', $otherProps['publicContent']);

        $plan->update(['is_active' => false]);
        $props = $this->get('https://sitetospend.com'.$guide)->assertOk()->viewData('page')['props'];
        $this->assertNull($props['publicContent']['starterPriceCents']);
    }
}
