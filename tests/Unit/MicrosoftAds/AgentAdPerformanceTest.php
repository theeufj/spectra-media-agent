<?php

namespace Tests\Unit\MicrosoftAds;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\MicrosoftAds\AgentAdPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class AgentAdPerformanceTest extends TestCase
{
    use DatabaseTransactions;

    private const LOGIN = 'https://login.microsoftonline.com/common/oauth2/v2.0/token';

    private const REPORT = 'https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/';

    private const DOWNLOAD = 'https://8.8.8.8/report.zip?sig=test-signature';

    private const HEADER = '"TimePeriod","CustomerId","AccountId","CurrencyCode","Spend","Clicks","ConversionsQualified"';

    private const ROW = '"12/22/2026","1234","5678","AUD","9.955","30","1.2500"';

    private Customer $business;

    private AgentToolGrant $grant;

    private AgentAdPerformance $reader;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 06:00:00 UTC'));
        config(['agent_work.enabled' => true, 'microsoftads' => [
            'developer_token' => 'developer-token', 'client_id' => 'reporter', 'client_secret' => 'secret',
            'refresh_token' => 'management-refresh', 'manager_account_id' => '9999',
        ]]);
        Cache::put('enabled_platform_slugs', ['microsoft' => true]);
        $this->business = Customer::factory()->createQuietly([
            'website' => 'https://1.1.1.1', 'timezone' => 'Australia/Sydney', 'currency_code' => 'AUD',
            'agent_invite_only' => true, 'advertising_enabled' => false,
            'microsoft_ads_customer_id' => '1234', 'microsoft_ads_account_id' => '5678',
        ]);
        $owner = User::factory()->create();
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $hire = new AgentHire;
        $hire->forceFill(['role' => 'reporting_analyst', 'operator_managed' => true, 'status' => 'active',
            'settings' => [], 'timezone' => $this->business->timezone]);
        $this->business->agentHires()->save($hire);
        $this->grant = new AgentToolGrant;
        $this->grant->forceFill([
            'user_id' => $owner->id, 'customer_id' => $this->business->id, 'tool' => 'microsoft_ads',
            'resource_id' => '1234:5678', 'resource_name' => 'Microsoft Advertising', 'credentials' => [], 'hire_ids' => [$hire->id],
        ])->save();
        $this->reader = new AgentAdPerformance($this->business);
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        parent::tearDown();
    }

    public function test_only_the_linked_account_is_requested_and_the_zip_download_has_no_credentials(): void
    {
        $data = self::ROW."\r\n".'"2026-12-09","1234","5678","AUD","50.00","1","0"';
        $this->fakeReport($data);
        $csv = $this->reader->export($this->grant);
        $this->assertSame("date,spend,clicks,conversions\n2026-12-09,50.00,1,0.00\n2026-12-22,9.96,30,1.25", $csv);
        $hire = $this->business->agentHires()->sole();
        $hire->settings = ['performance_csv' => $csv];
        $window = PerformanceWindow::forHire($hire);
        $this->assertSame(996, $window->days['2026-12-22']['spend']);
        $this->assertCount(1, $window->days);
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => $r->url() === self::LOGIN && $r['refresh_token'] === 'management-refresh');
        Http::assertSent(function (Request $r) {
            if ($r->url() !== self::REPORT.'Submit') {
                return false;
            }
            $report = $r['ReportRequest'];
            $this->assertSame('AccountPerformanceReportRequest', $report['Type']);
            $this->assertSame('Daily', $report['Aggregation']);
            $this->assertSame('GreenwichMeanTimeDublinEdinburghLisbonLondon', $report['Time']['ReportTimeZone']);
            $this->assertSame(['AccountIds' => ['5678']], $report['Scope']);
            $this->assertSame(['Year' => 2026, 'Month' => 12, 'Day' => 9], $report['Time']['CustomDateRangeStart']);
            $this->assertSame(['Year' => 2026, 'Month' => 12, 'Day' => 22], $report['Time']['CustomDateRangeEnd']);
            $this->assertSame(str_getcsv(self::HEADER, escape: ''), $report['Columns']);
            $this->assertTrue($report['ReturnOnlyCompleteData']);

            return true;
        });
        foreach (['Submit', 'Poll'] as $operation) {
            Http::assertSent(fn (Request $r) => $r->url() === self::REPORT.$operation && $r->method() === 'POST'
                && $r->hasHeader('Authorization', 'Bearer management-access') && $r->hasHeader('DeveloperToken', 'developer-token')
                && $r->hasHeader('CustomerId', '9999') && $r->hasHeader('CustomerAccountId', '5678'));
        }
        Http::assertSent(fn (Request $r) => $r->url() === self::DOWNLOAD && $r->method() === 'GET'
            && ! $r->hasHeader('Authorization') && ! $r->hasHeader('DeveloperToken') && ! $r->hasHeader('CustomerId'));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['2026-12-22 21:00:00 UTC'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['2026-12-23 02:59:59 UTC'])]
    public function test_sydney_morning_and_late_conversions_never_request_an_unfinished_utc_day(string $instant): void
    {
        $this->travelTo(CarbonImmutable::parse($instant));
        $this->fakeReport(str_replace('12/22/2026', '12/21/2026', self::ROW));
        $this->assertStringContainsString('2026-12-21,9.96,30,1.25', $this->reader->export($this->grant));
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT.'Submit'
            && $r['ReportRequest']['Time']['CustomDateRangeEnd'] === ['Year' => 2026, 'Month' => 12, 'Day' => 21]);
    }

    public function test_a_slow_report_is_bounded_and_a_retry_reuses_the_request_id(): void
    {
        $poll = Http::sequence();
        for ($i = 0; $i < 5; $i++) {
            $poll->push(['ReportRequestStatus' => ['Status' => 'Pending']]);
        }
        $poll->push(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => self::DOWNLOAD]]);
        $this->fakeReport(poll: $poll);
        try {
            $this->reader->export($this->grant);
            $this->fail('The worker should not wait indefinitely.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('microsoft_ads_pending', $e->issueCode);
        }
        $this->assertStringContainsString('2026-12-22,9.96,30,1.25', $this->reader->export($this->grant));
        Http::assertSentCount(9);
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT.'Poll' && $r['ReportRequestId'] === 'job-1');
    }

    public static function invalidAccess(): array
    {
        return array_map(fn ($v) => [$v], ['disabled', 'customer', 'account', 'manager', 'owner', 'paused', 'removed', 'other_business', 'sandbox']);
    }

    #[DataProvider('invalidAccess')]
    public function test_stale_or_missing_consent_prevents_even_a_platform_login(string $scenario): void
    {
        Http::fake();
        match ($scenario) {
            'disabled' => Cache::put('enabled_platform_slugs', ['microsoft' => false]),
            'customer' => $this->business->update(['microsoft_ads_customer_id' => '1235']),
            'account' => $this->business->update(['microsoft_ads_account_id' => null]),
            'manager' => config(['microsoftads.manager_account_id' => '5678']),
            'owner' => $this->business->users()->detach(),
            'paused' => $this->business->agentHires()->update(['status' => 'paused']),
            'removed' => AgentToolGrant::whereKey($this->grant)->delete(),
            'other_business' => $this->reader = new AgentAdPerformance(Customer::factory()->createQuietly()),
            'sandbox' => $this->business->forceFill(['is_sandbox' => true])->save(),
            default => $this->fail('Unknown access scenario.'),
        };
        try {
            $this->reader->export($this->grant);
            $this->fail('This grant is no longer valid.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('microsoft_ads_access', $e->issueCode);
        }
        Http::assertNothingSent();
    }

    public function test_revocation_while_polling_discards_the_url_before_download(): void
    {
        $this->fakeReport(poll: function () {
            AgentToolGrant::whereKey($this->grant)->delete();

            return Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => self::DOWNLOAD]]);
        });
        try {
            $this->reader->export($this->grant);
            $this->fail('Revocation must win before download.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('microsoft_ads_access', $e->issueCode);
        }
        Http::assertSentCount(3);
    }

    public static function badData(): array
    {
        return [
            ['2026-12-22,1235,5678,AUD,1,1,1'],
            ['2026-12-22,1234,5679,AUD,1,1,1'],
            ['2026-12-22,1234,5678,USD,1,1,1'],
            ['2026-12-22,1234,5678,AUD,,1,1'],
            ['2026-12-22,1234,5678,AUD,1000000000,1,1'],
            ['2026-12-22,1234,5678,AUD,1,1.1,1'],
            ['2026-12-22,1234,5678,AUD,1,1,-1'],
            ['2026-12-23,1234,5678,AUD,1,1,1'],
            ['2026-12-08,1234,5678,AUD,1,1,1'],
            [self::ROW."\n2026-12-22,1234,5678,AUD,1,1,1"],
            [str_repeat('1', 33000)],
        ];
    }

    #[DataProvider('badData')]
    public function test_unverified_data_never_yields_a_partial_report(string $line): void
    {
        $this->fakeReport($line);
        $this->expectException(WorkUnavailable::class);
        $this->reader->export($this->grant);
    }

    public function test_a_private_download_address_is_rejected_without_following_it_or_returning_provider_data(): void
    {
        $this->fakeReport(poll: Http::response(['ReportRequestStatus' => [
            'Status' => 'Success', 'ReportDownloadUrl' => 'https://127.0.0.1/sensitive?sig=test-signature',
        ]]));
        try {
            $this->reader->export($this->grant);
            $this->fail('Private host accepted.');
        } catch (WorkUnavailable $e) {
            $this->assertStringNotContainsString('test-signature', $e->getMessage());
        }
        Http::assertSentCount(3);
    }

    private function fakeReport(string $data = self::ROW, mixed $poll = null): void
    {
        $file = tmpfile();
        $zip = new ZipArchive;
        $zip->open(stream_get_meta_data($file)['uri'], ZipArchive::OVERWRITE);
        $zip->addFromString('report.csv', "\xEF\xBB\xBF".self::HEADER."\r\n".$data."\r\n");
        $zip->close();
        Http::fake([
            self::LOGIN => Http::response(['access_token' => 'management-access', 'expires_in' => 3600]),
            self::REPORT.'Submit' => Http::response(['ReportRequestId' => 'job-1']),
            self::REPORT.'Poll' => $poll ?? Http::response(['ReportRequestStatus' => ['Status' => 'Success', 'ReportDownloadUrl' => self::DOWNLOAD]]),
            self::DOWNLOAD => Http::response(file_get_contents(stream_get_meta_data($file)['uri']), 200, ['Content-Type' => 'application/zip']),
        ]);
        fclose($file);
    }
}
