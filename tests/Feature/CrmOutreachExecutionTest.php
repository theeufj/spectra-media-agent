<?php

namespace Tests\Feature;

use App\Jobs\ExecuteMarketingAction;
use App\Models\Customer;
use App\Models\MarketingExecution;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Execution\Destinations;
use App\Services\AgentWork\Execution\ExecutionBlocked;
use App\Services\AgentWork\Execution\MarketingActions;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class CrmOutreachExecutionTest extends TestCase
{
    use DatabaseTransactions;

    private const HUB = ['portal_id' => '678', 'pipeline_id' => 'default', 'owner_id' => '55', 'token' => 'private-app-token'];

    private const SERIES = ['api_key' => 'privatekey-us18', 'list_id' => 'abc', 'max_recipients' => 2, 'series' => ['first', 'second']];

    private Customer $business;

    private array $deal = [
        'id' => '789', 'archived' => false, 'updatedAt' => '2025-01-01T22:23:00Z',
        'properties' => ['pipeline' => 'default', 'hs_is_closed' => 'false', 'hubspot_owner_id' => null, 'notes_next_activity_date' => null],
    ];

    private array $task = [];

    private array $writes = [];

    private int $portal = 678;

    private bool $pending = false;

    private array $sent = [];

    private string $memberChanged = '2023-01-01T22:23:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($owner->email, ['crm_lifecycle_manager']);
        $this->business->users()->attach($owner, ['role' => 'owner']);
        CustomerScope::flush();
        $this->actingAs($owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->business->refresh();
        Queue::fake();
        Http::fake(function (Request $request) {
            if ($request->url() === 'https://api.hubapi.com/crm/v3/objects/deals/search' && $request->hasHeader('Authorization', 'Bearer reporting-only')) {
                return Http::response(['total' => 0, 'results' => []]);
            }

            return null;
        });
        $this->post(route('agents.tools.share', [$this->business, 'hubspot']), [
            'tool_token' => 'reporting-only', 'consent' => true,
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'hubspot'),
        ])->assertRedirect()->assertSessionHasNoErrors();
        Mail::fake();
    }

    private function hubspot(): void
    {
        app(Destinations::class)->bind($this->business, 'hubspot', self::HUB);
        Http::fake(['https://api.hubapi.com/*' => function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'PATCH' && $path === '/crm/v3/objects/deals/789') {
                $this->writes[] = $request->data();
                $this->deal['properties']['hubspot_owner_id'] = $request['properties']['hubspot_owner_id'];

                return Http::response($this->deal);
            }
            if ($request->method() === 'POST' && $path === '/crm/v3/objects/tasks') {
                $this->writes[] = $request->data();
                $this->task = ['id' => '987', 'archived' => false, 'properties' => $request['properties'],
                    'associations' => ['deals' => ['results' => [['id' => $request['associations'][0]['to']['id']]]]]];

                return Http::response($this->task, 201);
            }

            return Http::response(match ([$request->method(), $path]) {
                ['GET', '/account-info/v3/details'] => ['portalId' => $this->portal],
                ['GET', '/crm/v3/owners/55'] => ['id' => '55', 'userId' => 41, 'archived' => false, 'email' => 'never-display@example.com'],
                ['GET', '/crm/v3/objects/deals/789'] => $this->deal,
                ['POST', '/crm/v3/objects/deals/search'] => ['results' => [$this->deal]],
                ['GET', '/crm/v4/objects/deals/789/associations/tasks'] => ['results' => $this->pending ? [['toObjectId' => 10]] : []],
                ['POST', '/crm/v3/objects/tasks/batch/read'] => ['status' => 'COMPLETE', 'results' => [['id' => '10', 'archived' => false, 'properties' => ['hs_task_status' => 'NOT_STARTED']]]],
                ['GET', '/crm/v3/objects/tasks/987'] => $this->task,
                default => throw new \LogicException('Unexpected HubSpot request.'),
            });
        }]);
    }

    private function mailchimp(): void
    {
        app(Destinations::class)->bind($this->business, 'mailchimp', self::SERIES);
        Http::fake(['https://us18.api.mailchimp.com/3.0/*' => function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/3.0/lists/abc/members' && $request->method() === 'GET') {
                return Http::response(['list_id' => 'abc', 'total_items' => 1, 'members' => [
                    ['list_id' => 'abc', 'id' => str_repeat('b', 32), 'status' => 'subscribed', 'last_changed' => $this->memberChanged],
                ]]);
            }
            $id = explode('/', $path)[3];
            if ($request->method() === 'POST' && $path === "/3.0/campaigns/{$id}/actions/send") {
                $this->writes[] = $id;
                $this->sent[$id] = now()->toIso8601String();

                return Http::response('', 204);
            }

            return Http::response(match ($path) {
                "/3.0/campaigns/{$id}" => [
                    'id' => $id, 'status' => isset($this->sent[$id]) ? 'sent' : 'save', 'type' => 'regular',
                    'send_time' => $this->sent[$id] ?? '', 'emails_sent' => isset($this->sent[$id]) ? 1 : 0,
                    'recipients' => ['list_id' => 'abc', 'list_name' => 'Updates', 'recipient_count' => 1],
                    'settings' => ['subject_line' => 'Part '.$id, 'reply_to' => 'news@example.org', 'from_name' => 'Updates'],
                ],
                "/3.0/campaigns/{$id}/content" => ['html' => '<p>Offer information</p>', 'plain_text' => 'Offer information'],
                "/3.0/campaigns/{$id}/send-checklist" => ['is_ready' => true],
                default => throw new \LogicException('Unexpected Mailchimp request.'),
            });
        }]);
    }

    private function approve(string $channel, array $input): MarketingExecution
    {
        $before = $this->writes;
        $this->post(route('agents.execution.preview', $this->business), compact('channel', 'input'))->assertSessionHasNoErrors()->assertRedirect();
        $action = MarketingExecution::forCustomer($this->business)->where('status', 'review')->sole();
        self::assertNull($action->approved_at);
        self::assertStringNotContainsString('private', json_encode([$action->preview, $action->payload]));
        $this->post(route('agents.execution.decide', [$this->business, $action]), ['decision' => 'approve', 'confirm' => true])
            ->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('queued', $action->refresh()->status);
        self::assertSame($before, $this->writes);

        return $action;
    }

    private function execute(MarketingExecution $action, string $status = 'succeeded'): void
    {
        (new ExecuteMarketingAction($this->business->id, $action->id))->handle(app(MarketingActions::class));
        self::assertSame($status, $action->refresh()->status);
        self::assertNull($action->payload);
    }

    public function test_hubspot_picker_assignment_and_follow_up_each_require_approval_and_never_send_email(): void
    {
        $url = route('agents.execution.hubspot.deals', $this->business);
        $this->getJson($url)->assertNotFound();
        $this->hubspot();
        $this->getJson($url)->assertOk()->assertJsonPath('deals.0.action', 'assign')->assertDontSee('never-display')->assertDontSee('private-app-token');
        $this->execute($this->approve('hubspot', ['action' => 'assign', 'deal_id' => '789']));
        self::assertSame([['properties' => ['hubspot_owner_id' => '55']]], $this->writes);
        $this->getJson($url)->assertOk()->assertJsonPath('deals.0.action', 'follow_up');
        $input = ['action' => 'follow_up', 'deal_id' => '789'];
        $action = $this->approve('hubspot', $input);
        $this->execute($action);
        $this->execute($action);
        self::assertSame('987', $action->receipt['reference']);
        self::assertCount(2, $this->writes);
        self::assertSame('55', $this->writes[1]['properties']['hubspot_owner_id']);
        self::assertSame($action->preview['Due (UTC)'], $this->writes[1]['properties']['hs_timestamp']);
        self::assertSame(216, $this->writes[1]['associations'][0]['types'][0]['associationTypeId']);
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'hubspot', 'input' => $input])->assertSessionHasErrors('preview');
        Mail::assertNothingSent();
    }

    #[TestWith(['portal'])]
    #[TestWith(['pipeline'])]
    #[TestWith(['owner'])]
    #[TestWith(['closed'])]
    #[TestWith(['task'])]
    #[TestWith(['revision'])]
    #[TestWith(['activity'])]
    public function test_hubspot_revalidates_destination_deal_and_task_history_before_mutating(string $change): void
    {
        $this->deal['properties']['hubspot_owner_id'] = '55';
        $this->hubspot();
        $action = $this->approve('hubspot', ['action' => 'follow_up', 'deal_id' => '789']);
        match ($change) {
            'portal' => $this->portal = 999,
            'pipeline' => $this->deal['properties']['pipeline'] = 'other',
            'owner' => $this->deal['properties']['hubspot_owner_id'] = '66',
            'closed' => $this->deal['properties']['hs_is_closed'] = 'true',
            'task' => $this->pending = true,
            'revision' => $this->deal['updatedAt'] = '2025-02-02T22:23:00Z',
            'activity' => $this->deal['properties']['notes_next_activity_date'] = '2026-02-02T22:23:00Z',
            default => self::fail('Unknown deal change.'),
        };
        $this->execute($action, 'blocked');
        self::assertSame([], $this->writes);
    }

    public function test_series_requires_exact_order_separate_approval_and_a_day_between_sends(): void
    {
        $this->mailchimp();
        $url = route('agents.execution.mailchimp.drafts', $this->business);
        $this->getJson($url)->assertOk()->assertJsonCount(1, 'drafts')->assertJsonPath('drafts.0.id', 'first');
        $second = ['campaign_id' => 'second'];
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'mailchimp', 'input' => $second])->assertSessionHasErrors('preview');
        $approval = $this->approve('mailchimp', ['campaign_id' => 'first']);
        self::assertStringContainsString('Email 1 of 2', $approval->preview['Email series']);
        $this->execute($approval);
        $this->travel(23)->hours();
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'drafts');
        $this->post(route('agents.execution.preview', $this->business), ['channel' => 'mailchimp', 'input' => $second])->assertSessionHasErrors('preview');
        $this->travel(2)->hours();
        $this->getJson($url)->assertOk()->assertJsonPath('drafts.0.id', 'second');
        self::assertSame(['first'], $this->writes);
        $this->execute($this->approve('mailchimp', $second));
        self::assertSame(['first', 'second'], $this->writes);
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'drafts')->assertSee('Series complete');
    }

    #[TestWith(['changed_membership'])]
    #[TestWith(['prior_send_missing'])]
    #[TestWith(['prior_send_changed'])]
    public function test_series_rechecks_audience_and_previous_send_before_execution(string $change): void
    {
        $this->mailchimp();
        $this->execute($this->approve('mailchimp', ['campaign_id' => 'first']));
        $this->travel(25)->hours();
        $approval = $this->approve('mailchimp', ['campaign_id' => 'second']);
        if ($change === 'changed_membership') {
            $this->memberChanged = now()->subMinute()->toIso8601String();
        } elseif ($change === 'prior_send_missing') {
            unset($this->sent['first']);
        } else {
            $this->sent['first'] = now()->subHour()->toIso8601String();
        }
        $this->execute($approval, 'blocked');
        self::assertSame(['first'], $this->writes);
    }

    public function test_invalid_series_rejected_at_binding(): void
    {
        $this->expectException(ExecutionBlocked::class);
        app(Destinations::class)->bind($this->business, 'mailchimp', ['series' => ['first', 'FIRST']] + self::SERIES);
    }
}
