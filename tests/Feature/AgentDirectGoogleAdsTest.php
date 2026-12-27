<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\GoogleAds\DirectAdReporting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class AgentDirectGoogleAdsTest extends TestCase
{
    use DatabaseTransactions;

    private const API = 'https://googleads.googleapis.com/v26/customers';

    private const ID = '1234567890';

    private const SEARCH = self::API.'/'.self::ID.'/googleAds:search';

    private DirectAdReporting $reader;

    private Customer $business;

    private AgentToolGrant $grant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 21:00:00 UTC'));
        config(['googleads.path' => null, 'services.google.ads_api_version' => 'V26']);
        $this->reader = app(DirectAdReporting::class);
        $this->business = Customer::factory()->createQuietly([
            'advertising_enabled' => false, 'agent_invite_only' => true, 'currency_code' => 'AUD',
            'google_ads_customer_id' => '8888888888', 'google_ads_manager_customer_id' => '9999999999',
        ]);
        $this->grant = new AgentToolGrant;
        $this->grant->forceFill([
            'customer_id' => $this->business->id, 'tool' => 'google_ads', 'resource_id' => self::ID,
            'credentials' => ['direct' => true],
        ]);
    }

    private function account(string $id = self::ID): array
    {
        return ['id' => $id, 'manager' => false, 'status' => 'ENABLED', 'testAccount' => false];
    }

    private function row(string $date = '2026-12-22', string $micros = '12345000'): array
    {
        return [
            'customer' => $this->account() + ['currencyCode' => 'AUD', 'timeZone' => 'Australia/Sydney'],
            'segments' => ['date' => $date],
            'metrics' => ['costMicros' => $micros, 'clicks' => '123', 'conversions' => 1.75],
        ];
    }

    private function assertOwnerRequest(Request $request): void
    {
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer owner-token'));
        $this->assertFalse($request->hasHeader('developer-token'));
        $this->assertFalse($request->hasHeader('login-customer-id'));
        $this->assertFalse($request->hasHeader('linked-customer-id'));
        $this->assertStringNotContainsString('manager-refresh', $request->body());
        $this->assertStringNotContainsString('owner-token', $request->url());
    }

    private function campaign(string $id, string $status, string $cost, string $clicks, float $conversions): array
    {
        return [
            'customer' => $this->account() + ['currencyCode' => 'AUD', 'timeZone' => 'Australia/Sydney'],
            'campaign' => ['id' => $id, 'status' => $status],
            'metrics' => ['costMicros' => $cost, 'clicks' => $clicks, 'conversions' => $conversions],
        ];
    }

    public function test_campaign_review_handles_local_dates_status_and_fractional_conversions_without_inventing_losses(): void
    {
        $this->grant->credentials = ['direct' => true, 'campaign_review_for' => 'authorised'];
        Http::fake([self::SEARCH => Http::response(['results' => [
            $this->campaign('1', 'PAUSED', '12120000', '10', 0),
            $this->campaign('2', 'ENABLED', '9120000', '0', 0),
            $this->campaign('3', 'ENABLED', '3000000', '8', 1.25),
            $this->campaign('4', 'ENABLED', '999', '3', 0.001),
            $this->campaign('5', 'ENABLED', '0', '0', 0),
        ]])]);
        $rows = $this->reader->campaignReview($this->business, $this->grant, 'owner-token');
        $this->assertCount(5, $rows);
        $this->assertStringContainsString('Currently paused. 2026-12-16 to 2026-12-22 (Australia/Sydney)', $rows[0]['detail']);
        $this->assertStringContainsString('Spend without clicks', $rows[1]['title']);
        $this->assertStringContainsString('attributed conversions 1.25', $rows[2]['detail']);
        $this->assertStringContainsString('AUD under 0.01, clicks 3, attributed conversions under 0.01', $rows[3]['detail']);
        $this->assertStringContainsString('Check delivery', $rows[4]['title']);
        $this->assertStringNotContainsString('No attributed conversions', json_encode($rows));
        $this->assertOwnerRequest(Http::recorded()->first()[0]);
    }

    #[TestWith(['customer.currencyCode', 'USD'])]
    #[TestWith(['customer.id', '3333333333'])]
    #[TestWith(['customer.manager', true])]
    #[TestWith(['customer.timeZone', 'UTC'])]
    #[TestWith(['campaign.status', 'REMOVED'])]
    #[TestWith(['campaign.id', '1'])]
    #[TestWith(['metrics.costMicros', '20000000'])]
    #[TestWith(['metrics.clicks', '3.3'])]
    #[TestWith(['metrics.conversions', null])]
    public function test_campaign_review_discards_the_whole_ranking_if_any_row_is_invalid(string $field, mixed $value): void
    {
        $this->grant->credentials = ['direct' => true, 'campaign_review_for' => 'authorised'];
        $row = $this->campaign('2', 'ENABLED', '6000000', '8', 1);
        data_set($row, $field, $value);
        Http::fake([self::SEARCH => Http::response(['results' => [
            $this->campaign('1', 'ENABLED', '12120000', '10', 0), $row,
        ]])]);
        $this->expectException(WorkUnavailable::class);
        $this->reader->campaignReview($this->business, $this->grant, 'owner-token');
    }

    public function test_discovery_only_offers_direct_live_advertisers_and_never_follows_a_manager_tree(): void
    {
        $ids = [
            self::ID => ['descriptiveName' => 'Local cycles'],
            '2222222222' => ['manager' => true],
            '3333333333' => ['status' => 'SUSPENDED'],
            '4444444444' => ['testAccount' => true],
            '5555555555' => ['id' => self::ID],
            '6666666666' => [],
        ];
        $names = ['customers/'.self::ID, 'customers/../../evil', 'customers/123', 'customers/7777777777'];
        $fakes = [self::API.'/7777777777/googleAds:search' => Http::response([], 403)];
        foreach ($ids as $id => $overrides) {
            $names[] = 'customers/'.$id;
            $fakes[self::API.'/'.$id.'/googleAds:search'] = Http::response(['results' => [['customer' => $overrides + $this->account((string) $id)]]]);
        }
        Http::fake([self::API.':listAccessibleCustomers' => Http::response(['resourceNames' => $names])] + $fakes);

        $this->assertSame([
            ['id' => self::ID, 'name' => 'Local cycles · '.self::ID],
            ['id' => '6666666666', 'name' => 'Google Ads · 6666666666'],
        ], $this->reader->discover('owner-token'));
        Http::assertSentCount(8);
        foreach (Http::recorded() as [$request]) {
            $this->assertOwnerRequest($request);
            if ($request->url() === self::API.':listAccessibleCustomers') {
                $this->assertSame('GET', $request->method());

                continue;
            }
            $this->assertArrayHasKey($request->url(), $fakes);
            $this->assertSame('POST', $request->method());
            $this->assertSame(['query'], array_keys($request->data()));
            $this->assertStringEndsWith('FROM customer LIMIT 1', $request['query']);
            $this->assertStringNotContainsString('metrics.', $request['query']);
        }
    }

    public function test_project_approval_failure_is_not_misreported_as_an_empty_account_picker(): void
    {
        Http::fake([
            self::API.':listAccessibleCustomers' => Http::response(['resourceNames' => ['customers/'.self::ID]]),
            self::SEARCH => Http::response(['error' => ['details' => [['errors' => [[
                'errorCode' => ['authorizationError' => 'CLOUD_PROJECT_NOT_APPROVED_FOR_PRODUCTION'],
            ]]]]]], 403),
        ]);
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('SiteToSpend needs Google Ads production approval');
        $this->reader->discover('owner-token');
    }

    public function test_export_reads_only_the_chosen_account_and_preserves_missing_days_cents_and_fractional_conversions(): void
    {
        Http::fake([self::SEARCH => Http::response(['results' => [$this->row(), $this->row('2026-12-09', '50004999')]])]);
        $csv = $this->reader->export($this->business, $this->grant, 'owner-token');
        $this->assertSame("date,spend,clicks,conversions\n2026-12-09,50.00,123,1.75\n2026-12-22,12.35,123,1.75", $csv);
        Http::assertSentCount(1);
        [$request] = Http::recorded()->sole();
        $this->assertOwnerRequest($request);
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::SEARCH, $request->url());
        $this->assertSame(['query'], array_keys($request->data()));
        $this->assertStringContainsString('FROM customer WHERE segments.date DURING LAST_14_DAYS', $request['query']);
        $this->assertStringNotContainsString('campaign.', $request['query']);
    }

    public function test_direct_read_requires_no_manager_config_and_never_uses_a_manager_login(): void
    {
        Http::fake([self::API.':listAccessibleCustomers' => Http::response(['resourceNames' => []])]);
        $this->assertSame([], $this->reader->discover('owner-token'));
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => $request->hasHeader('developer-token') || $request->hasHeader('login-customer-id'));
    }

    public static function invalidBindings(): array
    {
        return [
            [['tool' => 'microsoft_ads']], [['customer_id' => -1]], [['resource_id' => '123/../../mutate']],
            [['credentials' => []]], [['credentials' => ['direct' => 'true']]],
        ];
    }

    #[DataProvider('invalidBindings')]
    public function test_unbound_grants_are_rejected_before_contacting_google(array $change): void
    {
        $this->grant->forceFill($change);
        $this->expectException(WorkUnavailable::class);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-token');
        } finally {
            Http::assertNothingSent();
        }
    }

    public static function invalidReports(): array
    {
        return [
            [['customer' => ['manager' => true]]], [['customer' => ['id' => '8888888888']]],
            [['customer' => ['status' => 'CANCELED']]], [['customer' => ['currencyCode' => 'USD']]],
            [['metrics' => ['costMicros' => '-1']]], [['metrics' => ['clicks' => null]]],
            [['segments' => ['date' => '2026-12-23']]], [[], ['nextPageToken' => 'incomplete']],
        ];
    }

    #[DataProvider('invalidReports')]
    public function test_bad_or_partial_reports_are_never_published(array $change, array $metadata = []): void
    {
        Http::fake([self::SEARCH => Http::response(['results' => [array_replace_recursive($this->row(), $change)]] + $metadata)]);
        $this->expectException(WorkUnavailable::class);
        $this->reader->export($this->business, $this->grant, 'owner-token');
    }

    #[TestWith(['{"fieldMask":"customer.id,metrics.clicks","queryResourceConsumption":"324"}', 'google_ads_empty'])]
    #[TestWith(['{"results":[]}', 'google_ads_empty'])]
    #[TestWith(['{"results":null}', 'google_ads_unavailable'])]
    #[TestWith(['{"results":{}}', 'google_ads_unavailable'])]
    #[TestWith(['{"error":{},"results":[]}', 'google_ads_unavailable'])]
    #[TestWith(['{"fieldMask":"customer.id","nextPageToken":"more"}', 'google_ads_unavailable'])]
    #[TestWith(['[]', 'google_ads_unavailable'])]
    #[TestWith(['{}', 'google_ads_unavailable'])]
    public function test_only_a_complete_search_can_signal_no_activity(string $body, string $expected): void
    {
        Http::fake([self::SEARCH => Http::response($body)]);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-token');
            $this->fail('Expected a response without daily figures.');
        } catch (WorkUnavailable $error) {
            $this->assertSame($expected, $error->issueCode);
        }
    }

    public function test_redirects_and_errors_never_expose_credentials(): void
    {
        Http::fake([self::SEARCH => Http::response('private account details', 307, ['Location' => 'https://other.invalid'])]);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-token');
            $this->fail('A redirect must never yield a report.');
        } catch (WorkUnavailable $error) {
            $this->assertSame('google_ads_unavailable', $error->issueCode);
            $this->assertNull($error->getPrevious());
            $this->assertStringNotContainsString('private account details', $error->getMessage());
            $this->assertStringNotContainsString('owner-token', $error->getMessage());
            $this->assertStringNotContainsString(self::ID, $error->getMessage());
        }
        Http::assertSentCount(1);
    }
}
