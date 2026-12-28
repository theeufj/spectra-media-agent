<?php

namespace Tests\Feature;

use App\Services\PortalAnalytics;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class PortalAnalyticsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_loader_is_opt_in_and_only_configured_on_the_portal_origin(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-ABCDEF1234']);
        $this->get('https://sitetospend.com/')->assertOk()
            ->assertSee('window.portalTag', false)
            ->assertSee("tag.src = 'https://www.googletagmanager.com/gtag/js?id=G-ABCDEF1234'", false)
            ->assertDontSee('src="https://www.googletagmanager.com', false);
        $this->get('https://sitetospend.com/privacy-policy')->assertOk()->assertSee('id="site-analytics"', false);
        $this->get('https://localhost/')->assertDontSee('window.portalTag', false);
        $this->get('http://sitetospend.com/')->assertDontSee('window.portalTag', false);
        config(['services.portal_analytics.measurement_id' => "G-ABCDEF1234';bad()"]);
        $this->get('https://sitetospend.com/')->assertDontSee('window.portalTag', false);
    }

    public function test_milestones_require_the_opted_in_visitor_and_recognised_action(): void
    {
        config(['services.portal_analytics.measurement_id' => 'G-ABCDEF1234']);
        foreach ([null, 'v1.no', 'yes', 'v1.yes'] as $cookie) {
            $this->get('https://sitetospend.com/')->assertOk();
            request()->cookies->set('sts_analytics', $cookie);
            PortalAnalytics::milestone('unexpected_data');
            $this->assertFalse(session()->has('portal_milestone'));
            PortalAnalytics::milestone('business_setup_complete');
            $this->assertSame($cookie === 'v1.yes', session()->has('portal_milestone'));
        }
    }
}
