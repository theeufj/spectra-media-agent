<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Analysis\PerformanceReport;
use App\Services\AgentWork\Analysis\WebsiteReconciliation;
use App\Services\AgentWork\Mcp\AgentReader;
use App\Services\AgentWork\RevenueAttribution;
use App\Services\AgentWork\SourceLedger;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Fixtures\StockCheckRole;
use Tests\TestCase;

final class RevenueAttributionTest extends TestCase
{
    use DatabaseTransactions;

    private const DAY = '2026-03-01';

    private const SALE = ['reference' => 'PrivateRef', 'status' => 'confirmed', 'amount_cents' => 5000];

    private const EVENT = ['reference' => 'PrivateRef', 'event_id' => 'HiddenId', 'kind' => 'enquiry'];

    private const CAMPAIGN = ['campaign_id' => '9100', 'clicks' => 2, 'conversions' => 0.5, 'impressions' => 70, 'spend_cents' => 1000];

    private const COST = ['source' => 'meta_ads', 'spend_cents' => 1300, 'clicks' => 3, 'conversions' => 1.5, 'impressions' => 100,
        'campaigns' => [self::CAMPAIGN, ['campaign_id' => '9200', 'clicks' => 1, 'conversions' => 1, 'impressions' => 30, 'spend_cents' => 300]]];

