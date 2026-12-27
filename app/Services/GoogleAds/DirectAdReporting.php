<?php

namespace App\Services\GoogleAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Only the owner's bearer token and fixed read queries. Never build an MCC client here. */
final class DirectAdReporting
{
    private const ACCOUNT_QUERY = 'SELECT customer.id, customer.descriptive_name, customer.manager, '
        .'customer.test_account, customer.status FROM customer LIMIT 1';

    private const CAMPAIGN_QUERY = 'SELECT customer.id, customer.status, customer.test_account, customer.manager, '
        .'customer.time_zone, customer.currency_code, campaign.id, campaign.status, '
        .'metrics.cost_micros, metrics.clicks, metrics.conversions FROM campaign '
        ."WHERE campaign.status IN ('ENABLED', 'PAUSED') AND segments.date DURING LAST_7_DAYS "
        .'ORDER BY metrics.cost_micros DESC, campaign.id ASC LIMIT 5';

    /** @return list<array{id: string, name: string}> */
    public function discover(#[\SensitiveParameter] string $accessToken): array
    {
        try {
            $client = $this->client(Http::acceptJson(), $accessToken);
            $list = $client->get('customers:listAccessibleCustomers');
            $this->checkProjectAccess($list);
            $names = $list->json('resourceNames', []);
            if (! $list->ok() || ! is_array($names) || ! array_is_list($names)) {
                throw new \UnexpectedValueException;
            }
            $accounts = [];
            foreach ($names as $resource) {
                if (is_string($resource) && preg_match('~^customers/([0-9]{10})$~D', $resource, $match)) {
                    $accounts[$resource] = $match[1];
                }
            }
            if (! $accounts) {
                return [];
            }
            // Look up only the accounts linked directly to this sign-in. Never walk a manager tree.
            $responses = Http::pool(function (Pool $pool) use ($accounts, $accessToken) {
                foreach (array_keys($accounts) as $resource) {
                    $this->client($pool->as($resource), $accessToken)
                        ->post($resource.'/googleAds:search', ['query' => self::ACCOUNT_QUERY]);
                }
            }, concurrency: 5);

            $choices = [];
            foreach ($accounts as $resource => $id) {
                $response = $responses[$resource] ?? null;
                if (! $response instanceof Response) {
                    throw new \UnexpectedValueException;
                }
                $this->checkProjectAccess($response);
                // Disabled or inaccessible accounts may still appear in Google's list.
                if (in_array($response->status(), [403, 404], true)) {
                    continue;
                }
                $rows = $this->results($response);
                $customer = $rows[0]['customer'] ?? null;
                if (count($rows) !== 1 || ! $this->advertiser($customer, $id)) {
                    continue;
                }
                $name = is_string($customer['descriptiveName'] ?? null) ? Str::squish($customer['descriptiveName']) : '';
                $choices[] = ['id' => $id, 'name' => Str::limit($name ?: 'Google Ads', 150).' · '.$id];
            }

            return $choices;
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            throw new WorkUnavailable('google_ads_unavailable', 'Google Ads could not list your advertising accounts. Please try again.');
        }
    }

    public function export(Customer $business, AgentToolGrant $grant, #[\SensitiveParameter] string $accessToken): string
    {
        try {
            $id = $this->account($business, $grant);
            $requestedAt = CarbonImmutable::now();
            $response = $this->client(Http::acceptJson(), $accessToken)
                ->post('customers/'.$id.'/googleAds:search', ['query' => DailyAccountReport::DIRECT_QUERY]);
            $this->checkProjectAccess($response);
            $rows = [];
            foreach ($this->results($response) as $result) {
                if (! $this->advertiser($result['customer'] ?? null, $id)) {
                    throw new WorkUnavailable('google_ads_access', 'Review the selected Google Ads account.');
                }
                // Protobuf can coerce a JSON null to zero. Validate the wire types first.
                $metrics = $result['metrics'] ?? [];
                $conversions = $metrics['conversions'] ?? null;
                if (! $this->unsignedInteger($metrics['costMicros'] ?? null) || ! $this->unsignedInteger($metrics['clicks'] ?? null)
                    || (! is_int($conversions) && ! is_float($conversions))) {
                    throw new WorkUnavailable('google_ads_data', 'Google Ads returned incomplete metrics.');
                }
                // Convert the REST representation into the same typed rows as the existing SDK reader.
                $row = new GoogleAdsRow;
                $row->mergeFromJsonString(json_encode($result, JSON_THROW_ON_ERROR));
                $rows[] = $row;
            }

            return DailyAccountReport::format($rows, $business, $id, $requestedAt);
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Never expose request headers, account identifiers or provider responses to a report.
            throw new WorkUnavailable('google_ads_unavailable', 'Google Ads could not return a complete report. Check account access and try again.');
        }
    }

    private function account(Customer $business, AgentToolGrant $grant): string
    {
        $id = $grant->resource_id;
        if ($grant->tool !== 'google_ads' || ! $business->id || $business->id !== $grant->customer_id
            || ($grant->credentials['direct'] ?? null) !== true || ! preg_match('/^[0-9]{10}$/D', $id)) {
            throw new WorkUnavailable('google_ads_access', 'Review the selected Google Ads account.');
        }

        return $id;
    }

    /** Return only validated, anonymous findings. No names, resource paths or campaign IDs leave this reader. */
    public function campaignReview(Customer $business, AgentToolGrant $grant, #[\SensitiveParameter] string $accessToken): array
    {
        try {
            $id = $this->account($business, $grant);
            if (blank($grant->credentials['campaign_review_for'] ?? null)) {
                throw new \UnexpectedValueException;
            }
            $requestedAt = CarbonImmutable::now();
            $response = $this->client(Http::acceptJson(), $accessToken)
                ->post('customers/'.$id.'/googleAds:search', ['query' => self::CAMPAIGN_QUERY]);
            $rows = $this->results($response);
            if (count($rows) > 5) {
                throw new \UnexpectedValueException;
            }
            $seen = $findings = [];
            $timezone = null;
            $currency = $business->currency_code ? $business->billingCurrency() : null;
            $previous = PHP_INT_MAX;
            foreach ($rows as $row) {
                $account = $row['customer'] ?? [];
                $campaign = $row['campaign'] ?? [];
                $metrics = $row['metrics'] ?? [];
                $campaignId = $campaign['id'] ?? null;
                $code = $account['currencyCode'] ?? null;
                $zone = $account['timeZone'] ?? null;
                $cost = $metrics['costMicros'] ?? null;
                $clicks = $metrics['clicks'] ?? null;
                $conversions = $metrics['conversions'] ?? null;
                if (! $this->advertiser($account, $id) || ! is_string($campaignId) || ! preg_match('/^[1-9][0-9]{0,18}$/D', $campaignId)
                    || isset($seen[$campaignId]) || ! in_array($campaign['status'] ?? null, ['ENABLED', 'PAUSED'], true)
                    || ! is_string($code) || ! preg_match('/^[A-Z]{3}$/D', $code) || ($currency && $currency !== $code)
                    || ! in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) || ($timezone && $timezone !== $zone)
                    || ! $this->unsignedInteger($cost) || $cost >= 999_999_999_995_000 || $cost > $previous
                    || ! $this->unsignedInteger($clicks) || $clicks > 999_999_999
                    || (! is_int($conversions) && ! is_float($conversions)) || ! is_finite($conversions) || $conversions < 0 || $conversions >= 999_999_999.995) {
                    throw new \UnexpectedValueException;
                }
                $timezone = $zone;
                $currency = $code;
                $seen[$campaignId] = true;
                $previous = (int) $cost;
                $today = $requestedAt->setTimezone($zone)->startOfDay();
                if (! $today->isToday()) {
                    throw new \UnexpectedValueException;
                }
                $period = $today->subWeek()->toDateString().' to '.$today->subDay()->toDateString().' ('.$zone.')';
                $findings[] = CampaignReview::finding(count($seen), $period, $code, $campaign['status'] === 'PAUSED',
                    (int) $cost, (int) $clicks, $conversions);
            }

            return $findings ?: [['severity' => 'info', 'title' => 'Google Ads campaign review',
                'detail' => 'No enabled or paused campaign rows were returned for the last seven completed days.',
                'recommendation' => 'Check campaign filters and dates in Google Ads before making changes.']];
        } catch (\Throwable) {
            throw new WorkUnavailable('google_campaigns_data', 'Google Ads campaign results could not be verified.');
        }
    }

    private function client(PendingRequest $request, #[\SensitiveParameter] string $accessToken): PendingRequest
    {
        $version = strtolower((string) config('services.google.ads_api_version'));
        if (! preg_match('/^v[0-9]+$/D', $version) || ! preg_match('/^[!-~]+$/D', $accessToken)) {
            throw new WorkUnavailable('google_ads_access', 'SiteToSpend needs to check its Google Ads connection.');
        }

        return $request->baseUrl('https://googleads.googleapis.com/'.$version)
            ->withToken($accessToken)
            ->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    private function checkProjectAccess(Response $response): void
    {
        if ($response->status() !== 403) {
            return;
        }
        // Access to production advertisers is a project setting. Changing the owner's login won't fix it.
        $codes = data_get($response->json(), 'error.details.*.errors.*.errorCode.authorizationError', []);
        if (in_array('CLOUD_PROJECT_NOT_APPROVED_FOR_PRODUCTION', $codes, true)) {
            throw new WorkUnavailable('google_ads_project', 'SiteToSpend needs Google Ads production approval before it can read this account.');
        }
    }

    private function advertiser(mixed $customer, string $id): bool
    {
        return is_array($customer) && ($customer['id'] ?? null) === $id
            && ($customer['manager'] ?? null) === false && ($customer['testAccount'] ?? null) === false
            && ($customer['status'] ?? null) === 'ENABLED';
    }

    private function unsignedInteger(mixed $value): bool
    {
        return is_int($value) ? $value >= 0 : is_string($value) && ctype_digit($value);
    }

    private function results(Response $response): array
    {
        // An empty search can omit results. Keep JSON objects distinct from arrays
        // so a malformed or incomplete response cannot become a no-activity report.
        $data = $response->object();
        if (! $response->ok() || ! is_object($data) || property_exists($data, 'error') || property_exists($data, 'nextPageToken')) {
            throw new \UnexpectedValueException;
        }
        if (! property_exists($data, 'results')) {
            if (! is_string($data->fieldMask ?? null) || blank($data->fieldMask)) {
                throw new \UnexpectedValueException;
            }

            return [];
        }
        if (! is_array($data->results) || count($data->results) > 14) {
            throw new \UnexpectedValueException;
        }

        return $response->json('results');
    }
}
