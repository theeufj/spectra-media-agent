<?php

namespace Tests\Feature;

use App\Models\AgentSource;
use App\Models\CrmIntegration;
use App\Models\Customer;
use App\Models\OfflineConversion;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AgentHubSpotImportTest extends TestCase
{
    use DatabaseTransactions;

    private const ENDPOINT = 'https://api.hubapi.com/crm/v3/objects/deals/search';

    private Customer $business;

    private AgentSource $source;

    private CrmIntegration $crm;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => []]);
        $this->travelTo(CarbonImmutable::parse('2026-01-03 17:00:00 UTC'));
        $this->business = Customer::factory()->createQuietly(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney']);
        $this->source = AgentSource::forceCreate([
            'customer_id' => $this->business->id, 'name' => 'Sales', 'kind' => 'provider', 'currency' => 'AUD',
        ]);
        $this->crm = CrmIntegration::create([
            'customer_id' => $this->business->id, 'provider' => 'hubspot',
            'status' => 'connected', 'credentials' => ['access_token' => 'fake-token'],
        ]);
    }

    public function test_an_operator_can_import_and_schedule_a_complete_window_without_click_ids_or_advertising(): void
    {
        $second = ['id' => '11'] + $this->deal(['amount' => '0']);
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['total' => 2, 'results' => [$this->deal()], 'paging' => ['next' => ['after' => '1']]])
            ->push(['total' => 2, 'results' => [$second]])
            ->push(['total' => 2, 'results' => [$second, $this->deal()]])
            ->push(['total' => 2, 'results' => [$second, $this->deal(['amount' => '75.0000'])]])]);
        $this->artisan('agents:sync-hubspot', $this->arguments() + ['--schedule' => true])->assertSuccessful();
        $this->assertSame('hubspot:'.$this->crm->id, $this->source->refresh()->native_binding);
        $this->assertSame([], $this->source->import_settings);
        $this->assertTrue($this->source->next_import_at->isFuture());
        $this->assertSame([], $this->source->days()->where('day', '2026-01-01')->sole()->rows);
        $rows = $this->source->days()->where('day', '2026-01-02')->sole()->rows;
        $this->assertSame(['10', '11'], array_column($rows, 'reference'));
        $this->assertSame([10001, 0], array_column($rows, 'amount_cents'));
        $this->assertStringNotContainsString('Private', json_encode($rows));
        $this->artisan('agents:sync-hubspot', $this->arguments())->assertSuccessful();
        $this->assertSame(2, $this->source->days()->count());
        $this->artisan('agents:sync-hubspot', $this->arguments())->assertSuccessful();
        $this->assertSame(3, $this->source->days()->count());
        $this->assertSame(7500, $this->source->days()->where('revision', 2)->sole()->rows[0]['amount_cents']);
        Http::assertSent(function (Request $request) {
            $filters = $request['filterGroups'][0]['filters'];

            return $request->hasHeader('Authorization', 'Bearer fake-token') && ($request['after'] ?? null) === 1
                && $filters[0]['value'] === 'closedwon'
                && $filters[1]['value'] === (string) CarbonImmutable::parse('2025-12-31 13:00 UTC')->getTimestampMs()
                && $filters[2]['value'] === (string) CarbonImmutable::parse('2026-01-02 13:00 UTC')->getTimestampMs()
                && ! in_array('gclid', $request['properties']);
        });
        Http::assertSentCount(4);
        Queue::assertNothingPushed();
        $this->assertFalse(OfflineConversion::forCustomer($this->business)->exists());
        $this->assertNull($this->crm->refresh()->last_synced_at);
    }

    public function test_a_missing_sale_requires_explicit_review_and_rolls_back_the_whole_range(): void
    {
        Http::fake([self::ENDPOINT => Http::sequence()
            ->push(['total' => 1, 'results' => [$this->deal()]])
            ->push(['total' => 0, 'results' => []])
            ->push(['total' => 0, 'results' => []])]);
        $this->artisan('agents:sync-hubspot', ['from' => '2026-01-02'] + $this->arguments())->assertSuccessful();
        $this->artisan('agents:sync-hubspot', $this->arguments())->assertFailed();
        $this->assertCount(1, $this->source->days()->sole()->rows);
        $this->artisan('agents:sync-hubspot', $this->arguments() + ['--confirm-removals' => true])->assertSuccessful();
        $this->assertSame([], $this->source->days()->where('revision', 2)->sole()->rows);
    }

    public function test_incomplete_malformed_or_unavailable_data_never_creates_a_snapshot(): void
    {
        $sequence = Http::sequence()->pushStatus(503)->push([])
            ->push(['total' => 1, 'results' => []])
            ->push(['total' => 2, 'results' => [$this->deal(), $this->deal()]])
            ->push(['total' => 0, 'results' => (object) []]);
        $invalid = [
            ['deal_currency_code' => null], ['deal_currency_code' => 'USD'],
            ['closedate' => '2025-12-31T11:00:00.000Z'], ['closedate' => null],
            ['amount' => '1.001'], ['amount' => null], ['dealstage' => 'closedlost'],
        ];
        foreach ($invalid as $properties) {
            $sequence->push(['total' => 1, 'results' => [$this->deal($properties)]]);
        }
        Http::fake([self::ENDPOINT => $sequence]);
        for ($i = 0; $i < count($invalid) + 5; $i++) {
            $this->artisan('agents:sync-hubspot', $this->arguments() + ['--schedule' => true])->assertFailed();
        }
        $this->assertFalse($this->source->days()->exists());
        $this->assertNull($this->source->refresh()->native_binding);
        $this->assertNull($this->source->next_import_at);
    }

    public function test_invalid_access_and_open_days_never_reach_the_provider(): void
    {
        Http::fake();
        $other = Customer::factory()->createQuietly(['advertising_enabled' => false]);
        $this->artisan('agents:sync-hubspot', ['business' => $other->uuid] + $this->arguments())->assertFailed();
        $this->artisan('agents:sync-hubspot', ['to' => '2026-01-04'] + $this->arguments())->assertFailed();
        $this->artisan('agents:sync-hubspot', ['from' => '2025-11-01'] + $this->arguments())->assertFailed();
        $this->crm->update(['status' => 'disconnected']);
        $this->artisan('agents:sync-hubspot', $this->arguments())->assertFailed();
        Http::assertNothingSent();
    }

    public function test_access_is_rechecked_after_the_search_and_before_committing_a_day(): void
    {
        Http::fake(function () {
            $this->crm->update(['status' => 'disconnected', 'credentials' => null]);

            return Http::response(['total' => 1, 'results' => [$this->deal()]]);
        });
        $this->artisan('agents:sync-hubspot', $this->arguments())->assertFailed();
        $this->assertFalse($this->source->days()->exists());
    }

    private function arguments(): array
    {
        return ['business' => $this->business->uuid, 'source' => $this->source->uuid, 'from' => '2026-01-01', 'to' => '2026-01-02'];
    }

    private function deal(array $properties = []): array
    {
        return ['id' => '10', 'properties' => $properties + [
            'amount' => '100.01', 'deal_currency_code' => 'AUD', 'dealstage' => 'closedwon',
            'closedate' => '2026-01-01T13:00:00.000Z', 'dealname' => 'Private',
        ]];
    }
}
