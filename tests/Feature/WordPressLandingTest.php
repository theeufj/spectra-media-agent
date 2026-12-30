<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\Execution\WordPressPage;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

final class WordPressLandingTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['host' => '1.1.1.1', 'page_id' => 17, 'username' => 'editor', 'application_password' => 'private-binding-value', 'allow_landing' => true];

    private const INPUT = ['landing_copy' => 'Bikes & repairs', 'cta_label' => 'Contact us', 'cta_path' => '/contact/', 'experiment_goal' => 'Increase form completions'];

    private const BODY = '<p>Original page</p>';

    private const HTML = "\n\n<p>Bikes &amp; repairs</p>\n\n<p><a href=\"https://1.1.1.1/contact/\">Contact us</a></p>";

    private const ENDPOINT = 'https://1.1.1.1/wp-json/wp/v2/pages/17*';

    private const PAGE = ['id' => 17, 'type' => 'page', 'status' => 'publish', 'password' => '', 'link' => 'https://1.1.1.1/shop',
        'modified_gmt' => '2026-10-23T12:34:56', 'title' => ['raw' => 'Shop'], 'content' => ['raw' => self::BODY]];

    private User $owner;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'google-secret']);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, ['seo_auditor', 'conversion_manager']);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
        app(AgentTools::class)->grant($this->owner, $this->business, 'ga4', 'properties/456', 'private-name', [
            'scope' => 'https://www.googleapis.com/auth/analytics.readonly', 'refresh_token' => 'private-refresh', 'insights' => true,
            'funnel' => 'lead', 'insightIds' => $this->business->agentHires()->pluck('uuid')->all(),
        ]);
        app(Destinations::class)->bind($this->business, 'wordpress', self::BINDING);
    }

    private function preview(array $input): MarketingExecution
    {
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'wordpress', 'input' => $input])
            ->assertSessionHasNoErrors()->assertRedirect();

        return MarketingExecution::forCustomer($this->business)->where('status', 'review')->sole();
    }

    private function runAction(MarketingExecution $action): void
    {
        $this->post(route('agents.execution.decide', [$this->business, $action]), ['decision' => 'approve', 'confirm' => true])
            ->assertSessionHasNoErrors()->assertRedirect();
        app(MarketingActions::class)->run($this->business->id, $action->id);
        $action->refresh();
    }

    private function launch(): MarketingExecution
    {
        $after = ['modified_gmt' => '2026-10-23T12:34:57', 'content' => ['raw' => self::BODY.self::HTML]] + self::PAGE;
        Http::fake([self::ENDPOINT => Http::sequence()->push(self::PAGE)->push(self::PAGE)->push(['id' => 17])->push($after)
            ->push($after)->push($after)->push(['id' => 17])->push(['modified_gmt' => '2026-10-23T12:34:58'] + self::PAGE)]);
        $action = $this->preview(self::INPUT);
        Http::assertSentCount(1);
        $this->assertSame(self::HTML, $action->preview['Append to page']);
        $this->assertStringNotContainsString(self::BODY, json_encode([$action->preview, $action->payload]));
        $this->assertSame(['landing_copy' => 'Bikes & repairs', 'cta_label' => 'Contact us'], $action->payload['changes']);
        $this->runAction($action);
        $this->assertSame('succeeded', $action->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === ['content' => self::BODY.self::HTML]);

        return $action;
    }

    public function test_owner_reviews_exact_append_and_separately_approves_verified_restore(): void
    {
        $action = $this->launch();
        $url = route('agents.execution.wordpress.experiment', [$this->business, $action]);
        $props = $this->get(route('agents.execution.index', $this->business))->assertOk()->viewData('page')['props'];
        $this->assertTrue($props['landingEnabled']);
        $this->assertSame($url, $props['history'][0]['experimentUrl']);
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->getJson($url)->assertNotFound();
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'wordpress', 'input' => ['restore_uuid' => $action->uuid]])->assertNotFound();
        $this->actingAs($this->owner);
        // A removal introduces no copy. Current rules still belong in the review digest.
        \App\Models\MarketingPlan::create([
            'customer_id' => $this->business->id, 'user_id' => $this->owner->id, 'revision' => 1,
            'status' => 'active', 'timezone' => 'Australia/Sydney', 'team' => [],
            'settings' => ['automation' => ['required_terms' => ['Our new offer']]]]);
        $restore = $this->preview(['restore_uuid' => $action->uuid]);
        $this->assertSame(self::HTML, $restore->preview['Remove from page']);
        Http::assertSentCount(5);
        $this->runAction($restore);
        $this->assertSame('succeeded', $restore->status);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->data() === ['content' => self::BODY]);
        Http::assertSentCount(8);
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'superseded');
    }

    public function test_opt_in_and_fixed_plain_text_link_shape_are_required_before_any_read(): void
    {
        Http::fake();
        $page = app(WordPressPage::class);
        foreach ([['landing_copy' => '[embed]'], ['cta_label' => '&lt;img&gt;'], ['cta_path' => '/wp-admin/'], ['cta_path' => '//another.host'],
            ['cta_path' => '/%2F'], ['cta_path' => "/form\npath"], ['cta_path' => '/go?u=external'], ['title' => 'mixed'], ['content' => 'html']] as $invalid) {
            $this->assertThrows(fn () => $page->prepare($this->business, self::BINDING, $invalid + self::INPUT), ExecutionBlocked::class);
        }
        $this->assertThrows(fn () => $page->prepare($this->business, ['allow_landing' => false] + self::BINDING, self::INPUT), ExecutionBlocked::class);
        Http::assertNothingSent();
    }

    public function test_sensitive_body_markup_and_same_second_external_edits_block_writes(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()->push(['content' => ['raw' => '<form><input></form>']] + self::PAGE)
            ->push(self::PAGE)->push(['content' => ['raw' => 'Edited']] + self::PAGE)]);
        $this->assertThrows(fn () => app(WordPressPage::class)->prepare($this->business, self::BINDING, self::INPUT), ExecutionBlocked::class);
        $action = $this->preview(self::INPUT);
        $this->runAction($action);
        $this->assertSame('blocked', $action->status);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    private function reading(int $completions, string $status = 'matched', bool $sampled = false): void
    {
        $hire = $this->business->agentHires()->where('role', 'conversion_manager')->sole();
        $item = $hire->workItems()->create([
            'customer_id' => $this->business->id, 'action' => 'reconcile', 'target' => $this->business->website, 'trigger' => 'manual',
            'request_key' => (string) Str::uuid(), 'scope_version' => $hire->scope_version,
            'status' => 'completed', 'deadline_at' => now()->addHour(),
        ]);
        $item->forceFill(['started_at' => now(), 'finished_at' => now(), 'input_coverage' => ['ga4' => ['website_status' => $status,
            'complete' => true, 'start' => now($hire->timezone)->subWeek()->toDateString(), 'end' => now($hire->timezone)->subDay()->toDateString()]]])->save();
        $item->record('completed', null, ['findings' => $sampled ? [['title' => 'GA4 sampling']] : [], 'metrics' => [
            ['label' => 'GA4 active users at session_start', 'value' => '100'],
            ['label' => 'GA4 active users at form_start', 'value' => '75'],
            ['label' => 'GA4 active users at form_submit', 'value' => (string) $completions],
            ['label' => 'GA4 funnel completion', 'value' => $completions.'%'],
        ]]);
    }

    public function test_uses_matching_complete_unsampled_reports_excludes_launch_day_and_rechecks_access(): void
    {
        $this->reading(10);
        $action = $this->launch();
        $url = route('agents.execution.wordpress.experiment', [$this->business, $action]);
        $this->travel(7)->days();
        $this->reading(35);
        $this->travel(1)->day();
        $this->reading(42, 'mismatch');
        $this->reading(55, sampled: true);
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('before.completed', 10)->assertJsonPath('after', null);
        $this->reading(24);
        $this->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('status', 'measured')
            ->assertJsonPath('before.rate', 10)->assertJsonPath('after.rate', 24)->assertJsonPath('delta', 14)->assertDontSee('private-name');
        $this->business->agentHires()->where('role', 'conversion_manager')->update(['status' => 'paused']);
        $this->getJson($url)->assertOk()->assertJsonPath('status', 'unavailable')->assertJsonMissingPath('before');
        app(Destinations::class)->bind($this->business, 'wordpress', null);
        $this->getJson($url)->assertNotFound();
        Http::assertSentCount(4);
    }
}
