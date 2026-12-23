<?php

namespace App\Services\MicrosoftAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Analysis\ExportRows;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\Crawling\PublicWebsiteFetcher;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use ZipArchive;

/** Account-level reads only. Do not save the downloaded report or its signed URL. */
final class AgentAdPerformance extends BaseMicrosoftAdsService
{
    // The old Conversions column is deprecated and now reports zero.
    private const COLUMNS = ['TimePeriod', 'CustomerId', 'AccountId', 'CurrencyCode', 'Spend', 'Clicks', 'ConversionsQualified'];

    public function __construct(Customer $customer)
    {
        // Defer the management account login until the current grant has been checked.
        $this->customer = $customer;
    }

    public function export(AgentToolGrant $grant): string
    {
        try {
            $business = $this->requireCurrent($grant);
            $this->accessToken = null;
            parent::__construct($business);
            if (! $this->ensureAuthenticated() || blank($this->config['developer_token'] ?? null)) {
                throw new WorkUnavailable('microsoft_ads_access', 'SiteToSpend needs to check its Microsoft Advertising connection.');
            }

            // Microsoft returns UTC days and conversions can take three hours to settle.
            // Exclude the in-progress day for both UTC reporting and the business.
            $cutoff = CarbonImmutable::now('UTC')->subHours(3)->startOfDay();
            $localDate = CarbonImmutable::today($business->timezone ?: 'UTC')->toDateString();
            $today = CarbonImmutable::parse(min($cutoff->toDateString(), $localDate), 'UTC');
            $url = $this->reportUrl($grant, $today);
            $this->requireCurrent($grant);
            $csv = $this->download($url);
            $business = $this->requireCurrent($grant);

            return $this->format($csv, $business, $today);
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Provider errors and download exceptions may contain credentials.
            throw new WorkUnavailable('microsoft_ads_unavailable', 'Microsoft Advertising could not return a complete report. Check account access and retry.');
        }
    }

    private function requireCurrent(AgentToolGrant $grant): Customer
    {
        $business = Customer::find($this->customer->id);
        if ($business && config('agent_work.enabled') && EnabledPlatform::isEnabled('microsoft')
            && $grant->tool === 'microsoft_ads' && $grant->exists && ! $grant->isDirty()
            && $grant->customer_id === $business->id && $grant->resource_id === AgentTools::managedMicrosoftAccount($business)) {
            $tools = app(AgentTools::class);
            foreach ($business->agentHires()->whereKey($grant->hire_ids)->where('status', 'active')->get() as $hire) {
                if (($tools->forHire($hire, $business)['microsoft_ads'] ?? null)?->is($grant)) {
                    return $business;
                }
            }
        }

        throw new WorkUnavailable('microsoft_ads_access', 'Microsoft Advertising access has changed. Review the selected managed account.');
    }

    private function reportUrl(AgentToolGrant $grant, CarbonImmutable $today): string
    {
        // Share a short-lived request ID between retries for this exact grant and date.
        // Limit the total polling time so the job can finish its other reads.
        $key = "agent-ms-report:{$grant->customer_id}:{$grant->id}:{$grant->resource_id}:".$today->toDateString();
        $id = Cache::get($key);
        if (! $id) {
            $date = static fn (CarbonImmutable $day) => ['Year' => $day->year, 'Month' => $day->month, 'Day' => $day->day];
            $result = $this->request($grant, 'Submit', ['ReportRequest' => [
                'Type' => 'AccountPerformanceReportRequest', 'ReportName' => 'Daily performance',
                'Format' => 'Csv', 'FormatVersion' => '2.0', 'Aggregation' => 'Daily',
                'ReturnOnlyCompleteData' => true, 'ExcludeColumnHeaders' => false,
                'ExcludeReportHeader' => true, 'ExcludeReportFooter' => true,
                'Columns' => self::COLUMNS, 'Scope' => ['AccountIds' => [(string) $this->customer->microsoft_ads_account_id]],
                // This sets Microsoft's notion of today, not the time zone of the downloaded data.
                'Time' => [
                    'ReportTimeZone' => 'GreenwichMeanTimeDublinEdinburghLisbonLondon',
                    'CustomDateRangeStart' => $date($today->subDays(14)),
                    'CustomDateRangeEnd' => $date($today->subDay()),
                ],
            ]]);
            $id = $result['ReportRequestId'] ?? null;
            if (! is_string($id) || blank($id) || strlen($id) > 40) {
                throw new \UnexpectedValueException;
            }
            Cache::put($key, $id, 600);
        }

        $until = microtime(true) + 10;
        for ($attempt = 0; $attempt < 5 && microtime(true) < $until; $attempt++) {
            if ($attempt) {
                Sleep::sleep(1);
            }
            $result = $this->request($grant, 'Poll', ['ReportRequestId' => $id]);
            $report = $result['ReportRequestStatus'] ?? [];
            if (($report['Status'] ?? null) === 'Pending') {
                continue;
            }
            Cache::forget($key);
            if (($report['Status'] ?? null) !== 'Success') {
                throw new \UnexpectedValueException;
            }
            if (blank($report['ReportDownloadUrl'] ?? null)) {
                throw new WorkUnavailable('microsoft_ads_empty', 'Microsoft Advertising returned no recorded activity for the last 14 completed days.');
            }

            return $report['ReportDownloadUrl'];
        }

        throw new WorkUnavailable('microsoft_ads_pending', 'Microsoft Advertising is still preparing the report. Retry in a few minutes.');
    }

