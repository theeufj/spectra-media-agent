<?php

namespace Tests\Unit\GoogleAds;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\GoogleAds\AgentAdPerformance;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\Lib\V26\GoogleAdsClient;
use Google\Ads\GoogleAds\V26\Common\Metrics;
use Google\Ads\GoogleAds\V26\Common\Segments;
use Google\Ads\GoogleAds\V26\Resources\Customer as GoogleCustomer;
use Google\Ads\GoogleAds\V26\Services\Client\GoogleAdsServiceClient;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Google\Ads\GoogleAds\V26\Services\SearchGoogleAdsRequest;
use Google\ApiCore\PagedListResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Tests\TestCase;

class AgentAdPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCOUNT = '1234567890';

    private const MANAGER = 9998887776;

    private Customer $business;

    private AgentToolGrant $grant;

    private GoogleAdsServiceClient&MockObject $search;

    private AgentAdPerformance $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 21:00:00 UTC')); // 23 December in Sydney.
        config(['agent_work.enabled' => true, 'googleads.mcc_customer_id' => self::MANAGER]);
        $this->business = Customer::factory()->createQuietly([
            'website' => 'https://1.1.1.1', 'timezone' => 'Australia/Sydney', 'currency_code' => 'AUD',
            'agent_invite_only' => true, 'advertising_enabled' => false, 'google_ads_link_status' => 'active',
            'google_ads_customer_id' => '123-456-7890', 'google_ads_manager_customer_id' => '999-888-7776',
        ]);
        $owner = User::factory()->create();
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $hire = new AgentHire;
        $hire->role = 'reporting_analyst';
        $hire->operator_managed = true;
        $hire->status = 'active';
        $hire->settings = [];
        $hire->timezone = $this->business->timezone;
        $this->business->agentHires()->save($hire);
        $this->grant = new AgentToolGrant;
        $this->grant->forceFill([
            'user_id' => $owner->id, 'customer_id' => $this->business->id, 'tool' => 'google_ads',
            'resource_id' => self::ACCOUNT, 'resource_name' => 'Google Ads', 'credentials' => [], 'hire_ids' => [$hire->id],
        ])->save();

        $this->search = $this->createMock(GoogleAdsServiceClient::class);
        $client = $this->createMock(GoogleAdsClient::class);
        $client->method('getLoginCustomerId')->willReturn(self::MANAGER);
        $client->method('getGoogleAdsServiceClient')->willReturn($this->search);
        $this->reader = new class($this->business, $client) extends AgentAdPerformance
        {
            public function __construct(Customer $business, GoogleAdsClient $client)
            {
                $this->customer = $business;
                $this->client = $client;
            }
        };
    }

    public function test_reads_only_the_selected_account_and_preserves_missing_days_fractional_conversions_and_cents(): void
    {
        $rows = [$this->row('2026-12-22'), $this->row('2026-12-09', 50_004_999)];
        $request = null;
        $response = $this->createMock(PagedListResponse::class);
        $response->method('iterateAllElements')->willReturn($rows);
        $this->search->expects($this->once())->method('search')
            ->willReturnCallback(function (SearchGoogleAdsRequest $query) use (&$request, $response) {
                $request = $query;

                return $response;
            });

        $csv = $this->reader->export($this->grant);
        $this->assertInstanceOf(SearchGoogleAdsRequest::class, $request);
        $this->assertSame(self::ACCOUNT, $request->getCustomerId());
        $this->assertStringContainsString('FROM customer WHERE segments.date DURING LAST_14_DAYS', $request->getQuery());
        $this->assertSame("date,spend,clicks,conversions\n2026-12-09,50.00,123,1.75\n2026-12-22,12.35,123,1.75", $csv);

        $hire = $this->business->agentHires()->sole();
        $hire->settings = ['performance_csv' => $csv];
        $window = PerformanceWindow::forHire($hire);
        $this->assertSame(['2026-12-22' => ['spend' => 1235, 'clicks' => 123, 'conversions' => 1.75]], $window->days);
        $this->assertSame(5000, $window->prior['2026-12-09']['spend']);
        $this->assertSame('Incomplete week', $window->warnings[0]['title']);
    }

    public static function noAccess(): array
    {
        return array_map(fn ($case) => [$case], ['other_workspace', 'other_account', 'manager', 'link_lost', 'owner_removed',
            'revoked', 'paused', 'wrong_manager', 'wrong_tool', 'disabled']);
    }

    #[DataProvider('noAccess')]
    public function test_access_changes_prevent_a_provider_read(string $case): void
    {
        match ($case) {
            'other_workspace' => $this->grant->customer_id = Customer::factory()->createQuietly()->id,
            'other_account' => Customer::whereKey($this->business->id)->update(['google_ads_customer_id' => '1222333444']),
            'manager' => Customer::whereKey($this->business->id)->update(['google_ads_customer_is_manager' => true]),
            'link_lost' => Customer::whereKey($this->business->id)->update(['google_ads_link_status' => 'pending']),
            'owner_removed' => $this->business->users()->detach(),
            'revoked' => AgentToolGrant::whereKey($this->grant->id)->delete(),
            'paused' => $this->business->agentHires()->update(['status' => 'paused']),
            'wrong_manager' => Customer::whereKey($this->business->id)->update(['google_ads_manager_customer_id' => '9999999900']),
            'wrong_tool' => $this->grant->tool = 'ga4',
            'disabled' => config(['agent_work.enabled' => false]),
            default => $this->fail('Unexpected access scenario.'),
        };

        $this->search->expects($this->never())->method('search');
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('Google Ads access has changed');
        $this->reader->export($this->grant);
    }

    public function test_disconnecting_while_waiting_for_google_discards_the_result(): void
    {
        $response = $this->createMock(PagedListResponse::class);
        $response->method('iterateAllElements')->willReturnCallback(function () {
            AgentToolGrant::whereKey($this->grant->id)->delete();

            return [$this->row()];
        });
        $this->search->expects($this->once())->method('search')->willReturn($response);
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('Google Ads access has changed');
        $this->reader->export($this->grant);
    }

    public static function invalidResults(): array
    {
        return array_map(fn ($case) => [$case], ['empty', 'other_account', 'today', 'duplicate', 'negative', 'overflow', 'incomplete']);
    }

    #[DataProvider('invalidResults')]
    public function test_invalid_or_empty_responses_never_publish_a_partial_or_zero_report(string $case): void
    {
        $rows = match ($case) {
            'empty' => [],
            'other_account' => [$this->row(account: '1234567899')],
            'today' => [$this->row('2026-12-23')],
            'duplicate' => [$this->row(), $this->row()],
            'negative' => [$this->row(micros: -1)],
            'overflow' => [$this->row(micros: PHP_INT_MAX)],
            'incomplete' => [$this->row()->setMetrics(new Metrics)],
            default => $this->fail('Unexpected result scenario.'),
        };
        $response = $this->createMock(PagedListResponse::class);
        $response->method('iterateAllElements')->willReturn($rows);
        $this->search->expects($this->once())->method('search')->willReturn($response);
        $this->expectException(WorkUnavailable::class);
        $this->reader->export($this->grant);
    }

    public function test_transport_errors_do_not_disclose_account_or_token_details(): void
    {
        $this->search->expects($this->once())->method('search')->willThrowException(new \RuntimeException('secret'));
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('Google Ads could not return a complete report. Check account access and try again.');
        $this->reader->export($this->grant);
    }

    private function row(string $date = '2026-12-22', int $micros = 12_345_000, string $account = self::ACCOUNT): GoogleAdsRow
    {
        return new GoogleAdsRow([
            'customer' => new GoogleCustomer(['id' => $account, 'time_zone' => 'Australia/Sydney', 'currency_code' => 'AUD', 'manager' => false]),
            'segments' => new Segments(['date' => $date]),
            'metrics' => new Metrics(['cost_micros' => $micros, 'clicks' => 123, 'conversions' => 1.75]),
        ]);
    }
}