    private Customer $business;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true]);
        $this->travelTo(CarbonImmutable::parse('2026-03-02 14:00 UTC'));
        $this->business = Customer::factory()->createQuietly(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney']);
        $this->token = Str::random(64);
    }

    public function test_authorised_daily_feeds_link_one_journey_across_days_and_revise_refunds_once(): void
    {
        $events = $this->source('website');
        $provider = $this->source('provider');
        $ads = $this->source('performance');
        $touch = self::EVENT + ['source' => 'meta_ads', 'campaign_id' => '9100'];
        $booking = ['kind' => 'booking', 'event_id' => 'Book01'] + self::EVENT;
        $this->sendDay($events, [$touch, ['event_id' => 'DuplicateStage'] + self::EVENT])->assertCreated();
        $this->sendDay($events, [$booking, ['event_id' => 'HiddenId2', 'kind' => 'confirmation'] + self::EVENT], '2026-03-02')->assertCreated();
        $this->sendDay($provider, [])->assertCreated();
        $this->sendDay($provider, [self::SALE], '2026-03-02')->assertCreated();
        $this->sendDay($ads, [self::COST])->assertCreated();
        $this->sendDay($ads, [self::COST])->assertOk();
        $this->sendDay($ads, [], '2026-03-02')->assertCreated();

        $feeds = [$events, $provider, $ads];
        $before = $this->report($feeds, '2026-03-02');
        $this->assertSame(5000, $before['totals']['net_cents']);
        $this->sendDay($provider, [self::SALE + ['refunded_cents' => 1234]], '2026-03-02', 2)->assertCreated();
        $report = $this->report($feeds, '2026-03-02');
        $this->assertTrue($report['complete']);
        $totals = $report['totals'];
        foreach (['enquiries' => 1, 'bookings' => 1, 'orders' => 1, 'linked_enquiries' => 1, 'linked_bookings' => 1, 'spend_cents' => 1300, 'clicks' => 3,
            'impressions' => 100, 'conversions' => 1.5, 'gross_cents' => 5000, 'refunded_cents' => 1234, 'net_cents' => 3766,
            'matched_cents' => 3766, 'unattributed_cents' => 0, 'roas' => '2.90'] as $field => $expected) {
            $this->assertSame($expected, $totals[$field], $field);
        }
        $this->assertCount(2, $report['campaigns']);
        $campaign = collect($report['campaigns'])->firstWhere('campaign_id', '9100');
        $this->assertSame('meta_ads', $campaign['source']);
        $this->assertSame(3766, $campaign['net_cents']);
        $this->assertSame('3.77', $campaign['roas']);
        $this->assertSame(1000, $campaign['spend_cents']);
        foreach (['PrivateRef', 'HiddenId', 'DuplicateStage', $events->uuid, $this->token] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($report, JSON_THROW_ON_ERROR));
        }
    }

    public function test_partial_or_absent_sources_are_unknown_and_missing_revenue_is_never_zero(): void
    {
        $ads = $this->source('performance');
        $provider = $this->source('provider');
        $this->sendDay($ads, [self::COST])->assertCreated();
        $this->sendDay($ads, [], '2026-03-02')->assertCreated();
        $this->sendDay($provider, [self::SALE])->assertCreated();
        $missing = $this->report([$ads, $provider], '2026-03-02');
        $this->assertFalse($missing['complete']);
        $this->assertNull($missing['totals']['net_cents']);
        $this->assertNull($missing['totals']['roas']);
        $this->assertNull($missing['totals']['enquiries']);
        $this->assertNull($missing['campaigns'][0]['net_cents']);
        $this->assertSame(1300, $missing['totals']['spend_cents']);
        $this->assertStringContainsString('missing', strtolower(json_encode($missing['findings'])));
        $onlyAds = $this->report([$ads]);
        $this->assertTrue($onlyAds['complete']);
        $this->assertNull($onlyAds['totals']['orders']);
        $this->assertNotContains('Confirmed orders', array_column($onlyAds['metrics'], 'label'));
        $this->assertNotContains('Matched ROAS', array_column($onlyAds['metrics'], 'label'));
        $this->assertSame('Unknown', collect($missing['metrics'])->firstWhere('label', 'Net sales')['value']);
        $this->sendDay($provider, [], '2026-03-02')->assertCreated();
        $this->assertSame(0, $this->report([$provider], '2026-03-02', '2026-03-02')['totals']['orders']);
        $onlyProvider = $this->report([$provider]);
        $this->assertSame(5000, $onlyProvider['totals']['unattributed_cents']);
        $this->assertNull($onlyProvider['totals']['spend_cents']);
        $this->assertNull($onlyProvider['totals']['linked_bookings']);
    }

    public function test_source_specific_credit_excludes_unmatched_and_future_events_and_reversals(): void
    {
        $ads = $this->source('performance');
        $provider = $this->source('provider');
        $website = $this->source('website');
        $this->sendDay($ads, [self::COST])->assertCreated();
        $this->sendDay($ads, [], '2026-03-02')->assertCreated();
        $tag = ['source' => 'meta_ads', 'campaign_id' => '9100'];
        $this->sendDay($website, [])->assertCreated();
        $this->sendDay($website, [self::EVENT + $tag], '2026-03-02')->assertCreated();
        $this->sendDay($provider, [
            self::SALE,
            ['reference' => 'X1', 'status' => 'cancelled'] + self::SALE + $tag,
            ['reference' => 'X2', 'status' => 'pending'] + self::SALE + $tag,
            ['reference' => 'X3', 'refunded_cents' => 5000] + self::SALE + $tag,
            ['reference' => 'X4', 'source' => 'google_ads'] + self::SALE + $tag,
        ])->assertCreated();
        $this->sendDay($provider, [], '2026-03-02')->assertCreated();
        $report = $this->report([$ads, $provider, $website], '2026-03-02');
        $this->assertSame(2, $report['totals']['orders']);
        $this->assertSame(10000, $report['totals']['net_cents']);
        $this->assertSame(5000, $report['totals']['unattributed_cents']);
        $this->assertSame(0, $report['totals']['matched_cents']);
        $this->assertSame(0, $report['totals']['linked_enquiries']);
        $this->assertSame(5000, collect($report['campaigns'])->firstWhere('source', 'google_ads')['net_cents']);
    }

    public function test_a_positive_spend_with_no_usable_tags_is_not_reported_as_zero_return(): void
    {
        $ads = $this->source('performance');
        $sales = $this->source('provider');
        $this->sendDay($ads, [['spend_cents' => 1300, 'clicks' => 3, 'conversions' => 1.5]])->assertCreated();
        $this->sendDay($sales, [self::SALE])->assertCreated();
        $report = $this->report([$ads, $sales]);
        $this->assertNull($report['totals']['impressions']);
        $this->assertNull($report['totals']['roas']);
        $this->assertSame(1300, $report['totals']['untagged_spend_cents']);
        $this->sendDay($ads, [self::COST], self::DAY, 2)->assertCreated();
        $report = $this->report([$ads, $sales]);
        $this->assertNull($report['totals']['roas']);
        $this->assertNull($report['campaigns'][0]['roas']);
        // A missing campaign code cannot establish a zero return for an identified campaign.
        $this->sendDay($sales, [self::SALE + ['source' => 'meta_ads']], self::DAY, 2)->assertCreated();
        $this->assertNull($this->report([$ads, $sales])['totals']['roas']);
        $this->sendDay($sales, [], self::DAY, 3)->assertCreated();
        $report = $this->report([$ads, $sales]);
        $this->assertSame('0.00', $report['totals']['roas']);
    }

    public function test_direct_sale_code_has_priority_and_does_not_double_count_platform_conversions(): void
    {
        $ads = $this->source('performance');
        $sales = $this->source('provider');
        $events = $this->source('website');
        $this->sendDay($ads, [self::COST])->assertCreated();
        $this->sendDay($sales, [self::SALE + ['source' => 'meta_ads', 'campaign_id' => '9200']])->assertCreated();
        $this->sendDay($events, [
            self::EVENT + ['source' => 'meta_ads', 'campaign_id' => '9100'],
            ['event_id' => 'Event2', 'kind' => 'booking'] + self::EVENT,
        ])->assertCreated();
        $report = $this->report([$ads, $sales, $events]);
        $this->assertSame(1, $report['totals']['orders']);
        $this->assertSame(1.5, $report['totals']['conversions']);
        $this->assertSame(5000, $report['totals']['matched_cents']);
        $this->assertSame(0, collect($report['campaigns'])->firstWhere('campaign_id', '9100')['net_cents']);
        $this->assertSame(5000, collect($report['campaigns'])->firstWhere('campaign_id', '9200')['net_cents']);
        $this->assertStringContainsString('9100', json_encode($report['findings']));
        $this->assertSame('1.5', collect($report['metrics'])->firstWhere('label', 'Platform conversions')['value']);
    }

    public function test_external_breakdowns_reject_invalid_tags_totals_and_additional_personal_fields(): void
    {
        $ads = $this->source('performance');
        $events = $this->source('website');
        foreach ([
            ['campaign_id' => 'x'],
            ['source' => 'test@example.com'],
            ['source' => 'https://company.example'],
            ['source' => null],
            ['source' => 'meta_ads', 'campaign_id' => 'test@example.com'],
            ['source' => 'meta_ads', 'contact' => 'test@example.com'],
        ] as $extra) {
            $this->sendDay($events, [self::EVENT + $extra])->assertJsonValidationErrors('rows')->assertDontSee('test@example.com');
        }
        foreach ([
            ['campaigns' => [self::CAMPAIGN, self::CAMPAIGN]],
            ['campaigns' => (object) [0 => self::CAMPAIGN]],
            ['campaigns' => [['email' => 'test@example.com'] + self::CAMPAIGN, self::COST['campaigns'][1]]],
            ['campaigns' => []], ['campaign_id' => '9000'], ['spend_cents' => 1301], ['clicks' => 4], ['conversions' => 1.6], ['impressions' => 101],
        ] as $bad) {
            $this->sendDay($ads, [$bad + self::COST])->assertJsonValidationErrors('rows')->assertDontSee('test@example.com');
        }
        $this->assertFalse($ads->days()->exists());
        $this->assertFalse($events->days()->exists());
    }

    public function test_reader_rejects_unscoped_cross_business_revoked_or_overlapping_feeds_and_unsafe_periods(): void
    {
        $ads = $this->source('performance');
        $other = $this->source('performance');
        $usd = $this->source('provider', 'USD');
        $foreign = $this->source('provider', 'AUD', Customer::factory()->createQuietly(['advertising_enabled' => false]));
        $revoked = $this->source('website');
        $revoked->forceFill(['revoked_at' => now()])->save();
        $this->sendDay($ads, [self::COST])->assertCreated();
        $this->sendDay($other, [self::COST])->assertCreated();
        foreach ([[], [$ads, $ads], [$ads, $other], [$foreign], [$ads, $usd], [$revoked]] as $selection) {
            try {
                $this->report($selection);
                $this->fail('An invalid selection was accepted.');
            } catch (WorkUnavailable $e) {
                $this->assertNotEmpty($e->issueCode);
            }
        }
        foreach (['2026-03-03', '2026-02-28', 'invalid'] as $end) {
            try {
                $this->report([$ads], $end);
                $this->fail('An invalid end date was accepted.');
            } catch (WorkUnavailable $e) {
                $this->assertNotEmpty($e->issueCode);
            }
        }
        $this->expectException(WorkUnavailable::class);
        $this->report([$ads], '2026-03-01', '2026-01-01');
    }

    public function test_legacy_reports_ignore_funnel_stages_and_use_the_account_total_only(): void
    {
        $ads = $this->source('performance');
        $snapshot = app(SourceLedger::class)->sync($ads, self::DAY, [self::COST], 'meta_ads:one');
        $this->assertTrue($snapshot->is(app(SourceLedger::class)->sync($ads, self::DAY, [self::COST], 'meta_ads:one')));
        $provider = ['kind' => 'provider', 'name' => 'Sales', 'days' => [self::DAY => [self::SALE + ['refunded_cents' => 0]]]];
        $window = ['start' => self::DAY, 'end' => self::DAY, 'currency' => 'AUD', 'previous' => null];
        $legacy = PerformanceReport::build($window + ['sources' => [$provider, ['kind' => 'performance', 'name' => 'Meta', 'uuid' => $ads->uuid, 'days' => [self::DAY => $snapshot->rows]]]]);
        $this->assertSame(1300, $legacy['totals']['spend_cents']);
        $recon = WebsiteReconciliation::build($window + ['sources' => [$provider, ['kind' => 'website', 'name' => 'Events', 'days' => [self::DAY => [self::EVENT, ['kind' => 'booking'] + self::EVENT]]]]]);
        $this->assertSame(0, $recon['totals']['matched']);
        $this->assertSame(1, $recon['totals']['missing_website']);
    }

    public function test_only_corrections_in_the_read_window_invalidate_rolling_reports_and_stop_a_stale_publication(): void
    {
        $events = $this->source('website');
        $other = $this->source('website');
        $this->sendDay($events, [self::EVENT])->assertCreated();
        $hire = $this->hire($events);
        $work = app(AgentWork::class);
        $attempt = $this->started($hire, $events);
        $this->assertSame([$events->uuid], $attempt->fresh()->source_versions['feeds']['sources']);
        $this->assertTrue($work->complete($attempt, fn () => ['title' => 'Example']));
        $this->sendDay($events, [], '2026-02-28')->assertCreated();
        $this->sendDay($events, [], '2026-03-02')->assertCreated();
        $this->sendDay($other, [self::EVENT])->assertCreated();
        $this->sendDay($events, [self::EVENT])->assertOk();
        $this->assertFalse($attempt->fresh()->needs_refresh);
        $next = $this->started($hire, $events);
        $this->sendDay($events, [], self::DAY, 2)->assertCreated();
        $this->assertTrue($attempt->fresh()->needs_refresh);
        $this->assertTrue($next->fresh()->needs_refresh);
        $this->assertTrue(app(AgentReader::class)->history($hire)['items'][1]['outdated']);
        $this->expectException(WorkUnavailable::class);
        $work->complete($next, fn () => $this->fail('Old figures cannot be published.'));
    }

    public function test_filling_in_a_gap_or_revoking_a_source_flags_published_work(): void
    {
        $events = $this->source('website');
        $hire = $this->hire($events);
        $work = app(AgentWork::class);
        $old = $this->started($hire, $events);
        $this->assertTrue($work->complete($old, fn () => ['title' => 'Incomplete']));
        $this->sendDay($events, [self::EVENT])->assertCreated();
        $this->assertTrue($old->fresh()->needs_refresh);
        $current = $this->started($hire, $events);
        $this->assertTrue($work->complete($current, fn () => ['title' => 'Complete']));
        $this->assertFalse($current->fresh()->needs_refresh);
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->actingAs($admin)->delete(route('admin.agents.sources.revoke', [$this->business, $events]))->assertRedirect();
        $this->assertTrue($current->fresh()->needs_refresh);
    }

    private function hire(AgentSource $source): AgentHire
    {
        config(['agent_work.roles.stock_check' => StockCheckRole::class, 'auth.admin_require_2fa' => false]);
        $hire = AgentHire::forceCreate([
            'customer_id' => $this->business->id, 'role' => 'stock_check', 'status' => 'active', 'operator_managed' => true,
            'timezone' => $this->business->timezone, 'settings' => ['sku' => 'SKU-42', 'source_ids' => [$source->uuid]],
        ]);
        $hire->rules()->create(['customer_id' => $this->business->id, 'action' => 'check', 'target' => 'SKU-42', 'mode' => 'automatic']);

        return $hire;
    }

    private function started(AgentHire $hire, AgentSource $source): \App\Models\AgentWorkItem
    {
        $item = $hire->workItems()->create([
            'customer_id' => $this->business->id, 'action' => 'check', 'target' => 'SKU-42', 'trigger' => 'manual',
            'request_key' => (string) Str::uuid(), 'scope_version' => $hire->scope_version, 'status' => 'queued', 'deadline_at' => now()->addWeek(),
        ]);
        $attempt = app(AgentWork::class)->claim($this->business->id, $hire->id, $item->id);
        $this->assertNotNull($attempt);
        app(RevenueAttribution::class)->report($this->business, [$source->uuid], self::DAY, self::DAY, $attempt);

        return $attempt;
    }

    private function report(array $sources, string $end = self::DAY, string $start = self::DAY): array
    {
        return app(RevenueAttribution::class)->report($this->business, array_map(fn ($s) => $s->uuid, $sources), $start, $end);
    }

    private function source(string $kind, string $currency = 'AUD', ?Customer $business = null): AgentSource
    {
        return AgentSource::forceCreate([
            'customer_id' => ($business ?? $this->business)->id, 'kind' => $kind, 'name' => $kind.Str::random(8), 'currency' => $currency,
            'token_hash' => hash('sha256', $this->token),
        ]);
    }

    private function sendDay(AgentSource $source, array $rows, string $day = self::DAY, int $revision = 1): \Illuminate\Testing\TestResponse
    {
        return $this->withToken($this->token)->postJson(route('agent-sources.days.store', $source->uuid), compact('day', 'revision', 'rows'));
    }
}
