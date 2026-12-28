<?php

namespace Tests\Feature;

use App\Jobs\ImportAgentSource;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Connectors\BusinessFeeds;
use App\Services\AgentWork\MetaAdsImport;
use App\Services\AgentWork\NativeImports;
use App\Services\AgentWork\PerformanceImport;
use App\Services\AgentWork\RevenueAttribution;
use App\Services\AgentWork\SourceLedger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AgentMetaAdsImportTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCOUNT = [
        'id' => 'act_12345', 'account_id' => '12345', 'business' => ['id' => '9988'],
        'currency' => 'AUD', 'timezone_name' => 'Australia/Sydney',
    ];

    private const DAY = [
        'account_id' => '12345', 'account_currency' => 'AUD', 'date_start' => '2026-01-02', 'date_stop' => '2026-01-02',
        'spend' => '0.29', 'clicks' => '3', 'impressions' => '40',
    ];

    private const INPUT = ['meta_account' => 'act_12345', 'meta_goal' => 'lead', 'meta_confirmed' => true];

    private Customer $business;

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false,
            'services.facebook.system_user_token' => 'managed-token', 'services.facebook.graph_version' => 'v22.0',
            'services.facebook.business_manager_id' => '9988',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-01-02 13:30 UTC'));
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($admin);
        $this->business = Customer::factory()->createQuietly([
            'advertising_enabled' => false, 'agent_invite_only' => true, 'currency_code' => 'AUD',
            'timezone' => 'Australia/Sydney', 'website' => 'https://example.org', 'facebook_ads_account_id' => null,
        ]);
        $this->url = route('admin.agents.sources.meta', $this->business);
    }

    public function test_operator_imports_all_pages_and_complete_local_days_with_one_exact_conversion_goal(): void
    {
        $value = '1.75';
        Http::fake(function (Request $request) use (&$value) {
            $level = $request['level'] ?? null;
            if (! $level) {
                return Http::response(self::ACCOUNT);
            }
            if ($level === 'account') {
                return Http::response(['data' => [self::DAY]]);
            }
            if (($request['after'] ?? null) === 'page2') {
                return Http::response(['data' => [[
                    'campaign_id' => '10', 'clicks' => '1', 'spend' => '0.20', 'impressions' => '10',
                ] + self::DAY]]);
            }

            return Http::response(['data' => [[
                'campaign_id' => '23', 'clicks' => '2', 'spend' => '0.09', 'impressions' => '30',
                'actions' => [
                    ['action_type' => 'offsite_conversion.fb_pixel_lead', 'value' => $value],
                    ['action_type' => 'lead', 'value' => '15'],
                    ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '300'],
                ],
            ] + self::DAY], 'paging' => ['next' => 'https://elsewhere.invalid/?access_token=unsafe', 'cursors' => ['after' => 'page2']]]);
        });

        $this->post($this->url, self::INPUT)->assertRedirect(route('admin.agents.show', $this->business));
        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame('GET', $request->method());
            $this->assertStringStartsWith('https://graph.facebook.com/v22.0/act_12345', $request->url());
            $this->assertStringNotContainsString('access_token', $request->url());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer managed-token'));
            if (isset($request['level'])) {
                $this->assertSame(['since' => '2025-12-06', 'until' => '2026-01-02'], json_decode($request['time_range'], true));
                $this->assertSame(1, $request['time_increment']);
            }
        }
        $this->assertSame('12345', $this->business->refresh()->facebook_ads_account_id);
        $this->assertFalse($this->business->hasAdvertising());
        $this->assertFalse($this->business->campaigns()->exists());
        $source = AgentSource::forCustomer($this->business)->sole();
        $this->assertNull($source->token_hash);
        $this->assertStringStartsWith('meta_ads:', $source->native_binding);
        $this->assertTrue(app(MetaAdsImport::class)->current($this->business, $source));
        $this->assertSame('2026-01-02 19:00:00', $source->next_import_at->toDateTimeString());
        $this->assertSame(28, $source->days()->count());
        $this->assertSame([], $source->days()->where('day', '2025-12-06')->sole()->rows);
        [$row] = $source->days()->where('day', '2026-01-02')->sole()->rows;
        $this->assertSame('meta_ads', $row['source']);
        $this->assertSame(29, $row['spend_cents']);
        $this->assertSame(1.75, $row['conversions']);
        $this->assertSame(['10', '23'], array_column($row['campaigns'], 'campaign_id'));
        $this->assertSame([20, 9], array_column($row['campaigns'], 'spend_cents'));
        $this->assertSame([10, 30], array_column($row['campaigns'], 'impressions'));
        $this->assertSame([1, 2], array_column($row['campaigns'], 'clicks'));
        $this->assertFalse(AgentToolGrant::forCustomer($this->business)->exists());
        $this->get(route('admin.agents.show', $this->business))->assertDontSee('managed-token')
            ->assertInertia(fn (Assert $page) => $page->where('business.metaAds.account', '12345')->where('sources.0.metaGoal', 'lead'));

        $this->post($this->url, self::INPUT)->assertRedirect();
        $this->assertSame(28, $source->days()->count());
        $value = '2';
        $this->post($this->url, self::INPUT)->assertRedirect();
        $this->assertSame(29, $source->days()->count());
        $this->assertEquals(2, $source->days()->where('revision', 2)->sole()->rows[0]['conversions']);
        $this->postJson($this->url, ['meta_goal' => 'purchase'] + self::INPUT)->assertJsonValidationErrors('meta');
        $this->postJson($this->url, ['meta_account' => '555'] + self::INPUT)->assertJsonValidationErrors('meta');
        Http::assertSentCount(12);
        Queue::assertNothingPushed();
    }

    public function test_net_sales_match_the_native_campaign_without_counting_pixel_estimates_as_orders(): void
    {
        Http::fakeSequence()->push(self::ACCOUNT)->push(['data' => [self::DAY]])->push(['data' => [[
            'campaign_id' => '23', 'actions' => [['action_type' => 'offsite_conversion.fb_pixel_lead', 'value' => '8']],
        ] + self::DAY]]);
        $this->post($this->url, self::INPUT)->assertRedirect();
        $costs = AgentSource::forCustomer($this->business)->sole();
        $sales = AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'kind' => 'provider', 'name' => 'Sales', 'currency' => 'AUD',
        ]);
        app(SourceLedger::class)->ingest($sales, '2026-01-02', 1, [[
            'reference' => 'B-1', 'status' => 'confirmed', 'amount_cents' => 100, 'refunded_cents' => 13,
            'source' => 'meta_ads', 'campaign_id' => '23',
        ]]);
        $report = app(RevenueAttribution::class)->report($this->business, [$costs->uuid, $sales->uuid], '2026-01-02', '2026-01-02');
        $this->assertTrue($report['complete']);
        $this->assertSame(29, $report['totals']['spend_cents']);
        $this->assertSame(87, $report['totals']['matched_cents']);
        $this->assertSame(1, $report['totals']['orders']);
        $this->assertEquals(8, $report['totals']['conversions']);
        $this->assertSame('3.00', $report['totals']['roas']);
    }

    public function test_an_existing_facebook_snapshot_feed_cannot_overlap_a_managed_account(): void
    {
        AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'kind' => 'performance', 'name' => 'Ads', 'currency' => 'AUD',
            'native_binding' => PerformanceImport::binding('facebook', [fake()->uuid()]),
        ]);
        $this->postJson($this->url, self::INPUT)->assertJsonValidationErrors('meta');
        Http::assertNothingSent();
    }

    public function test_only_an_admin_with_a_confirmed_unique_assignment_can_start_a_read(): void
    {
        $this->postJson($this->url, ['meta_confirmed' => false] + self::INPUT)->assertJsonValidationErrors('meta_confirmed');
        $this->postJson($this->url, ['meta_account' => 'act_1234/me'] + self::INPUT)->assertJsonValidationErrors('meta_account');
        Customer::factory()->createQuietly(['facebook_ads_account_id' => 'act_12345']);
        $this->postJson($this->url, self::INPUT)->assertJsonValidationErrors('meta');
        $owner = User::factory()->create();
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($owner)->postJson($this->url, self::INPUT)->assertForbidden();
        $this->get(route('agents.workspace', $this->business))->assertInertia(fn (Assert $page) => $page->missing('business.metaAds'));
        Http::assertNothingSent();
    }

    public static function invalidResponses(): iterable
    {
        yield 'another manager' => [['business' => ['id' => '9989']]];
        yield 'different currency' => [['currency' => 'USD']];
        yield 'different timezone' => [['timezone_name' => 'UTC']];
        yield 'wrong account' => [['account_id' => '3']];
        yield 'partial pagination' => [[], ['data' => [], 'paging' => ['next' => 'whatever']]];
        yield 'missing data' => [[], []];
        yield 'malformed zero' => [[], ['data' => (object) []]];
        yield 'wrong day' => [[], ['data' => [['date_start' => '2026-01-03'] + self::DAY]]];
        yield 'insights for another account' => [[], ['data' => [['account_id' => '333'] + self::DAY]]];
        yield 'unsafe precision' => [[], ['data' => [['spend' => '0.293'] + self::DAY]]];
        yield 'missing campaign data' => [[], ['data' => [self::DAY]], ['data' => []]];
        $campaign = ['campaign_id' => '44'] + self::DAY;
        yield 'duplicate campaign' => [[], ['data' => [self::DAY]], ['data' => [$campaign, $campaign]]];
        $action = ['action_type' => 'offsite_conversion.fb_pixel_lead', 'value' => '2'];
        yield 'ambiguous counts' => [[], ['data' => [self::DAY]], ['data' => [['actions' => [$action, $action]] + $campaign]]];
    }

    #[DataProvider('invalidResponses')]
    public function test_bad_or_incomplete_responses_never_link_an_account_or_invent_zero_days(array $info, ?array $total = null, ?array $campaign = null): void
    {
        Http::fakeSequence()->push($info + self::ACCOUNT)->push($total ?? ['data' => []])->push($campaign ?? ['data' => []]);
        $this->postJson($this->url, self::INPUT)->assertJsonValidationErrors('meta')->assertDontSee('managed-token');
        $this->assertNull($this->business->refresh()->facebook_ads_account_id);
        $this->assertFalse(AgentSource::forCustomer($this->business)->exists());
    }

    public function test_scheduler_requires_an_active_recurring_owner_grant_and_preserves_data_on_failure(): void
    {
        Http::fakeSequence()->push(self::ACCOUNT)->push(['data' => []])->push(['data' => []])
            ->push(self::ACCOUNT)->push(['data' => []])->push(['data' => []])
            ->push(['error' => ['message' => 'managed-token']], 401);
        $this->post($this->url, self::INPUT)->assertRedirect();
        $source = AgentSource::forCustomer($this->business)->sole();
        $this->travelTo($source->next_import_at->addMinute());
        $imports = app(NativeImports::class);
        $imports->dispatchDue();
        Queue::assertNotPushed(ImportAgentSource::class);
        $owner = User::factory()->create();
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $hire = AgentHire::forceCreate([
            'customer_id' => $this->business->id, 'operator_managed' => true, 'role' => 'paid_media_manager',
            'settings' => ['invited' => true], 'timezone' => 'Australia/Sydney',
        ]);
        $feeds = app(BusinessFeeds::class);
        $feeds->save($this->business->refresh(), $owner, [
            'version' => 'new', 'feeds' => [$source->uuid], 'agents' => [$hire->uuid],
        ]);
        $tools = app(AgentTools::class);
        $settings = $hire->refresh()->settings;
        $this->assertTrue($tools->current($hire, $this->business));
        $hire->settings = ['source_ids' => [$source->uuid, fake()->uuid()]] + $settings;
        $hire->save();
        $this->assertFalse($tools->current($hire, $this->business));
        $imports->dispatchDue();
        Queue::assertNotPushed(ImportAgentSource::class);
        $hire->settings = $settings;
        $hire->save();
        $imports->dispatchDue();
        Queue::assertPushed(ImportAgentSource::class);
        $imports->run($this->business->id, $source->id);
        $this->assertTrue($source->refresh()->next_import_at->isFuture());
        $this->assertNull($source->import_issue);
        Http::assertSentCount(6);

        $this->travelTo($source->next_import_at->addMinute());
        try {
            $imports->run($this->business->id, $source->id);
            $this->fail('A failed read cannot create a zero day.');
        } catch (ValidationException $e) {
            $this->assertStringNotContainsString('managed-token', $e->getMessage());
        }
        $this->assertSame(28, $source->days()->count());
        $this->assertNotNull($source->refresh()->import_issue);
        $this->assertTrue($source->next_import_at->equalTo(now()->addHour()));

        $this->travelTo($source->next_import_at->addMinute());
        $this->business->forceFill(['facebook_ads_account_id' => '999'])->saveQuietly();
        $this->assertFalse($imports->inUse($source));
        $this->business->forceFill(['facebook_ads_account_id' => '12345'])->saveQuietly();
        $this->assertTrue($imports->inUse($source));
        AgentToolGrant::forCustomer($this->business)->where('tool', 'business_feeds')->delete();
        $imports->run($this->business->id, $source->id);
        Http::assertSentCount(7);
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $source]))->assertRedirect();
        $this->assertFalse(app(MetaAdsImport::class)->current($this->business, $source->refresh()));
        $this->assertNull($source->next_import_at);
    }
}
