<?php

namespace Tests\Feature;

use App\Models\AgentSource;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\FacebookAdsPerformanceData;
use App\Models\GoogleAdsPerformanceData;
use App\Models\LinkedInAdsPerformanceData;
use App\Models\MicrosoftAdsPerformanceData;
use App\Services\AgentWork\SourceLedger;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SyncAgentPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $business;

    private AgentSource $source;

    private Campaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('UTC')->setDate(2026, 12, 21)->setTime(23, 0));
        $this->business = Customer::factory()->createQuietly(['timezone' => 'Australia/Sydney', 'currency_code' => 'AUD']);
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [$this->business->id]]);
        $this->source = AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'kind' => 'performance', 'name' => 'Paid media',
            'currency' => 'AUD', 'token_hash' => hash('sha256', 'unused'),
        ]);
        $this->campaign = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        Http::fake();
    }

    #[TestWith(['google', GoogleAdsPerformanceData::class])]
    #[TestWith(['facebook', FacebookAdsPerformanceData::class])]
    #[TestWith(['microsoft', MicrosoftAdsPerformanceData::class])]
    #[TestWith(['linkedin', LinkedInAdsPerformanceData::class])]
    public function test_sums_only_the_named_business_campaigns_and_revises_only_changes(string $platform, string $model): void
    {
        $second = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        $extra = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        $this->snapshot($model, $this->campaign, '0.10');
        $this->snapshot($model, $second, '0.20');
        $this->snapshot($model, $extra, '999.99');
        $this->snapshot($platform === 'google' ? FacebookAdsPerformanceData::class : GoogleAdsPerformanceData::class, $second, '100.00');
        $arguments = $this->arguments(['platform' => $platform, '--campaign' => [$this->campaign->uuid, $second->uuid]]);
        Queue::fake();
        $this->artisan('agents:sync-performance', $arguments)->assertSuccessful();
        $snapshot = $this->source->days()->sole();
        $this->assertSame(30, $snapshot->rows[0]['spend_cents']);
        $this->assertSame(8, $snapshot->rows[0]['clicks']);
        $this->assertSame(1.5, $snapshot->rows[0]['conversions']);
        $this->assertNull($this->source->refresh()->token_hash);

        $arguments['--campaign'] = array_reverse($arguments['--campaign']);
        $this->artisan('agents:sync-performance', $arguments)->expectsOutputToContain('1 unchanged')->assertSuccessful();
        $model::where('campaign_id', $second->id)->update(['cost' => '0.21']);
        $this->artisan('agents:sync-performance', $arguments)->assertSuccessful();
        $this->assertSame(2, $this->source->days()->count());
        $this->assertSame(31, $this->source->days()->where('revision', 2)->sole()->rows[0]['spend_cents']);
        $this->assertSame(30, $snapshot->refresh()->rows[0]['spend_cents']);
        $this->artisan('agents:sync-performance', $this->arguments(['platform' => $platform]))
            ->expectsOutputToContain('Create a new source')->assertFailed();
        $this->assertSame(2, $this->source->days()->count());
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_multiple_placements_cannot_hide_a_missing_campaign_and_real_zeros_survive(): void
    {
        $second = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        $this->snapshot(FacebookAdsPerformanceData::class, $this->campaign, '12.34', '2026-12-20');
        $this->snapshot(FacebookAdsPerformanceData::class, $this->campaign, '9.99', '2026-12-20', 'second-placement');
        foreach ([$this->campaign, $second] as $campaign) {
            $this->snapshot(FacebookAdsPerformanceData::class, $campaign, '0.00');
        }
        $arguments = $this->arguments([
            'platform' => 'facebook', 'from' => '2026-12-20', '--campaign' => [$this->campaign->uuid, $second->uuid],
        ]);
        $this->artisan('agents:sync-performance', $arguments)->expectsOutputToContain('Skipped 2026-12-20')->assertFailed();
        $this->assertSame('2026-12-21', $this->source->days()->sole()->day);
        $this->assertSame(0, $this->source->days()->sole()->rows[0]['spend_cents']);
        $this->snapshot(FacebookAdsPerformanceData::class, $second, '0.01', '2026-12-20');
        $this->artisan('agents:sync-performance', $arguments)->assertSuccessful();
        $this->assertSame(2234, $this->source->days()->where('day', '2026-12-20')->sole()->rows[0]['spend_cents']);
    }

    public function test_foreign_campaigns_disabled_businesses_wrong_currency_and_open_days_cannot_be_imported(): void
    {
        $this->snapshot(GoogleAdsPerformanceData::class, $this->campaign, '10.00');
        $other = Campaign::factory()->createQuietly();
        $this->snapshot(GoogleAdsPerformanceData::class, $other, '99.00');
        $this->artisan('agents:sync-performance', $this->arguments(['--campaign' => [$other->uuid]]))->assertFailed();
        $this->artisan('agents:sync-performance', $this->arguments(['--campaign' => []]))->assertFailed();
        $this->artisan('agents:sync-performance', $this->arguments(['to' => '2026-12-22']))->assertFailed();
        $this->artisan('agents:sync-performance', $this->arguments(['platform' => 'unknown']))->assertFailed();
        $this->source->update(['currency' => 'USD']);
        $this->artisan('agents:sync-performance', $this->arguments())->assertFailed();
        $this->source->update(['currency' => 'AUD']);
        config(['agent_work.enabled' => false]);
        $this->artisan('agents:sync-performance', $this->arguments())->assertFailed();
        $this->assertSame(0, $this->source->days()->count());
    }

    public function test_native_sync_will_not_take_over_a_pushed_feed(): void
    {
        $this->snapshot(GoogleAdsPerformanceData::class, $this->campaign, '10.00');
        app(SourceLedger::class)->ingest($this->source, '2026-12-21', 1, []);
        $this->artisan('agents:sync-performance', $this->arguments())->expectsOutputToContain('Create a new source')->assertFailed();
        $this->assertSame([], $this->source->days()->sole()->rows);
        $this->assertNotNull($this->source->refresh()->token_hash);
    }

    public function test_schedule_requires_a_successful_binding_and_accepts_an_unchanged_replay(): void
    {
        $args = $this->arguments(['--schedule' => true]);
        $this->artisan('agents:sync-performance', $args)->assertFailed();
        $this->assertNull($this->source->refresh()->native_binding);
        $this->assertNull($this->source->next_import_at);
        $this->snapshot(GoogleAdsPerformanceData::class, $this->campaign, '10.00');
        $this->artisan('agents:sync-performance', $this->arguments())->assertSuccessful();
        $this->assertNull($this->source->refresh()->next_import_at);
        $this->artisan('agents:sync-performance', $args)->expectsOutputToContain('Scheduled future imports')->assertSuccessful();
        $this->assertNotNull($this->source->refresh()->next_import_at);
        $this->assertSame([$this->campaign->uuid], $this->source->import_settings['campaigns']);
        $this->assertSame(1, $this->source->days()->count());
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function test_overlapping_campaigns_roll_back_the_second_binding_and_its_days(bool $firstScheduled, bool $secondScheduled): void
    {
        $this->snapshot(GoogleAdsPerformanceData::class, $this->campaign, '10.00');
        $this->artisan('agents:sync-performance', $this->arguments(['--schedule' => $firstScheduled]))->assertSuccessful();
        $extra = Campaign::factory()->createQuietly(['customer_id' => $this->business->id]);
        $this->snapshot(GoogleAdsPerformanceData::class, $extra, '1.00');
        $other = AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'kind' => 'performance', 'name' => 'Search',
            'currency' => 'AUD', 'token_hash' => hash('sha256', 'unused'),
        ]);
        $this->artisan('agents:sync-performance', $this->arguments([
            'source' => $other->uuid, '--schedule' => $secondScheduled, '--campaign' => [strtoupper($this->campaign->uuid), $extra->uuid],
        ]))->expectsOutputToContain('already covers')->assertFailed();
        $this->assertSame(0, $other->days()->count());
        $this->assertNull($other->refresh()->native_binding);
        $this->assertNotNull($other->token_hash);
    }

    private function arguments(array $changes = []): array
    {
        return $changes + [
            'business' => $this->business->uuid, 'source' => $this->source->uuid,
            'platform' => 'google', 'from' => '2026-12-21', 'to' => '2026-12-21',
            '--campaign' => [$this->campaign->uuid],
        ];
    }

    private function snapshot(string $model, Campaign $campaign, string $cost, string $date = '2026-12-21', string $placement = 'primary'): void
    {
        $model::create([
            'campaign_id' => $campaign->id, 'date' => $date, 'cost' => $cost,
            'impressions' => 10, 'clicks' => 4, 'conversions' => 0.75,
        ] + ($model === FacebookAdsPerformanceData::class ? ['facebook_campaign_id' => $placement] : []));
    }
}
