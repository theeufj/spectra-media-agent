<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\MicrosoftAds\DirectAdReporting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

class AgentDirectMicrosoftAdsTest extends TestCase
{
    private const DISCOVERY = 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/';

    private const REPORT = 'https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/';

    private const DOWNLOAD = 'https://8.8.8.8/performance.zip?sig=test-signature';

    private const INCOMPLETE = ['Code' => 2004, 'ErrorCode' => 'NoCompleteDataAvaliable'];

    private DirectAdReporting $reader;

    private Customer $business;

    private AgentToolGrant $grant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 06:00:00 UTC'));
        config(['microsoftads' => [
            'developer_token' => 'developer-token', 'manager_account_id' => '9999',
            'refresh_token' => 'management-refresh', 'environment' => 'sandbox',
        ]]);
        $this->business = (new Customer)->forceFill([
            'id' => 42, 'timezone' => 'Australia/Sydney', 'currency_code' => 'AUD',
            'microsoft_ads_customer_id' => '2222', 'microsoft_ads_account_id' => '3333',
        ]);
        $this->grant = (new AgentToolGrant)->forceFill([
            'id' => 123, 'customer_id' => 42, 'tool' => 'microsoft_ads', 'credentials' => ['direct' => true],
            'resource_id' => '1234:5678',
        ]);
        $this->reader = new DirectAdReporting;
    }

    public function test_discovery_queries_only_the_current_user_and_lists_distinct_usable_advertisers(): void
    {
        $account = ['Id' => 5678, 'ParentCustomerId' => '1234', 'Name' => 'Company', 'AccountLifeCycleStatus' => 'Active'];
        Http::fake([
            self::DISCOVERY.'User/Query' => Http::response(['User' => ['Id' => 7123]]),
            self::DISCOVERY.'Accounts/Search' => Http::response(['Accounts' => [
                $account, $account,
                ['Id' => 2, 'AccountLifeCycleStatus' => 'Suspended'] + $account,
                ['Id' => true] + $account, ['ParentCustomerId' => '0'] + $account,
                ['Id' => '100:200'] + $account, ['Id' => '9223372036854775808'] + $account,
                ['Id' => '5679', 'Name' => '', 'AccountLifeCycleStatus' => 'Pause'] + $account,
            ]]),
        ]);

        $this->assertSame([
            ['id' => '1234:5678', 'name' => 'Company · 5678'],
            ['id' => '1234:5679', 'name' => 'Microsoft Advertising · 5679'],
        ], $this->reader->discover('owner-access'));
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === self::DISCOVERY.'User/Query' && $r->data() === ['UserId' => null]);
        Http::assertSent(fn (Request $r) => $r->url() === self::DISCOVERY.'Accounts/Search'
            && $r['Predicates'] === [['Field' => 'UserId', 'Operator' => 'Equals', 'Value' => '7123']]
            && $r['PageInfo'] === ['Index' => 0, 'Size' => 1000]);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'POST' || ! $r->hasHeader('Authorization', 'Bearer owner-access')
            || ! $r->hasHeader('DeveloperToken', 'developer-token') || $r->hasHeader('CustomerId') || $r->hasHeader('CustomerAccountId'));
    }

    public function test_incomplete_discovery_never_presents_partial_results_or_leaks_credentials(): void
    {
        $account = ['Id' => 5678, 'ParentCustomerId' => 1234, 'Name' => 'Company', 'AccountLifeCycleStatus' => 'Active'];
        Http::fake([
            self::DISCOVERY.'User/Query' => Http::response(['User' => ['Id' => '7123']]),
            self::DISCOVERY.'Accounts/Search' => Http::sequence()
                ->push(['Accounts' => array_fill(0, 1000, $account)])
                ->push('owner-access', 302, ['Location' => 'https://example.com/redirect']),
        ]);
        try {
            $this->reader->discover('owner-access');
            $this->fail('A failed second page must prevent selection.');
        } catch (WorkUnavailable $e) {
            $this->assertStringNotContainsString('owner-access', $e->getMessage());
        }
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $r) => $r->url() === self::DISCOVERY.'Accounts/Search' && $r['PageInfo']['Index'] === 1);
    }

    public function test_direct_report_uses_only_selected_advertiser_and_owner_token_and_keeps_download_anonymous(): void
    {
        $this->fakeReport('1234,5678,AUD');
        $this->assertSame("date,spend,clicks,conversions\n2026-12-22,9.96,30,1.25", $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business));
        Http::assertSentCount(3);
        foreach (['Submit', 'Poll'] as $operation) {
            Http::assertSent(fn (Request $r) => $r->url() === self::REPORT.$operation && $r->method() === 'POST'
                && $r->hasHeader('Authorization', 'Bearer owner-access') && $r->hasHeader('DeveloperToken', 'developer-token')
                && $r->hasHeader('CustomerId', '1234') && $r->hasHeader('CustomerAccountId', '5678'));
        }
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT.'Submit'
            && $r['ReportRequest']['Type'] === 'AccountPerformanceReportRequest'
            && $r['ReportRequest']['Scope'] === ['AccountIds' => ['5678']]);
        Http::assertSent(fn (Request $r) => $r->url() === self::DOWNLOAD && ! $r->hasHeader('Authorization')
            && ! $r->hasHeader('DeveloperToken') && ! $r->hasHeader('CustomerId') && ! $r->hasHeader('CustomerAccountId'));
        $this->assertSame('2222', $this->business->microsoft_ads_customer_id);
        $this->assertSame('3333', $this->business->microsoft_ads_account_id);
    }

    #[TestWith(['Draft'])]
    #[TestWith(['Pending'])]
    public function test_setup_account_retries_incomplete_data_with_the_previous_fourteen_complete_days(string $status): void
    {
        $this->setupAccount($status);
        $this->fakeReport('1234,5678,AUD', '2026-12-08', incompleteFirst: true);
        $csv = $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business);

        $this->assertSame("date,spend,clicks,conversions\n2026-12-08,9.96,30,1.25", $csv);
        Http::assertSentCount(4);
        $submits = Http::recorded(fn (Request $r) => $r->url() === self::REPORT.'Submit');
        $this->assertCount(2, $submits);
        foreach ([[9, 22], [8, 21]] as $index => [$start, $end]) {
            $request = $submits[$index][0];
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer owner-access'));
            $report = $request['ReportRequest'];
            $this->assertSame(['AccountIds' => ['5678']], $report['Scope']);
            $this->assertTrue($report['ReturnOnlyCompleteData']);
            $this->assertEquals(['Year' => 2026, 'Month' => 12, 'Day' => $start], $report['Time']['CustomDateRangeStart']);
            $this->assertEquals(['Year' => 2026, 'Month' => 12, 'Day' => $end], $report['Time']['CustomDateRangeEnd']);
        }
    }

    public function test_revocation_after_an_incomplete_submit_stops_the_retry(): void
    {
        $this->setupAccount('Pending');
        Http::fake([self::REPORT.'Submit' => Http::response(['OperationErrors' => [self::INCOMPLETE], 'BatchErrors' => null], 400)]);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-access', function () {
                if (Http::recorded()->isNotEmpty()) {
                    throw new WorkUnavailable('microsoft_ads_access', 'Access revoked.');
                }

                return $this->business;
            });
            $this->fail('Revocation must prevent a second submit.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('microsoft_ads_access', $e->issueCode);
        }
        Http::assertSentCount(1);
    }

    #[TestWith([null, [self::INCOMPLETE], 1])]
    #[TestWith(['Draft', [['Code' => 105]], 1])]
    #[TestWith(['Pending', [self::INCOMPLETE, ['Code' => 105]], 1])]
    #[TestWith(['Pending', [self::INCOMPLETE], 1, [['Code' => 105]]])]
    #[TestWith(['Draft', [self::INCOMPLETE], 2])]
    public function test_failed_submits_never_count_as_inactivity(?string $status, array $errors, int $attempts, ?array $batch = null): void
    {
        $this->setupAccount($status);
        Http::fake([self::REPORT.'Submit' => Http::response(['OperationErrors' => $errors, 'BatchErrors' => $batch], 400)]);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business);
            $this->fail('An unsuccessful submit cannot produce a report.');
        } catch (WorkUnavailable $e) {
            $this->assertNotSame('microsoft_ads_empty', $e->issueCode);
        }
        Http::assertSentCount($attempts);
    }

    #[TestWith(['2222,3333,AUD'])]
    #[TestWith(['1234,5678,USD'])]
    #[TestWith(['1234,5679,AUD'])]
    public function test_mismatched_report_is_rejected(string $account): void
    {
        $this->fakeReport($account);
        $this->expectException(WorkUnavailable::class);
        $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business);
    }

    #[TestWith(['customer_id', 43])]
    #[TestWith(['tool', 'google_ads'])]
    #[TestWith(['credentials', []])]
    #[TestWith(['credentials', ['direct' => true, 'setup_status' => 'Draft']])]
    #[TestWith(['resource_id', '1234:5678:1234'])]
    #[TestWith(['resource_id', '1234:+5678'])]
    #[TestWith(['resource_id', '0:5678'])]
    public function test_invalid_grant_cannot_make_a_request(string $field, mixed $value): void
    {
        Http::fake();
        $this->grant->$field = $value;
        try {
            $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business);
            $this->fail('Invalid direct account.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('microsoft_ads_access', $e->issueCode);
        }
        Http::assertNothingSent();
    }

    public function test_malformed_download_url_is_not_a_successful_empty_report(): void
    {
        Http::fake([
            self::REPORT.'Submit' => Http::response(['ReportRequestId' => 'job-1']),
            self::REPORT.'Poll' => Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => []]]),
        ]);
        try {
            $this->reader->export($this->business, $this->grant, 'owner-access', fn () => $this->business);
            $this->fail('Expected an invalid report.');
        } catch (WorkUnavailable $error) {
            $this->assertSame('microsoft_ads_unavailable', $error->issueCode);
        }
    }

    private function setupAccount(?string $status): void
    {
        $this->business->uuid = (string) Str::uuid();
        config(['services.agent_ads.microsoft_ads.setup_workspace_uuid' => $this->business->uuid]);
        if ($status !== null) {
            $this->grant->credentials = ['direct' => true, 'setup_status' => $status];
        }
    }

    private function fakeReport(string $account, string $date = '2026-12-22', bool $incompleteFirst = false): void
    {
        $file = tmpfile();
        $zip = new ZipArchive;
        $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::OVERWRITE);
        $zip->addFromString('report.csv', "TimePeriod,CustomerId,AccountId,CurrencyCode,Spend,Clicks,ConversionsQualified\n{$date},{$account},9.955,30,1.2500");
        $zip->close();
        $submit = Http::sequence();
        if ($incompleteFirst) {
            $submit->push(['OperationErrors' => [self::INCOMPLETE], 'BatchErrors' => null], 400);
        }
        Http::fake([
            self::REPORT.'Submit' => $submit->push(['ReportRequestId' => 'job-1']),
            self::REPORT.'Poll' => Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => self::DOWNLOAD]]),
            self::DOWNLOAD => Http::response(file_get_contents(stream_get_meta_data($file)['uri']), 200, ['Content-Type' => 'application/zip']),
        ]);
        fclose($file);
    }
}