    private function request(AgentToolGrant $grant, string $operation, array $body): array
    {
        $business = $this->requireCurrent($grant);
        $host = ($this->config['environment'] ?? 'production') === 'sandbox'
            ? 'reporting.api.sandbox.bingads.microsoft.com' : 'reporting.api.bingads.microsoft.com';
        $response = Http::acceptJson()->withToken($this->accessToken)->withHeaders([
            'DeveloperToken' => $this->config['developer_token'],
            'CustomerId' => (string) $this->config['manager_account_id'],
            'CustomerAccountId' => (string) $business->microsoft_ads_account_id,
        ])->withoutRedirecting()->connectTimeout(2)->timeout(5)
            ->post("https://{$host}/Reporting/v13/GenerateReport/{$operation}", $body);
        if (! $response->ok()) {
            throw new \RuntimeException;
        }

        return $response->json();
    }

    private function download(#[\SensitiveParameter] string $url): string
    {
        // Microsoft rotates the download host. Pin public DNS and send no API headers.
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || (parse_url($url, PHP_URL_PORT) ?? 443) !== 443) {
            throw new \UnexpectedValueException;
        }
        $response = app(PublicWebsiteFetcher::class)->getWithoutRedirects($url);
        if (! $response->ok() || strlen($response->body()) > 65_536) {
            throw new \UnexpectedValueException;
        }
        $stream = tmpfile();
        if (! $stream) {
            throw new \RuntimeException;
        }

        try {
            $zip = new ZipArchive;
            if (fwrite($stream, $response->body()) !== strlen($response->body()) || ! fflush($stream)
                || $zip->open(stream_get_meta_data($stream)['uri'], ZipArchive::RDONLY) !== true) {
                throw new \UnexpectedValueException;
            }
            try {
                $entry = $zip->statIndex(0);
                if ($zip->numFiles !== 1 || ! $entry || $entry['size'] > 32_768 || ! str_ends_with(strtolower($entry['name']), '.csv')) {
                    throw new \UnexpectedValueException;
                }
                $csv = $zip->getFromIndex(0, 32_769);
                if (! is_string($csv) || strlen($csv) !== $entry['size']) {
                    throw new \UnexpectedValueException;
                }

                return $csv;
            } finally {
                $zip->close();
            }
        } finally {
            fclose($stream);
        }
    }

    private function format(string $csv, Customer $business, CarbonImmutable $today): string
    {
        $valid = $days = [];
        for ($i = 1; $i <= 14; $i++) {
            $date = $today->subDays($i);
            $valid[$date->format('Y-m-d')] = $valid[$date->format('n/j/Y')] = $valid[$date->format('m/d/Y')] = $date->toDateString();
        }
        $currency = $business->currency_code ? $business->billingCurrency() : null;
        $rows = ExportRows::read('microsoft_ads', $csv, array_map('strtolower', self::COLUMNS), 14);
        foreach ($rows as [$date, $customer, $account, $code, $spend, $clicks, $conversions]) {
            $day = $valid[$date] ?? null;
            $currency ??= $code;
            if (! $day || isset($days[$day]) || $customer !== (string) $business->microsoft_ads_customer_id
                || $account !== (string) $business->microsoft_ads_account_id || ! preg_match('/^[A-Z]{3}$/D', $code)
                || $currency !== $code || ! preg_match('/^\d{1,9}$/D', $clicks)) {
                throw new WorkUnavailable('microsoft_ads_data', 'Microsoft Advertising returned inconsistent account details or daily figures.');
            }
            $days[$day] = implode(',', [$day, $this->decimal($spend), $clicks, $this->decimal($conversions)]);
        }
        ksort($days);

        return "date,spend,clicks,conversions\n".implode("\n", $days);
    }

    private function decimal(string $value): string
    {
        if (! preg_match('/^\d{1,9}(?:\.\d{1,6})?$/D', $value)) {
            throw new \UnexpectedValueException;
        }
        $hundredths = intdiv(CampaignSpendGuardrails::moneyToMicros($value) + 5000, 10000);
        if ($hundredths >= 100_000_000_000) {
            throw new \UnexpectedValueException;
        }

        return sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);
    }
}
