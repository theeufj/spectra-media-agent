<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentToolOnboardingTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    private Customer $business;

    private const SITE = 'https://1.1.1.1/shop';

    private const CLARITY = 'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=3';

    private const DEALS = 'https://api.hubapi.com/crm/v3/objects/deals/search';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $this->owner = User::factory()->create();
    }

    private function workspace(array $roles): void
    {
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, $roles);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->post(route('agents.setup', $this->business), ['website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney'])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
        $this->business->refresh();
        $this->assertSame(self::SITE, $this->business->website);
        $this->assertSame('1.1.1.1', $this->business->name);
        $this->assertFalse($this->business->hasAdvertising());
    }

    private function share(string $tool, array $input): void
    {
        $this->post(route('agents.tools.share', [$this->business, $tool]), $input + ['consent' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
    }

    private function runHire(string $role): array
    {
        $hire = $this->business->agentHires()->where('role', $role)->sole();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        $job = new RunAgentWork($this->business->id, $hire->id, $item->id);
        $job->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, json_encode($item->failure));

        return $item->events()->where('event', 'completed')->sole()->evidence;
    }

    public function test_all_seven_start_only_when_ready_with_no_ad_setup_or_implicit_writes(): void
    {
        Http::fake([
            self::SITE => Http::response('<html><head><title>Cycles</title></head><body><h1>Repairs</h1></body></html>'),
            'https://8.8.8.8/shop' => Http::response('<html><body><h1>Repairs today</h1></body></html>'),
        ]);
        $this->workspace(array_keys(config('agent_work.roles')));
        $this->assertSame(5, $this->business->agentHires()->where('status', 'pending')->count());
        Queue::assertPushed(RunAgentWork::class, 2);
        Queue::assertCount(2);
        $this->assertSame('SEO audit', $this->runHire('seo_auditor')['title']);
        $this->assertSame('Tag installation check', $this->runHire('tag_manager')['title']);

        $this->share('competitor', ['competitor_url' => 'https://8.8.8.8/shop']);
        $this->assertNotEmpty($this->runHire('competitor_analyst')['findings']);
        $this->share('brief', ['brief' => 'Bicycle repairs']);
        $this->assertNotEmpty($this->runHire('ad_creative_producer')['findings']);
        $this->share('events', ['events_csv' => "source,reference\nprovider,sale1\nwebsite,sale1"]);
        $this->assertSame('1', $this->runHire('conversion_manager')['metrics'][1]['value']);

        $this->share('budget', ['daily_budget' => '100']);
        $this->assertSame(2, $this->business->agentHires()->where('status', 'pending')->count());
        $day = now('Australia/Sydney')->subDay()->toDateString();
        $this->share('performance', ['performance_csv' => "date,spend,clicks,conversions\n{$day},75.20,25,2"]);
        $this->assertSame('75.20', $this->runHire('reporting_analyst')['metrics'][0]['value']);
        $this->assertNotEmpty($this->runHire('paid_media_manager')['findings']);
        $this->assertSame(7, $this->business->agentHires()->where('status', 'active')->count());
        foreach ($this->business->agentHires as $hire) {
            $this->assertSame(app(AgentCatalogue::class)->role($hire->role)->actions()[0], $hire->rules()->sole()->action);
            $this->assertStringNotContainsString('sale1', json_encode($hire->settings));
            $this->assertFalse($hire->monitored());
        }
        Http::assertSentCount(4);
        $this->assertFalse(AgentWorkItem::where('action', 'publish_tag')->exists());
    }

    public function test_reports_use_the_selected_ga4_property_and_disconnect_invalidates_queued_work(): void
    {
        $this->workspace(['reporting_analyst', 'conversion_manager']);
        Queue::assertNothingPushed();
        config(['services.google.client_id' => 'test', 'services.google.client_secret' => 'secret']);
        $scope = 'https://www.googleapis.com/auth/analytics.readonly';
        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'client-secret', 'scope' => $scope, 'token_type' => 'Bearer']),
            'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport' => Http::response(['rows' => [
                ['metricValues' => [['value' => '51'], ['value' => '46'], ['value' => '3']]],
            ]]),
        ]);
        $grant = app(AgentTools::class)->grant($this->owner, $this->business, 'ga4', 'properties/123', 'Web', ['scope' => $scope, 'refresh_token' => 'private']);
        $this->assertCount(2, $grant->hire_ids);
        Queue::assertPushed(RunAgentWork::class, 2);
        $this->assertSame('51', $this->runHire('reporting_analyst')['metrics'][0]['value']);
        $pending = AgentWorkItem::where('status', 'queued')->sole();
        $this->delete(route('agents.tools.disconnect', [$this->business, 'ga4']))->assertRedirect();
        $this->assertFalse(AgentToolGrant::exists());
        $this->assertSame('cancelled', $pending->refresh()->status);
        (new RunAgentWork($pending->customer_id, $pending->agent_hire_id, $pending->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        Http::assertSentCount(2);
        $this->assertSame(2, $this->business->agentHires()->where('status', 'pending')->count());
        $this->assertSame(1, AgentWorkItem::where('status', 'completed')->count());
    }

    public function test_clarity_and_hubspot_are_validated_encrypted_and_limited_to_the_intended_agents(): void
    {
        $this->workspace(['conversion_manager', 'reporting_analyst']);
        Http::fake([
            self::CLARITY => Http::response([['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '98', 'Other' => 'hidden-data']]]]),
            self::DEALS => Http::response(['total' => 7, 'results' => [['id' => 'hidden-data']]]),
        ]);
        $this->share('clarity', ['tool_token' => 'secret-clarity']);
        $this->assertCount(1, AgentToolGrant::sole()->hire_ids);
        $this->share('hubspot', ['tool_token' => 'secret-hubspot']);
        foreach (AgentToolGrant::all() as $grant) {
            $this->assertStringNotContainsString('secret-', $grant->getRawOriginal('credentials'));
        }
        $report = $this->runHire('conversion_manager');
        $this->assertSame(['98', '7'], array_column($report['metrics'], 'value'));
        $this->assertSame(['7'], array_column($this->runHire('reporting_analyst')['metrics'], 'value'));
        $this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('secret-')->assertDontSee('hidden-data')
            ->assertInertia(fn (Assert $page) => $page->where('tools.2.current', true)->missing('tools.2.credentials'));
        Http::assertSentCount(5);
        Http::assertSent(fn ($r) => $r->url() === self::DEALS && $r['filterGroups'][0]['filters'][0] === [
            'propertyName' => 'hs_is_closed_won', 'operator' => 'EQ', 'value' => 'true',
        ]);
    }

    public function test_non_owners_wrong_tools_and_unverified_manager_accounts_are_rejected(): void
    {
        $this->workspace(['reporting_analyst']);
        $this->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $p) => $p->has('tools', 4));
        $this->post(route('agents.tools.share', [$this->business, 'google_ads']), ['account' => '1234567890', 'consent' => true])->assertNotFound();
        $this->post(route('agents.tools.share', [$this->business, 'ga4']), ['consent' => true, 'resource_id' => 'properties/123'])->assertNotFound();
        $this->post(route('agents.google.start', [$this->business, 'gtm']))->assertNotFound();
        $url = route('agents.tools.share', [$this->business, 'hubspot']);
        $this->post($url, ['write' => true, 'consent' => true])->assertSessionHasErrors('write');
        $this->post($url, ['tool_token' => 'secret'])->assertSessionHasErrors('consent')->assertSessionMissing('_old_input.tool_token');
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, ['consent' => true])->assertNotFound();
        $this->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $p) => $p->missing('tools')->where('canApprove', false));
        $this->actingAs(User::factory()->create())->post($url, ['consent' => true])->assertNotFound();
        $this->actingAs($this->owner)->withSession(['impersonate_user_id' => $this->owner->id])->post($url)->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_invalid_tokens_and_forged_profile_updates_cannot_change_grants_or_website(): void
    {
        $this->workspace(['conversion_manager']);
        Http::fake([self::CLARITY => Http::response(['error' => 'dont-echo-this'], 403)]);
        $this->post(route('agents.tools.share', [$this->business, 'clarity']), ['consent' => true, 'tool_token' => 'declined'])
            ->assertSessionHasErrors('tool_token')->assertSessionMissing('_old_input.tool_token');
        $this->post(route('agents.setup', $this->business), ['website' => 'https://8.8.8.8', 'timezone' => 'UTC'])
            ->assertSessionHasErrors('website');
        $this->assertSame(self::SITE, $this->business->refresh()->website);
        $this->assertFalse(AgentToolGrant::exists());
    }
}
