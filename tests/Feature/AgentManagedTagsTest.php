<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentHire;
use App\Models\AgentSiteIssue;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Pages\ManagedTags;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentManagedTagsTest extends TestCase
{
    use DatabaseTransactions;

    private const CONTAINER = 'accounts/1412/containers/7912';

    private const GTM = 'https://tagmanager.googleapis.com/tagmanager/v2/'.self::CONTAINER;

    private const PUBLIC_ID = 'GTM-A123';

    private Customer $customer;

    private AgentHire $hire;

    private ManagedTags $agent;

    private array $live;

    private array $candidate = [];

    private array $writes = [];

    private string $latest = '5';

    private string $failure = '';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_work.enabled' => true, 'agent_work.customer_ids' => [],
            'services.gtm.platform_account_id' => '1412',
            'services.gtm.platform_refresh_token' => 'gtm-refresh',
            'services.google.client_id' => 'platform',
            'services.google.client_secret' => 'test-secret',
        ]);
        $this->customer = Customer::factory()->createQuietly([
            'advertising_enabled' => false, 'website' => 'https://shop.example.com',
        ]);
        $this->hire = AgentHire::forceCreate([
            'customer_id' => $this->customer->id, 'operator_managed' => true, 'role' => 'tag_manager',
            'timezone' => 'UTC', 'status' => 'active', 'settings' => [
                'managed_gtm' => true, 'monitor' => true, 'container_id' => self::PUBLIC_ID,
                'url' => 'https://shop.example.com/book', 'event_name' => 'generate_lead', 'destination' => 'G-ABCD123',
            ],
        ]);
        $this->agent = app(ManagedTags::class);
        $this->live = [
            'path' => self::CONTAINER.'/versions/5', 'containerVersionId' => '5', 'fingerprint' => 'base',
            'container' => ['publicId' => self::PUBLIC_ID, 'path' => self::CONTAINER, 'usageContext' => ['web']],
            'tag' => [$this->tag('1'), $this->tag('8')],
            'trigger' => [['triggerId' => '30', 'type' => 'customEvent']],
            'variable' => [['variableId' => '123', 'name' => 'PRIVATE']],
        ];
        Http::fake(fn (Request $request) => $this->respond($request));
    }

    private function tag(string $id): array
    {
        return [
            'name' => 'PRIVATE source '.$id, 'tagId' => $id, 'type' => 'gaawe',
            'parameter' => [
                ['key' => 'eventName', 'type' => 'template', 'value' => 'generate_lead'],
                ['key' => 'measurementIdOverride', 'type' => 'template', 'value' => 'G-ABCD123'],
            ],
            'firingTriggerId' => ['30'], 'fingerprint' => 'tag-fp-'.$id,
        ];
    }

    public function test_read_access_alone_cannot_establish_container_ownership(): void
    {
        $this->artisan('agents:bind-gtm', [
            'business' => $this->customer->uuid, 'container' => '7912', 'publicId' => self::PUBLIC_ID,
        ])->assertFailed();
        Http::assertNothingSent();
        $this->assertEmpty($this->customer->refresh()->gtm_config);
    }

    private function bind(): void
    {
        $this->artisan('agents:bind-gtm', [
            '--confirm-ownership' => true, 'business' => $this->customer->uuid, 'container' => '7912', 'publicId' => self::PUBLIC_ID,
        ])->assertSuccessful();
        $this->customer->refresh();
    }

    public function test_agent_job_needs_owner_approval_before_publishing_and_retests_the_actual_container(): void
    {
        config(['browsershot.renderer_url' => null]);
        $operator = User::factory()->create();
        $operator->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $owner = User::factory()->create();
        $owner->customers()->attach($this->customer, ['role' => 'owner']);
        $this->customer->update(['website' => 'https://1.1.1.1']);
        $this->bind();
        $target = 'https://1.1.1.1/book';
        $this->hire->settings = MonitorSettings::validate(['url' => $target] + $this->hire->settings, 'tag_manager');
        $this->hire->save();
        $this->hire->rules()->create(['customer_id' => $this->customer->id, 'action' => 'inspect', 'mode' => 'automatic', 'target' => $target]);
        $run = function (AgentWorkItem $item) {
            app()->call([new RunAgentWork($this->customer->id, $this->hire->id, $item->id), 'handle']);
            $item->refresh();
        };
        $work = app(AgentWork::class);
        $scan = $work->request($operator, $this->customer, $this->hire, 'inspect', 'inspect1');
        $run($scan);
        $run($scan);
        $this->assertSame('completed', $scan->status);
        $this->assertSame('pause_duplicate', $scan->change_plan['kind']);
        $ticket = AgentSiteIssue::forCustomer($this->customer)->where('code', 'gtm_duplicate')->sole();
        $change = $work->requestTagChange($operator, $this->customer, $scan, $this->hire->scope_version);
        $run($change);
        $this->assertSame('awaiting_approval', $change->status);
        $this->assertSame([], $this->writes);
        $work->decide($owner, $this->customer, $change, true);
        $run($change);
        $run($change);
        $this->assertSame('completed', $change->status);
        $this->assertCount(4, $this->writes);
        $this->assertSame('restore_duplicate', $change->change_plan['kind']);
        $this->assertNull($ticket->refresh()->resolved_at);
        $retest = $this->hire->workItems()->where('status', 'queued')->where('action', 'inspect')->sole();
        $run($retest);
        $run($retest);
        $this->assertNotNull($ticket->refresh()->resolved_at);
        $this->assertNull($retest->change_plan);
        $undo = $work->requestTagChange($operator, $this->customer, $change, $this->hire->scope_version);
        $this->assertSame('awaiting_approval', $undo->status);
        $this->assertCount(4, $this->writes);
    }

    public function test_review_is_read_only_and_only_exact_candidate_can_be_published_and_restored(): void
    {
        $this->bind();
        $this->assertNull($this->customer->gtm_workspace_id);
        $this->assertFalse($this->customer->campaigns()->exists());
        $review = $this->agent->inspect($this->hire);
        $this->assertSame([], $this->writes);
        $this->assertSame('5', $review['version']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($review));
        $this->assertSame('gtm_duplicate', $review['issues'][0]['code']);
        $this->assertSame('8', $review['proposal']['tag_id']);
        $checks = 0;
        $result = $this->agent->apply($this->hire, array_reverse($review['proposal']), function () use (&$checks) {
            $checks++;
        });
        $this->assertSame(5, $checks);
        $this->assertSame('6', $result['version']);
        $this->assertTrue($this->live['tag'][1]['paused']);
        $this->assertArrayNotHasKey('paused', $this->live['tag'][0]);
        $this->assertSame([
            '/workspaces', '/workspaces/903/tags/8?fingerprint=tag-fp-8',
            '/workspaces/903:create_version', '/versions/6:publish?fingerprint=fp-6',
        ], $this->writes);
        $this->assertSame('restore_duplicate', $result['proposal']['kind']);
        $this->assertNull($this->agent->inspect($this->hire)['proposal']);
        $reverted = $this->agent->apply($this->hire, $result['proposal'], fn () => true);
        $this->assertSame('7', $reverted['version']);
        $this->assertFalse($this->live['tag'][1]['paused']);
        $this->assertNull($reverted['proposal']);
        $this->assertThrows(fn () => $this->agent->apply($this->hire, $review['proposal'], fn () => true), WorkUnavailable::class);
        $this->assertCount(8, $this->writes);
        $this->assertNull($this->customer->fresh()->gtm_workspace_id);
    }

    public function test_no_access_from_an_observed_id_or_a_binding_shared_with_a_deleted_business(): void
    {
        $this->customer->update(['gtm_container_id' => self::PUBLIC_ID]);
        $this->assertSame('Unknown', $this->agent->inspect($this->hire)['version']);
        Http::assertNothingSent();
        $this->bind();
        $foreign = Customer::factory()->createQuietly(['gtm_config' => ['container_path' => self::CONTAINER]]);
        $foreign->deleteQuietly();
        $this->assertSame('Unknown', $this->agent->inspect($this->hire)['version']);
        Http::assertSentCount(2);
        $this->artisan('agents:bind-gtm', [
            '--confirm-ownership' => true, 'business' => $this->customer->uuid, 'container' => '7912', 'publicId' => self::PUBLIC_ID,
        ])->assertFailed();
        $this->assertSame([], $this->writes);
    }

    public function test_wrong_public_id_and_container_owned_by_another_domain_are_rejected(): void
    {
        $this->artisan('agents:bind-gtm', [
            '--confirm-ownership' => true, 'business' => $this->customer->uuid, 'container' => '7912', 'publicId' => 'GTM-WRONG',
        ])->assertFailed();
        $this->live['container']['domainName'] = ['other.example.org'];
        $this->artisan('agents:bind-gtm', [
            '--confirm-ownership' => true, 'business' => $this->customer->uuid, 'container' => '7912', 'publicId' => self::PUBLIC_ID,
        ])->assertFailed();
        $this->assertEmpty($this->customer->refresh()->gtm_config);
        $this->assertSame([], $this->writes);
    }

    public function test_live_container_must_still_match_the_business_domain(): void
    {
        $this->bind();
        $this->live['container']['domainName'] = ['other.example.org'];
        $review = $this->agent->inspect($this->hire);
        $this->assertSame('Unknown', $review['version']);
        $this->assertSame('gtm_access', $review['issues'][0]['code']);
        $this->assertNull($review['proposal']);
        $this->assertSame([], $this->writes);
    }

    #[TestWith(['foreign'])]
    #[TestWith(['edited'])]
    #[TestWith(['tampered'])]
    #[TestWith(['version'])]
    #[TestWith(['revoked'])]
    #[TestWith(['disabled'])]
    #[TestWith(['unpublished'])]
    #[TestWith(['advertising'])]
    public function test_recheck_all_permissions_and_exact_configuration_before_any_gtm_write(string $failure): void
    {
        $this->bind();
        $plan = $this->agent->inspect($this->hire)['proposal'];
        match ($failure) {
            'foreign' => $this->customer->update(['gtm_account_id' => '12']),
            'edited' => $this->live['variable'][0]['name'] = 'changed',
            'tampered' => $plan['tag_id'] = '1',
            'version' => $this->live['fingerprint'] = 'updated',
            'revoked' => $this->customer->update(['website' => 'https://other.example.com']),
            'disabled' => config(['agent_work.enabled' => false]),
            'unpublished' => $this->latest = '8',
            'advertising' => $this->customer->forceFill(['advertising_enabled' => true])->saveQuietly(),
            default => $this->fail('Unknown failure scenario.'),
        };
        $this->assertThrows(fn () => $this->agent->apply($this->hire, $plan, fn () => true), WorkUnavailable::class);
        $this->assertSame([], $this->writes);
    }

    public function test_distinct_consent_triggers_destination_sequences_or_unpublished_changes_block_the_proposal(): void
    {
        $this->bind();
        $original = $this->live['tag'][1];
        foreach ([
            ['consentSettings' => ['consentStatus' => 'needed']],
            ['firingTriggerId' => ['31']],
            ['parameter' => [['key' => 'eventName', 'value' => 'generate_lead'], ['key' => 'measurementId', 'value' => 'G-OTHER']]],
            ['setupTag' => [['tagName' => 'Other']]],
        ] as $changes) {
            $this->live['tag'][1] = $changes + $original;
            $this->assertNull($this->agent->inspect($this->hire)['proposal']);
        }
        $this->live['tag'][1] = $original;
        $this->live['variable'][0]['parameter'] = [['type' => 'tagReference', 'value' => $original['name']]];
        $this->assertNull($this->agent->inspect($this->hire)['proposal']);
        unset($this->live['variable'][0]['parameter']);
        $this->latest = '6';
        $this->assertNull($this->agent->inspect($this->hire)['proposal']);
        $this->assertSame([], $this->writes);
    }

    #[TestWith(['concurrent'])]
    #[TestWith(['added_variable'])]
    #[TestWith(['wrong_candidate'])]
    #[TestWith(['compile'])]
    #[TestWith(['workspace'])]
    public function test_unrelated_or_conflicting_edits_never_reach_publish(string $failure): void
    {
        $this->bind();
        $plan = $this->agent->inspect($this->hire)['proposal'];
        $this->failure = $failure;
        $this->assertThrows(fn () => $this->agent->apply($this->hire, $plan, fn () => true), WorkUnavailable::class);
        $this->assertStringNotContainsString(':publish', implode(',', $this->writes));
    }

    public function test_late_revocation_prevents_publishing(): void
    {
        $this->bind();
        $plan = $this->agent->inspect($this->hire)['proposal'];
        $this->assertThrows(fn () => $this->agent->apply($this->hire, $plan, fn () => count($this->writes) < 3), WorkUnavailable::class);
        $this->assertCount(3, $this->writes);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_lost_publish_response_is_reconciled_without_retry_and_restore_refuses_later_changes(bool $published): void
    {
        $this->bind();
        $plan = $this->agent->inspect($this->hire)['proposal'];
        $this->failure = $published ? 'lost_response' : 'uncertain';
        if ($published) {
            $result = $this->agent->apply($this->hire, $plan, fn () => true);
            $this->assertSame('6', $result['version']);
            $this->live['variable'][0]['name'] = 'human_edit';
            $this->assertThrows(fn () => $this->agent->apply($this->hire, $result['proposal'], fn () => true), WorkUnavailable::class);
        } else {
            try {
                $this->agent->apply($this->hire, $plan, fn () => true);
                $this->fail('Unverified publish should stop.');
            } catch (WorkUnavailable $e) {
                $this->assertSame('gtm_unverified', $e->issueCode);
            }
        }
        $this->assertCount(4, $this->writes);
    }

    private function respond(Request $request)
    {
        if ($request->url() === 'https://1.1.1.1/book') {
            return Http::response('<body>Contact us <script src="https://www.googletagmanager.com/gtm.js?id=GTM-A123"></script></body>');
        }
        if ($request->url() === 'https://oauth2.googleapis.com/token') {
            $this->assertSame('gtm-refresh', $request['refresh_token']);

            return Http::response(['access_token' => 'managed']);
        }
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer managed'));
        $this->assertStringStartsWith(self::GTM, $request->url());
        $path = substr($request->url(), strlen(self::GTM));
        if ($request->method() !== 'GET') {
            $this->writes[] = $path;
        }
        if ($path === '') {
            return Http::response($this->live['container']);
        }
        if ($path === '/versions:live') {
            return Http::response($this->live);
        }
        if ($path === '/version_headers:latest') {
            return Http::response(['containerVersionId' => $this->latest]);
        }
        if ($path === '/workspaces') {
            $this->candidate = $this->live;

            return Http::response(['workspaceId' => '903', 'path' => self::CONTAINER.'/workspaces/903', 'name' => $request['name']]);
        }
        if ($path === '/workspaces/903/tags/8') {
            return Http::response($this->candidate['tag'][1] + ['path' => self::CONTAINER.$path]);
        }
        if ($path === '/workspaces/903/tags/8?fingerprint=tag-fp-8') {
            $this->assertSame('PUT', $request->method());
            $this->candidate['tag'][1]['paused'] = $request['paused'];

            return Http::response($request->data());
        }
        if ($path === '/workspaces/903/status') {
            return Http::response(['mergeConflict' => $this->failure === 'workspace' ? [['tagId' => '2']] : [],
                'workspaceChange' => [['tag' => $this->candidate['tag'][1]]]]);
        }
        if ($path === '/workspaces/903:create_version') {
            $this->latest = (string) ((int) $this->latest + 1);
            $this->candidate['path'] = self::CONTAINER.'/versions/'.$this->latest;
            $this->candidate['containerVersionId'] = $this->latest;
            $this->candidate['fingerprint'] = 'fp-'.$this->latest;
            if ($this->failure === 'concurrent') {
                $this->live['fingerprint'] = 'newer';
            }
            if ($this->failure === 'added_variable') {
                $this->candidate['variable'][] = ['variableId' => '456'];
            }
            if ($this->failure === 'wrong_candidate') {
                $this->candidate['tag'][0]['paused'] = true;
            }

            return Http::response(['containerVersion' => $this->candidate, 'compilerError' => $this->failure === 'compile']);
        }
        if ($path === '/versions/'.$this->latest.':publish?fingerprint=fp-'.$this->latest) {
            if ($this->failure !== 'uncertain') {
                $this->live = $this->candidate;
            }
            if (in_array($this->failure, ['uncertain', 'lost_response'], true)) {
                return Http::response([], 503);
            }

            return Http::response(['containerVersion' => $this->live]);
        }

        $this->fail('Unexpected GTM request.');
    }
}
