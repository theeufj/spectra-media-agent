<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\MicrosoftAds\DirectAdReporting;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

class AgentDirectMicrosoftAdsTest extends TestCase
{
    private const DISCOVERY = 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/';

    private const REPORT = 'https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/';

    private const DOWNLOAD = 'https://8.8.8.8/performance.zip?sig=test-signature';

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

    private function fakeReport(string $account): void
    {
        $file = tmpfile();
        $zip = new ZipArchive;
        $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::OVERWRITE);
        $zip->addFromString('report.csv', "TimePeriod,CustomerId,AccountId,CurrencyCode,Spend,Clicks,ConversionsQualified\n2026-12-22,{$account},9.955,30,1.2500");
        $zip->close();
        Http::fake([
            self::REPORT.'Submit' => Http::response(['ReportRequestId' => 'job-1']),
            self::REPORT.'Poll' => Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => self::DOWNLOAD]]),
            self::DOWNLOAD => Http::response(file_get_contents(stream_get_meta_data($file)['uri']), 200, ['Content-Type' => 'application/zip']),
        ]);
        fclose($file);
    }
}
