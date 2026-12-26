<?php

namespace App\Services\MicrosoftAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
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
final class AccountPerformanceReport
{
    // The old Conversions column is deprecated and now reports zero.
    private const COLUMNS = ['TimePeriod', 'CustomerId', 'AccountId', 'CurrencyCode', 'Spend', 'Clicks', 'ConversionsQualified'];

    /** @param  \Closure(): Customer  $currentBusiness */
    public function export(
        AgentToolGrant $grant,
        #[\SensitiveParameter] string $accessToken,
        #[\SensitiveParameter] string $developerToken,
        \Closure $currentBusiness,
        ?string $managerId = null,
        bool $sandbox = false,
    ): string {
        try {
            $business = $currentBusiness();
            [$customerId, $accountId] = explode(':', $grant->resource_id);
            $host = $sandbox ? 'reporting.api.sandbox.bingads.microsoft.com' : 'reporting.api.bingads.microsoft.com';
            $client = Http::baseUrl("https://{$host}/Reporting/v13/GenerateReport")->acceptJson()
                ->withToken($accessToken)->withHeaders([
                    'DeveloperToken' => $developerToken,
                    'CustomerId' => $managerId ?? $customerId,
                    'CustomerAccountId' => $accountId,
                ])->withoutRedirecting()->connectTimeout(2)->timeout(5);
            $setup = $managerId === null && ($grant->credentials['direct'] ?? false) === true
                && in_array($grant->credentials['setup_status'] ?? null, ['Draft', 'Pending'], true)
                && DirectAdReporting::allowsSetupReports($business);
            $request = static function (string $operation, array $body) use ($currentBusiness, $client, $setup): array {
                $currentBusiness();
                $response = $client->post($operation, $body);
                if (! $response->ok()) {
                    if ($setup && $operation === 'Submit' && $response->status() === 400) {
                        $errors = $response->json('OperationErrors');
                        if (is_array($errors) && count($errors) === 1 && in_array($errors[0]['Code'] ?? null, [2004, '2004'], true)
                            && ($response->json('BatchErrors') ?? []) === [] && ($response->json('Errors') ?? []) === []) {
                            throw new WorkUnavailable('microsoft_ads_incomplete', 'Microsoft Advertising is still processing the requested dates. Try again later.');
                        }
                    }
                    throw new \RuntimeException;
                }

                return $response->json();
            };

            // Microsoft returns UTC days and conversions can take three hours to settle.
            // Exclude the in-progress day for both UTC reporting and the business.
            $cutoff = CarbonImmutable::now('UTC')->subHours(3)->startOfDay();
            $localDate = CarbonImmutable::today($business->timezone ?: 'UTC')->toDateString();
            $today = CarbonImmutable::parse(min($cutoff->toDateString(), $localDate), 'UTC');
            // Never reuse a pending report between a direct sign-in and the platform manager.
            $source = $managerId === null ? 'direct' : 'managed';
            $key = "agent-ms-report:{$source}:{$grant->customer_id}:{$grant->id}:{$grant->resource_id}:".$today->toDateString();
            try {
                $url = $this->reportUrl($request, $key, $accountId, $today);
            } catch (WorkUnavailable $e) {
                if (! $setup || $e->issueCode !== 'microsoft_ads_incomplete') {
                    throw $e;
                }
                // Retry once with the previous 14-day window. Never accept partial data
                // or poll the original request ID for a different set of dates.
                $today = $today->subDay();
                $omitted = $today->toDateString();
                $url = $this->reportUrl($request, $key.':previous', $accountId, $today);
            }
            $currentBusiness();
            if ($url === null) {
                if (isset($omitted)) {
                    $from = $today->subDays(14)->toDateString();
                    $to = $today->subDay()->toDateString();
                    throw new WorkUnavailable('microsoft_ads_empty_prior', "Microsoft Advertising returned no recorded activity from {$from} to {$to} UTC. Microsoft is still processing {$omitted}.");
                }
                throw new WorkUnavailable('microsoft_ads_empty', 'Microsoft Advertising returned no recorded activity for the last 14 completed days.');
            }
            $csv = $this->download($url);
            $business = $currentBusiness();

            return $this->format($csv, $business, $today, $customerId, $accountId);
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Provider errors and download exceptions may contain credentials.
            throw new WorkUnavailable('microsoft_ads_unavailable', 'Microsoft Advertising could not return a complete report. Check account access and retry.');
        }
    }

    private function reportUrl(\Closure $request, string $key, string $accountId, CarbonImmutable $today): ?string
    {
        // Share a short-lived request ID between retries. Limit total polling time.
        $id = Cache::get($key);
        if (! $id) {
            $date = static fn (CarbonImmutable $day) => ['Year' => $day->year, 'Month' => $day->month, 'Day' => $day->day];
            $result = $request('Submit', ['ReportRequest' => [
                'Type' => 'AccountPerformanceReportRequest', 'ReportName' => 'Daily performance',
                'Format' => 'Csv', 'FormatVersion' => '2.0', 'Aggregation' => 'Daily',
                'ReturnOnlyCompleteData' => true, 'ExcludeColumnHeaders' => false,
                'ExcludeReportHeader' => true, 'ExcludeReportFooter' => true,
                'Columns' => self::COLUMNS, 'Scope' => ['AccountIds' => [$accountId]],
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
            $result = $request('Poll', ['ReportRequestId' => $id]);
            $report = $result['ReportRequestStatus'] ?? [];
            if (($report['Status'] ?? null) === 'Pending') {
                continue;
            }
            Cache::forget($key);
            if (($report['Status'] ?? null) !== 'Success') {
                throw new \UnexpectedValueException;
            }
            $url = $report['ReportDownloadUrl'] ?? null;
            if ($url === null || $url === '') {
                return null;
            }

            if (! is_string($url)) {
                throw new \UnexpectedValueException;
            }

            return $url;
        }

        throw new WorkUnavailable('microsoft_ads_pending', 'Microsoft Advertising is still preparing the report. Retry in a few minutes.');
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

    private function format(string $csv, Customer $business, CarbonImmutable $today, string $customerId, string $accountId): string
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
            if (! $day || isset($days[$day]) || $customer !== $customerId
                || $account !== $accountId || ! preg_match('/^[A-Z]{3}$/D', $code)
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
