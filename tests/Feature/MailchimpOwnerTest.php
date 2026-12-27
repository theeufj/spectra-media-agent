<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MailchimpOwnerTest extends TestCase
{
    use DatabaseTransactions;

    private const BINDING = ['api_key' => 'privatekey-us18', 'list_id' => 'a123', 'max_recipients' => 3];

    private const URL = 'https://us18.api.mailchimp.com/3.0/';

    private Customer $business;

    private string $picker;

    private array $campaign = [
        'id' => 'c123', 'status' => 'save', 'type' => 'regular', 'emails_sent' => 0,
        'recipients' => ['list_id' => 'a123', 'list_name' => 'Monthly updates', 'recipient_count' => 2],
        'settings' => ['subject_line' => 'January news', 'reply_to' => 'news@example.org', 'from_name' => 'Local Store'],
        'tracking' => ['opens' => true, 'html_clicks' => true],
    ];

    private array $report = [
        'id' => 'c123', 'list_id' => 'a123', 'type' => 'regular', 'emails_sent' => 2,
        'bounces' => ['hard_bounces' => 0, 'soft_bounces' => 1], 'opens' => ['unique_opens' => 1],
        'clicks' => ['unique_subscriber_clicks' => 1], 'unsubscribed' => 0, 'abuse_reports' => 0,
        'extra' => 'private@example.org',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($owner->email, ['ad_creative_producer']);
        $this->business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh();
        $this->post(route('agents.tools.share', [$this->business, 'brief']), [
            'brief' => 'Mobile bicycle repairs',
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'brief'), 'consent' => true,
        ])->assertSessionHasNoErrors();
        app(Destinations::class)->bind($this->business, 'mailchimp', self::BINDING);
        $this->picker = route('agents.execution.mailchimp.drafts', $this->business);
    }

    public function test_picker_only_returns_safe_choices_for_the_bound_audience_and_never_creates_a_preview(): void
    {
        $rows = [$this->campaign];
        foreach ([['id' => '../id'], ['type' => 'rss'], ['status' => 'schedule'], ['emails_sent' => 1],
            ['recipients' => ['list_id' => 'other']], ['recipients' => ['recipient_count' => 4]],
            ['recipients' => ['segment_opts' => ['saved_segment_id' => 123]]], ['settings' => ['auto_tweet' => true]],
            ['settings' => ['subject_line' => '']]] as $invalid) {
            $rows[] = array_replace_recursive($this->campaign, $invalid);
        }
        Http::fake([self::URL.'campaigns?*' => Http::response(['campaigns' => $rows, 'total_items' => count($rows)])]);
        $this->getJson($this->picker.'?page=0')->assertUnprocessable();
        $response = $this->getJson($this->picker)->assertOk();
        $response->assertExactJson(['page' => 1, 'more' => false, 'limit' => 3, 'checked_at' => $response->json('checked_at'),
            'drafts' => [['id' => 'c123', 'subject' => 'January news', 'count' => 2]]]);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r['list_id'] === 'a123'
            && $r['status'] === 'save' && $r['type'] === 'regular');
        $this->assertFalse(MarketingExecution::forCustomer($this->business)->exists());
    }

    private function approvedSend(): MarketingExecution
    {
        Http::fake(function (Request $request) {
            $path = explode('?', $request->url())[0];
            if ($request->method() === 'POST' && $path === self::URL.'campaigns/c123/actions/send') {
                $this->campaign['status'] = 'sending';

                return Http::response('', 204);
            }

            return Http::response(match ([$request->method(), $path]) {
                ['GET', self::URL.'campaigns/c123'] => $this->campaign,
                ['GET', self::URL.'campaigns/c123/content'] => ['html' => '<p>News!</p>'],
                ['GET', self::URL.'campaigns/c123/send-checklist'] => ['is_ready' => true],
                ['GET', self::URL.'lists/a123/members'] => ['list_id' => 'a123', 'total_items' => 2, 'members' => array_map(fn ($id) => [
                    'id' => str_repeat($id, 32), 'list_id' => 'a123', 'status' => 'subscribed', 'last_changed' => '2026-12-30',
                ], ['a', 'b'])],
                ['GET', self::URL.'reports/c123'] => $this->report,
                default => self::fail('Unexpected Mailchimp request.'),
            });
        });
        $this->post(route('agents.execution.preview', $this->business), [
            'channel' => 'mailchimp', 'input' => ['campaign_id' => 'c123'],
        ])->assertSessionHasNoErrors();
        $action = MarketingExecution::forCustomer($this->business)->sole();
        $this->assertSame('review', $action->status);
        $this->getJson(route('agents.execution.mailchimp.results', [$this->business, $action]))->assertNotFound();
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        $this->post(route('agents.execution.decide', [$this->business, $action]), [
            'decision' => 'approve', 'confirm' => true,
        ])->assertSessionHasNoErrors();
        (new ExecuteMarketingAction($this->business->id, $action->id))->handle(app(MarketingActions::class));
        $this->assertSame('succeeded', $action->refresh()->status);

        return $action;
    }

    public function test_owner_checks_a_send_in_progress_then_sees_only_verified_totals_without_replaying_the_send(): void
    {
        $action = $this->approvedSend();
        $receipt = $action->receipt;
        $url = route('agents.execution.mailchimp.results', [$this->business, $action]);
        $props = $this->get(route('agents.execution.index', $this->business))->assertOk()->viewData('page')['props'];
        $this->assertSame($url, $props['history'][0]['resultsUrl']);
        $this->assertSame($this->picker, $props['draftsUrl']);
        $this->getJson($url)->assertOk()->assertJson(['status' => 'sending', 'count' => 2, 'sent' => 0]);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/reports/'));
        $this->campaign['status'] = 'sent';
        $this->campaign['emails_sent'] = 2;
        $response = $this->getJson($url)->assertOk();
        $response->assertExactJson(['status' => 'sent', 'sent' => 2, 'opens' => 1, 'clicks' => 1, 'hard' => 0,
            'soft' => 1, 'unsubscribed' => 0, 'complaints' => 0, 'checked_at' => $response->json('checked_at')]);
        $this->campaign['tracking'] = ['opens' => false, 'html_clicks' => false];
        $this->getJson($url)->assertOk()->assertJsonMissingPath('opens')->assertJsonMissingPath('clicks');
        $this->assertSame($receipt, $action->refresh()->receipt);
        $this->assertCount(1, Http::recorded(fn (Request $r) => $r->method() === 'POST'));
    }

    public function test_a_different_campaign_inconsistent_totals_or_a_rebound_destination_cannot_supply_results(): void
    {
        $action = $this->approvedSend();
        $url = route('agents.execution.mailchimp.results', [$this->business, $action]);
        $this->campaign['status'] = 'sent';
        $this->campaign['emails_sent'] = 2;
        $report = $this->report;
        foreach ([['id' => 'other'], ['list_id' => 'other'], ['emails_sent' => 3], ['opens' => ['unique_opens' => -1]],
            ['bounces' => ['hard_bounces' => 2, 'soft_bounces' => 1]]] as $diff) {
            $this->report = $diff + $report;
            $this->getJson($url)->assertUnprocessable()->assertDontSee('private@example.org');
        }
        $this->report = $report;
        $this->campaign['settings']['subject_line'] = 'New subject';
        $this->getJson($url)->assertUnprocessable();
        $requests = Http::recorded()->count();
        app(Destinations::class)->bind($this->business, 'mailchimp', ['api_key' => 'replacement-us18'] + self::BINDING);
        $this->getJson($url)->assertNotFound();
        Http::assertSentCount($requests);
    }

    public function test_foreign_users_cannot_fetch_the_picker_or_an_approved_send(): void
    {
        $action = $this->approvedSend();
        $requests = Http::recorded()->count();
        $this->actingAs(User::factory()->create());
        $this->getJson($this->picker)->assertNotFound();
        $this->getJson($this->picker.'?page=0')->assertNotFound();
        $this->getJson(route('agents.execution.mailchimp.results', [$this->business, $action]))->assertNotFound();
        Http::assertSentCount($requests);
    }

    public function test_receipts_are_private_to_the_requesting_owner_and_original_assignment(): void
    {
        $action = $this->approvedSend();
        $url = route('agents.execution.mailchimp.results', [$this->business, $action]);
        $requests = Http::recorded()->count();
        $owner = auth()->user();
        $other = User::factory()->create();
        $this->business->users()->attach($other, ['role' => 'owner']);
        $this->actingAs($other)->getJson($url)->assertNotFound();
        $this->business->agentHires()->whereKey($action->agent_hire_id)->increment('scope_version');
        $this->actingAs($owner)->getJson($url)->assertNotFound();
        Http::assertSentCount($requests);
    }

    public function test_provider_errors_are_redacted_and_a_revocation_during_the_read_discards_the_response(): void
    {
        Http::fakeSequence()->push(['error' => 'private@example.org'], 503)->pushResponse(function () {
            app(Destinations::class)->bind($this->business, 'mailchimp', null);

            return Http::response(['campaigns' => [$this->campaign], 'total_items' => 1]);
        });
        $this->getJson($this->picker)->assertUnprocessable()->assertDontSee('private@example.org');
        $this->getJson($this->picker)->assertNotFound()->assertDontSee('January news');
    }
}
