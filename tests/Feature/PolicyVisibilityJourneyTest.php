<?php

namespace Tests\Feature;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyTestCase;

class PolicyVisibilityJourneyTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function workspace(string $serviceType = 'managed', bool $paid = true): Customer
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $customer = Customer::factory()->create([
            'website' => null, 'service_type' => $serviceType, 'setup_fee_paid_at' => $paid && $serviceType === 'setup_only' ? now() : null,
        ]);
        $customer->users()->attach($user, ['role' => 'owner']);
        $this->actingAs($user)->withSession(['active_customer_id' => $customer->id]);
        $this->withoutVite();

        return $customer;
    }

    private function pausedIncident(Customer $customer): Campaign
    {
        return Campaign::factory()->create([
            'customer_id' => $customer->id,
            'status' => CampaignStatus::Paused,
            'google_ads_campaign_id' => '12345',
            'policy_checks' => [
                'status' => 'issues',
                'checked_at' => '2026-10-03T00:21:00Z',
                'repair_status' => 'needs_website_repair',
                'issues' => [[
                    'platform' => 'google_ads',
                    'destination_issue' => true,
                    'ad_resource_name' => 'customers/123/adGroupAds/456~789',
                    'final_urls' => ['https://business.example/services'],
                    'policy_topics' => [['topic' => 'DESTINATION_NOT_WORKING', 'evidences' => [[
                        'type' => 'destination_not_working',
                        'expanded_url' => 'https://business.example/services',
                        'device' => 'DESKTOP',
                        'http_error_code' => 522,
                    ]]]],
                ]],
            ],
        ]);
    }

    public function test_campaign_review_exposes_paused_destination_incident_and_scopes_foreign_rows(): void
    {
        $customer = $this->workspace();
        $campaign = $this->pausedIncident($customer);
        $this->get(route('campaigns.show', $campaign))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Campaigns/Show')
            ->where('campaign.status', 'paused')
            ->where('policyStatus.status', 'issues')
            ->where('policyStatus.issues.0.policy_topics.0.evidences.0.http_error_code', 522));

        $foreign = Campaign::factory()->create();
        $this->get(route('campaigns.show', $foreign))->assertNotFound();
    }

    public function test_managed_dashboard_keeps_paused_policy_incidents_and_excludes_other_tenants(): void
    {
        $customer = $this->workspace();
        $campaign = $this->pausedIncident($customer);
        $foreignCustomer = Customer::factory()->create(['website' => null]);
        $this->pausedIncident($foreignCustomer);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Dashboard/Index')
            ->has('policyCampaigns', 1)
            ->where('policyCampaigns.0.id', $campaign->id)
            ->where('policyCampaigns.0.status', 'paused')
            ->where('policyCampaigns.0.policy_checks.issues.0.policy_topics.0.evidences.0.device', 'DESKTOP'));
    }

    public function test_single_plan_setup_signup_and_paid_handover_remain_separate(): void
    {
        $customer = $this->workspace('setup_only', paid: false);
        $this->get(route('dashboard'))->assertRedirect(route('subscription.pricing'));
        $customer->update(['setup_fee_paid_at' => now()]);
        $this->pausedIncident($customer);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Setup/Index')
            ->missing('policyOnly')
            ->has('journey')
            ->has('policyCampaigns', 1));
    }

    public function test_a_failed_pause_takes_priority_on_the_setup_dashboard(): void
    {
        $customer = $this->workspace('setup_only');
        $campaign = $this->pausedIncident($customer);
        $campaign->update(['spend_safety_hold' => ['reason' => 'setup_only_pause_unverified']]);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('journey.current_step.title', 'Pause not confirmed')
            ->where('journey.current_step.action_url', route('campaigns.deployment-status', $campaign))
            ->where('journey.checklist.1.done', false));
    }

    public function test_setup_dashboard_keeps_policy_evidence_without_a_subscription(): void
    {
        $customer = $this->workspace('setup_only', paid: false);
        $this->pausedIncident($customer);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Setup/Index')
            ->where('policyOnly', true)
            ->missing('journey')
            ->has('policyCampaigns', 1)
            ->where('policyCampaigns.0.policy_checks.status', 'issues')
            ->where('policyCampaigns.0.policy_checks.issues.0.final_urls.0', 'https://business.example/services'));
    }

    public function test_dashboard_omits_initial_pending_and_resolved_unknown_states_without_hiding_paused_issues(): void
    {
        $customer = $this->workspace('setup_only');
        $incident = $this->pausedIncident($customer);
        Campaign::factory()->count(26)->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Paused, 'google_ads_campaign_id' => '555', 'policy_checks' => null]);
        Campaign::factory()->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Paused, 'google_ads_campaign_id' => '777', 'policy_checks' => ['status' => 'clear', 'issues' => []]]);
        Campaign::factory()->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Ended, 'google_ads_campaign_id' => '888', 'policy_checks' => ['status' => 'unknown', 'issues' => []]]);
        Campaign::factory()->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Paused, 'google_ads_campaign_id' => '889',
            'policy_checks' => ['status' => 'unknown', 'issues' => [], 'platforms' => ['google_ads' => ['error' => 'The ads are still awaiting review.']]]]);
        Campaign::factory()->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Paused, 'google_ads_campaign_id' => '890',
            'policy_checks' => ['status' => 'unknown', 'issues' => [], 'last_incident' => ['issues' => $incident->policy_checks['issues'], 'resolved_at' => now()->toIso8601String()]]]);
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Setup/Index')
            ->has('policyCampaigns', 1)
            ->where('policyCampaignCount', 1)
            ->where('policyCampaigns.0.id', $incident->id)
            ->missing('policyCampaigns.0.reason'));
    }

    public function test_dashboard_keeps_unresolved_incidents_when_the_latest_check_is_unknown_and_counts_only_actionable_campaigns(): void
    {
        $customer = $this->workspace('setup_only');
        $incident = $this->pausedIncident($customer);
        $issues = $incident->policy_checks['issues'];
        Campaign::factory()->count(25)->create(['customer_id' => $customer->id, 'status' => CampaignStatus::Paused,
            'google_ads_campaign_id' => '555', 'policy_checks' => ['status' => 'unknown', 'issues' => [],
                'last_incident' => ['issues' => $issues, 'resolved_at' => null]]]);

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('policyCampaigns', 25)
            ->where('policyCampaignCount', 26)
            ->where('policyCampaigns.0.id', $incident->id));
    }

    public function test_admin_campaign_detail_exposes_the_same_persisted_unknown_snapshot(): void
    {
        $customer = $this->workspace();
        $campaign = $this->pausedIncident($customer);
        $campaign->update(['policy_checks' => array_replace($campaign->policy_checks, ['status' => 'unknown'])]);
        $role = Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin']));
        $admin = User::factory()->create(['email_verified_at' => now()]);
        $admin->roles()->attach($role);
        $this->actingAs($admin)->get(route('admin.campaigns.show', $campaign))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Admin/CampaignDetail')
            ->where('policyStatus.status', 'unknown')
            ->where('policyStatus.issues.0.policy_topics.0.evidences.0.http_error_code', 522));
    }
}
