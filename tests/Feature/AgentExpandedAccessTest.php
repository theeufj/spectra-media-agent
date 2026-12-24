<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\Mcp\Connections;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

final class AgentExpandedAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const CLARITY = 'https://www.clarity.ms/export-data/api/v1/project-live-insights?numOfDays=3';

    private const DASHBOARD = [
        ['metricName' => 'Traffic', 'information' => [['totalSessionCount' => '125', 'Url' => 'https://hidden-page.example/private']]],
        ['metricName' => 'DeadClickCount', 'information' => [['subTotal' => '27', 'sessionsWithMetricPercentage' => 12]]],
    ];

    private const ACCESS = ['consent' => true, 'tool_token' => 'hidden-token'];

    private Customer $business;

    private function workspace(array $roles): void
    {
        $this->withoutVite();
        config([
            'agent_work.enabled' => true,
            'services.google.credentials_path' => null,
            'services.openrouter.api_key' => null,
            'services.xai.api_key' => null,
        ]);
        Mail::fake();
        $owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($owner->email, $roles);
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
    }

    private function clarity(): array
    {
        $response = $this->get(route('agents.workspace', $this->business))->assertOk()->assertDontSee('hidden-');

        return collect($response->viewData('page')['props']['tools'])->sole('key', 'clarity');
    }

    private function share(string $tool, array $input): void
    {
        if (empty($input['insights'])) {
            $input['recipientIds'] = app(AgentTools::class)->recipientIds($this->business, $tool);
        }
        $this->post(route('agents.tools.share', [$this->business, $tool]), $input + ['consent' => true])
            ->assertSessionHasNoErrors()->assertRedirect(route('agents.workspace', $this->business));
    }

    private function runAndRead(AgentHire $hire): array
    {
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame('completed', $item->refresh()->status, $hire->role.' '.json_encode($item->failure));
        $reader = app(AgentReader::class);
        $latest = $reader->report($hire);
        $this->assertSame($item->uuid, $latest['work']['work_uuid']);
        $this->assertSame($latest, $reader->report($hire, $item->uuid));
        $this->assertStringNotContainsString('hidden-', json_encode($latest, JSON_THROW_ON_ERROR));

        return $latest['report'];
    }

    public function test_one_explicit_grant_supplies_clarity_evidence_to_all_seven_workers_and_their_mcp_reports(): void
    {
        $this->workspace(array_keys(config('agent_work.roles')));
        Http::fake([
            self::CLARITY => Http::response(self::DASHBOARD),
            'https://1.1.1.1/shop' => Http::response('<html><head><title>Cycles</title></head><body><h1>Repairs</h1></body></html>'),
            'https://8.8.8.8/shop' => Http::response('<html><body><h1>Mobile bicycle repairs</h1></body></html>'),
        ]);
        $this->share('competitor', ['competitor_url' => 'https://8.8.8.8/shop']);
        $this->share('brief', ['brief' => "Bicycle servicing\nFor Sydney commuters. Includes brake and gear checks. Request a quote."]);
        $this->share('budget', ['daily_budget' => '100']);
        $day = now('Australia/Sydney')->subDay()->toDateString();
        $this->share('performance', ['performance_csv' => "date,spend,clicks,conversions\n{$day},75.20,25,2"]);

        $hires = app(Connections::class)->hires($this->business);
        $this->assertCount(7, $hires);
        $tool = $this->clarity();
        $this->assertFalse($tool['insights']);
        $this->assertSame(['Conversion Manager'], $tool['agents']);
        $this->assertCount(6, $tool['insightAgents']);
        $this->assertSame($hires->keys()->all(), $tool['insightIds']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $tool['insightIds']]);
        $this->assertTrue($this->clarity()['insights']);
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', 'clarity')->sole();
        $this->assertSame($hires->pluck('id')->all(), $grant->hire_ids);
        $this->assertArrayNotHasKey('insightIds', $grant->credentials);
        foreach (app(Connections::class)->hires($this->business) as $hire) {
            $this->assertSame('active', $hire->status, $hire->role);
            $report = $this->runAndRead($hire);
            $metrics = array_column($report['metrics'], 'value', 'label');
            $this->assertSame('125', $metrics['Clarity sessions (72h)'] ?? null, $hire->role);
            $this->assertSame('27', $metrics['Clarity dead clicks (72h)'] ?? null, $hire->role);
            $this->assertStringContainsString('click heatmap', implode(' ', array_column($report['findings'], 'recommendation')), $hire->role);
        }
        // One validation, then one cached aggregate response for all seven jobs.
        $this->assertCount(2, Http::recorded(fn ($request) => $request->url() === self::CLARITY));
        $this->assertDatabaseMissing('agent_work_items', ['customer_id' => $this->business->id, 'action' => 'publish_tag']);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
    }

    public function test_expanded_scope_requires_the_exact_list_and_owner_consent_before_validating_a_token(): void
    {
        $this->workspace(['conversion_manager', 'reporting_analyst']);
        Http::fake([self::CLARITY => Http::response(self::DASHBOARD)]);
        $url = route('agents.tools.share', [$this->business, 'clarity']);
        $ids = $this->clarity()['insightIds'];
        $input = self::ACCESS + ['insights' => true, 'insightIds' => $ids];
        foreach ([
            [['consent' => false], 'consent'],
            [['insightIds' => []], 'insightIds'],
            [['insightIds' => [$ids[0]]], 'insights'],
            [['insightIds' => [$ids[0], $ids[0]]], 'insightIds.0'],
            [['insights' => false], 'insightIds'],
            [['write' => true], 'write'],
            [['funnel' => 'lead'], 'funnel'],
        ] as [$change, $error]) {
            $this->post($url, $change + $input)->assertSessionHasErrors($error)->assertSessionMissing('_old_input.tool_token');
        }
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, $input)->assertNotFound();
        $this->assertDatabaseMissing('agent_tool_grants', ['customer_id' => $this->business->id]);
        Http::assertNothingSent();
    }

    public function test_new_hires_are_excluded_until_reapproved_and_a_downgrade_cancels_old_work(): void
    {
        $this->workspace(['reporting_analyst']);
        Http::fake([self::CLARITY => Http::response(self::DASHBOARD)]);
        $url = route('agents.tools.share', [$this->business, 'clarity']);
        $this->post($url, self::ACCESS)->assertNotFound();
        $initial = self::ACCESS + ['insights' => true, 'insightIds' => $this->clarity()['insightIds']];
        $this->share('clarity', $initial);
        $analyst = $this->business->agentHires()->sole();
        $original = AgentToolGrant::forCustomer($this->business)->sole();
        $this->assertSame([$analyst->id], $original->hire_ids);
        $conversion = new AgentHire;
        $conversion->forceFill(['role' => 'conversion_manager', 'operator_managed' => true, 'settings' => [],
            'timezone' => $this->business->timezone, 'recurrence' => 'manual']);
        $this->business->agentHires()->save($conversion);
        $this->assertArrayNotHasKey('clarity', app(AgentTools::class)->forHire($conversion, $this->business));
        $this->post($url, $initial)->assertSessionHasErrors('insights');
        $this->assertTrue($original->is(AgentToolGrant::forCustomer($this->business)->sole()));
        Http::assertSentCount(1);

        $review = $this->clarity();
        $this->assertFalse($review['current']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $review['insightIds']]);
        $this->assertSame([$analyst->id, $conversion->id], AgentToolGrant::forCustomer($this->business)->sole()->hire_ids);
        $pending = $analyst->workItems()->where('status', 'queued')->sole();
        $this->share('clarity', self::ACCESS);
        $this->assertFalse($this->clarity()['insights']);
        $this->assertSame([$conversion->id], AgentToolGrant::forCustomer($this->business)->sole()->hire_ids);
        $this->assertSame('pending', $analyst->refresh()->status);
        $this->assertSame('cancelled', $pending->refresh()->status);
        (new RunAgentWork($this->business->id, $analyst->id, $pending->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        Http::assertSentCount(3);
        $report = $this->runAndRead($conversion->refresh());
        $this->assertSame([['label' => 'Clarity sessions (72h)', 'value' => '125']], $report['metrics']);
    }

    public function test_a_failed_expanded_source_keeps_other_evidence_and_mcp_redacts_the_provider_failure(): void
    {
        $this->workspace(['reporting_analyst']);
        Http::fake([
            self::CLARITY => Http::sequence()->push(self::DASHBOARD)->push('hidden-response', 429),
            'https://api.hubapi.com/crm/v3/objects/deals/search' => Http::response(['total' => 9]),
        ]);
        $this->share('hubspot', ['tool_token' => 'hidden-hubspot']);
        $this->share('clarity', self::ACCESS + ['insights' => true, 'insightIds' => $this->clarity()['insightIds']]);
        $hire = $this->business->agentHires()->sole();
        $report = $this->runAndRead($hire);
        $this->assertSame([['label' => 'HubSpot won deals', 'value' => '9']], $report['metrics']);
        $this->assertContains('A connected tool was unavailable', array_column($report['findings'], 'title'));
        $this->assertStringNotContainsString('Clarity project', json_encode($report, JSON_THROW_ON_ERROR));
        $this->delete(route('agents.tools.disconnect', [$this->business, 'clarity']))->assertRedirect();
        $this->assertArrayNotHasKey('clarity', app(AgentTools::class)->forHire($hire, $this->business));
        $this->assertSame($report['metrics'], $this->runAndRead($hire->refresh())['metrics']);
        $this->assertCount(2, Http::recorded(fn ($request) => $request->url() === self::CLARITY));
    }
}
