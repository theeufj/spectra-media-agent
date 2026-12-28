<?php

namespace Tests\Feature;

use App\Jobs\RunAgentWork;
use App\Models\AgentSource;
use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Connectors\BusinessFeeds;
use App\Services\AgentWork\Connectors\ConnectorRegistry;
use App\Services\AgentWork\Marketing\FollowUpTasks;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\WorkspaceInvitations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MarketingConnectorsTest extends TestCase
{
    use DatabaseTransactions;

    private const SEARCH = 'https://api.hubapi.com/crm/v3/objects/deals/search';

    private User $owner;

    private bool $reporting = false;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['agent_work.enabled' => true]);
        Mail::fake();
        $this->owner = User::factory()->create();
        $this->business = app(WorkspaceInvitations::class)->create($this->owner->email, [
            'crm_lifecycle_manager', 'reporting_analyst', 'conversion_manager', 'paid_media_manager',
        ]);
        $this->business->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner)->post(route('agents.setup', $this->business), [
            'website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney',
        ])->assertSessionHasNoErrors();
        $this->business->refresh();
    }

    private function shareHubspot(): void
    {
        $this->post(route('agents.tools.share', [$this->business, 'hubspot']), [
            'tool_token' => 'secret-hubspot', 'consent' => true,
            'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'hubspot'),
        ])->assertSessionHasNoErrors();
    }

    private function work(string $role, string $status = 'completed'): AgentWorkItem
    {
        $hire = $this->business->agentHires()->where('role', $role)->sole();
        $item = $hire->workItems()->where('status', 'queued')->sole();
        (new RunAgentWork($this->business->id, $hire->id, $item->id))->handle(app(AgentWork::class), app(AgentCatalogue::class));
        $this->assertSame($status, $item->refresh()->status, json_encode($item->failure));

        return $item;
    }

    public function test_crm_uses_read_only_aggregates_and_never_returns_provider_records(): void
    {
        Mail::fake();
        $filters = [];
        Http::fake([self::SEARCH => function ($request) use (&$filters) {
            $this->assertSame('POST', $request->method());
            $this->assertSame(['dealstage'], $request['properties']);
            $this->assertSame(1, $request['limit']);
            $list = $request['filterGroups'][0]['filters'];
            $keys = array_column($list, 'operator', 'propertyName');
            $filters[] = $keys;
            $count = match (true) {
                isset($keys['hs_is_closed_won']) => 3,
                isset($keys['createdate']) => 2,
                isset($keys['hubspot_owner_id']) => 1,
                isset($keys['notes_next_activity_date']) => 4,
                default => 9,
            };

            return Http::response(['total' => $count, 'results' => [['id' => 'private-identifier']]]);
        }]);
        $this->shareHubspot();
        $item = $this->work('crm_lifecycle_manager');
        $hire = $this->business->agentHires()->whereKey($item->agent_hire_id)->sole();
        $result = app(AgentReader::class)->report($hire);
        $metrics = array_column($result['report']['metrics'], 'value', 'label');
        $this->assertSame('9', $metrics['Open deals']);
        $this->assertSame('1', $metrics['Unassigned open deals']);
        $this->assertSame('2', $metrics['Open over seven days without a next activity']);
        $this->assertSame('4', $metrics['Deals without a next activity']);
        $this->assertSame('3', $metrics['HubSpot won deals']);
        $tool = collect(app(AgentTools::class)->checklist($this->business, $this->owner))->sole('key', 'hubspot');
        $this->postJson(route('agents.hubspot.compare', $this->business), [
            'expected' => $metrics['HubSpot won deals'], 'connection' => $tool['connection'],
            'end' => $tool['comparison']['end'], 'timezone' => $this->business->timezone,
        ])->assertOk()->assertExactJson(['actual' => 3, 'difference' => 0]);
        $this->assertContains(['hs_is_closed' => 'EQ', 'notes_next_activity_date' => 'NOT_HAS_PROPERTY', 'createdate' => 'LT'], $filters);
        $this->assertStringContainsString('Private follow-up draft', json_encode($result));
        $this->assertStringNotContainsString('private-identifier', json_encode([$result, $item->events, $hire->settings]));
        $this->assertStringNotContainsString('secret-hubspot', json_encode($result));
        $this->assertSame(['Assign owners to open deals', 'Review open deals with no next activity'], array_column($result['report']['next_steps'], 'title'));
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', 'hubspot')->sole();
        $this->assertSame('ready', ConnectorRegistry::status($grant)['state']);
        $this->work('reporting_analyst');
        $this->assertCount(1, array_filter($filters, fn ($f) => isset($f['hubspot_owner_id'])));
        [$status, $check] = app(FollowUpTasks::class)->perform($hire, $item, 'plan_follow_up', $item->events()->where('event', 'completed')->sole()->evidence);
        $this->assertSame('completed', $status);
        $this->assertStringContainsString('4 at review, 4 now', $check['evidence'][0]);
        Mail::assertNothingOutgoing();
        $this->travel(9)->days();
        $this->assertSame('stale', ConnectorRegistry::status($grant)['state']);
    }

    public static function disconnectPoints(): array
    {
        return ['between pipeline queries' => [1], 'before won deals' => [4]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('disconnectPoints')]
    public function test_disconnect_during_a_hubspot_report_stops_the_next_read(int $disconnectAfter): void
    {
        $reads = 0;
        Http::fake([self::SEARCH => function () use (&$reads, $disconnectAfter) {
            if ($this->reporting && ++$reads === $disconnectAfter) {
                app(AgentTools::class)->disconnect($this->owner, $this->business, 'hubspot');
            }

            return Http::response(['total' => 1]);
        }]);
        $this->shareHubspot();
        $this->reporting = true;
        $item = $this->work('crm_lifecycle_manager', 'cancelled');
        $this->assertSame($disconnectAfter, $reads);
        $this->assertFalse($item->events()->where('event', 'completed')->exists());
    }

    public function test_provider_failure_records_a_safe_error_and_late_reads_cannot_overwrite_it(): void
    {
        Http::fake([self::SEARCH => Http::sequence()->push(['total' => 1])->push(['message' => 'secret-error'], 403)]);
        $this->shareHubspot();
        $item = $this->work('crm_lifecycle_manager', 'failed');
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', 'hubspot')->sole();
        ConnectorRegistry::record($grant, now()->subMinutes(10)->toImmutable());
        $status = ConnectorRegistry::status($grant->refresh());
        $this->assertSame('error', $status['state']);
        $this->assertNull($status['lastRead']);
        $this->assertStringNotContainsString('secret-error', json_encode([$status, $item->events, $item->failure]));
    }

    private function source(string $kind, string $currency = 'AUD', ?Customer $business = null): AgentSource
    {
        return AgentSource::forceCreate(['customer_id' => ($business ?? $this->business)->id,
            'name' => $kind.Str::random(6), 'kind' => $kind, 'currency' => $currency, 'token_hash' => hash('sha256', Str::random(64))]);
    }

    public function test_all_four_eligible_agents_use_only_the_approved_daily_inputs_and_expose_aggregate_results_over_mcp(): void
    {
        $provider = $this->source('provider');
        $events = $this->source('website');
        $ads = $this->source('performance');
        $feeds = [$provider->uuid, $events->uuid, $ads->uuid];
        $agents = $this->business->agentHires()->pluck('uuid')->all();
        $url = route('agents.feeds.save', $this->business);
        $options = fn () => app(BusinessFeeds::class)->options($this->business);
        $this->post($url, ['version' => 'new', 'consent' => true, 'feeds' => $feeds, 'agents' => []])->assertSessionHasNoErrors();
        $this->assertSame(0, AgentWorkItem::forCustomer($this->business)->count());
        $this->assertSame([false, false, false, false], $options()['agents']->pluck('shared')->all());
        foreach ([$events, $provider, $ads] as $source) {
            $token = Str::random(64);
            $source->forceFill(['token_hash' => hash('sha256', $token)])->save();
            $row = match ($source->kind) {
                'provider' => ['reference' => 'PrivateRef', 'status' => 'confirmed', 'amount_cents' => 3500, 'refunded_cents' => 500],
                'website' => ['reference' => 'PrivateRef', 'event_id' => 'PrivateEvent', 'kind' => 'enquiry', 'source' => 'meta_ads'],
                'performance' => ['source' => 'meta_ads', 'spend_cents' => 1000, 'clicks' => 5, 'impressions' => 50, 'conversions' => 2],
            };
            foreach (range(7, 1) as $ago) {
                $this->withToken($token)->postJson(route('agent-sources.days.store', $source->uuid), [
                    'day' => now($this->business->timezone)->subDays($ago)->toDateString(), 'revision' => 1, 'rows' => $ago === 1 ? [$row] : [],
                ])->assertCreated();
            }
        }
        $version = $options()['version'];
        $this->post($url, compact('agents', 'feeds', 'version') + ['consent' => true])->assertSessionHasNoErrors();
        $this->assertSame(['ready'], $options()['sources']->pluck('state')->unique()->all());
        foreach ($this->business->agentHires()->get() as $hire) {
            $item = $this->work($hire->role);
            $result = app(AgentReader::class)->report($hire->refresh());
            $metrics = array_column($result['report']['metrics'], 'value', 'label');
            $this->assertSame('3.00×', $metrics['Matched ROAS']);
            if ($hire->role === 'paid_media_manager') {
                $this->assertContains('Compare net sales with advertising costs', array_column($result['report']['next_steps'], 'title'));
            }
            $this->assertSame('1', $metrics['Orders linked to enquiries']);
            $this->assertFalse($result['work']['outdated']);
            $this->assertStringNotContainsString('PrivateRef', json_encode([$result, $item->events]));
            $this->assertStringNotContainsString('PrivateEvent', json_encode($result));
            $this->assertSame($feeds, $hire->settings['source_ids']);
        }
        $this->post($url, ['consent' => true, 'version' => $version, 'agents' => [], 'feeds' => []])->assertSessionHasErrors('feeds');
        $this->post($url, ['consent' => true, 'version' => $options()['version'], 'agents' => [], 'feeds' => []])->assertSessionHasNoErrors();
        $this->assertSame(4, $this->business->agentHires()->where('status', 'pending')->count());
        Http::assertNothingSent();
    }

    public function test_a_day_still_in_progress_cannot_stand_in_for_a_closed_reporting_week(): void
    {
        $today = \Carbon\CarbonImmutable::today($this->business->timezone);
        $csv = "date,spend,clicks,conversions\n";
        foreach (range(7, 1) as $ago) {
            $csv .= $today->subDays($ago)->toDateString().",10,1,0\n";
        }
        $closed = \App\Services\AgentWork\Connectors\SourceCoverage::advertising('performance', $today, trim($csv));
        $this->assertSame([], $closed['missing']);
        $this->assertFalse($closed['openDay']);
        $this->assertSame($today->subDay()->toDateString(), $closed['end']);
        $csv .= $today->toDateString().',900,1,0';
        $this->post(route('agents.tools.share', [$this->business, 'performance']), [
            'consent' => true, 'recipientIds' => app(AgentTools::class)->recipientIds($this->business, 'performance'),
            'performance_csv' => $csv,
        ])->assertSessionHasNoErrors();
        $item = $this->work('reporting_analyst');
        $this->assertTrue($item->hasIncompleteInputs());
        $this->assertTrue($item->input_coverage['performance']['openDay']);
        $this->assertSame($today->toDateString(), $item->input_coverage['performance']['end']);
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', 'performance')->sole();
        $this->assertSame('partial', ConnectorRegistry::status($grant)['state']);
    }

    public function test_one_day_cannot_pass_for_a_full_week_even_with_multiple_revisions(): void
    {
        $source = $this->source('provider');
        $yesterday = now($this->business->timezone)->subDay()->toDateString();
        foreach (range(1, 7) as $revision) {
            $source->days()->create(['customer_id' => $this->business->id, 'day' => $yesterday, 'revision' => $revision, 'rows' => []]);
        }
        $url = route('agents.workspace', $this->business);
        $feed = $this->get($url)->assertOk()->viewData('page')['props']['businessFeeds']['sources'][0];
        $this->assertSame('partial', $feed['state']);
        $this->assertSame(1, $feed['days']);
        $this->assertSame($yesterday, $feed['latest']);
        $this->assertArrayNotHasKey('token_hash', $feed);
        $this->assertArrayNotHasKey('rows', $feed);
        $hire = $this->business->agentHires()->where('role', 'reporting_analyst')->sole();
        $this->post(route('agents.feeds.save', $this->business), ['version' => 'new', 'consent' => true,
            'feeds' => [$source->uuid], 'agents' => [$hire->uuid]])->assertSessionHasNoErrors();
        $this->work('reporting_analyst');
        $result = app(AgentReader::class)->report($hire->refresh());
        $this->assertSame('Unknown', array_column($result['report']['metrics'], 'value', 'label')['Net sales']);
        $this->assertContains('Restore missing evidence', array_column($result['report']['next_steps'], 'title'));
        $grant = AgentToolGrant::forCustomer($this->business)->where('tool', ConnectorRegistry::FEEDS)->sole();
        $health = app(BusinessFeeds::class)->options($this->business)['health'];
        $this->assertSame('partial', $health['state']);
        $this->assertSame($yesterday, $health['coverage']['end']);
        $this->assertCount(6, $health['coverage']['missing']);
        $this->assertFalse($hire->workItems()->sole()->input_coverage[ConnectorRegistry::FEEDS]['complete']);
        // An otherwise successful read from a recent cache entry cannot fill any missing dates.
        ConnectorRegistry::record($grant, now()->addSecond()->toImmutable());
        $health = app(BusinessFeeds::class)->options($this->business)['health'];
        $this->assertNotNull($health['lastRead']);
        $this->assertSame('partial', $health['state']);
        $this->assertCount(6, $health['availability']['missing']);
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->assertArrayNotHasKey('businessFeeds', $this->actingAs($member)->get($url)->assertOk()->viewData('page')['props']);
    }

    public function test_feed_consent_rejects_foreign_ids_missing_permission_and_mixed_currencies(): void
    {
        $other = Customer::factory()->createQuietly();
        $foreign = $this->source('provider', 'AUD', $other);
        $one = $this->source('website');
        $two = $this->source('provider', 'USD');
        $url = route('agents.feeds.save', $this->business);
        $this->post($url, ['version' => 'new', 'agents' => [], 'feeds' => [$one->uuid]])->assertSessionHasErrors('consent');
        foreach ([[$foreign->uuid], [$one->uuid, $two->uuid], [$one->uuid, $one->uuid]] as $feeds) {
            $this->post($url, ['version' => 'new', 'consent' => true, 'agents' => [], 'feeds' => $feeds])->assertSessionHasErrors();
        }
        $member = User::factory()->create();
        $this->business->users()->attach($member, ['role' => 'member']);
        $this->actingAs($member)->post($url, ['version' => 'new', 'consent' => true, 'agents' => [], 'feeds' => [$one->uuid]])->assertNotFound();
        $this->assertDatabaseMissing('agent_tool_grants', ['customer_id' => $this->business->id]);
    }
}
