<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyTestCase;

class AttributionDisclosureTest extends LegacyTestCase
{
    use DatabaseTransactions;

    public function test_campaign_report_does_not_send_the_tracking_signing_secret_to_the_browser(): void
    {
        $user = User::factory()->create(['subscription_status' => 'active']);
        $customer = Customer::factory()->create(['website' => 'https://example.com']);
        $user->customers()->attach($customer->id, ['role' => 'owner']);
        $campaign = Campaign::factory()->create(['customer_id' => $customer->id]);

        $this->actingAs($user)
            ->withSession(['active_customer_id' => $customer->id])
            ->get(route('campaigns.attribution', $campaign->uuid))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Campaigns/Attribution')
                ->where('trackingSetup.website_host', 'example.com')
                ->where('trackingSetup.snippet', '<script src="'.rtrim(config('app.url'), '/').'/js/spectra-pixel.js?v='.filemtime(public_path('js/spectra-pixel.js')).'" data-site-id="'.$customer->uuid.'" defer></script>')
                ->where('trackingSetup.gtm_snippet', fn (string $snippet) => str_contains($snippet, "pixel.setAttribute('data-site-id', siteId)")
                    && str_contains($snippet, $customer->uuid)
                    && str_contains($snippet, "var pixel = document.createElement('script')"))
                ->missing('pixelConfig'));
    }
}
