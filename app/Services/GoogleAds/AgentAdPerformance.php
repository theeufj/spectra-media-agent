<?php

namespace App\Services\GoogleAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;

/** One aggregate read through the platform MCC. No campaign data or write operations. */
class AgentAdPerformance extends BaseGoogleAdsService
{
    private const QUERY = 'SELECT customer.id, customer.manager, customer.time_zone, customer.currency_code, '
        .'segments.date, metrics.cost_micros, metrics.clicks, metrics.conversions '
        .'FROM customer WHERE segments.date DURING LAST_14_DAYS ORDER BY segments.date ASC';

    public function export(AgentToolGrant $grant): string
    {
        try {
            $this->ensureClient();
            $business = $this->requireCurrent($grant);
            $requestedAt = CarbonImmutable::now();
            $rows = $this->searchQuery($grant->resource_id, self::QUERY)->iterateAllElements();
            $csv = $this->format($rows, $business, $requestedAt);
            // Discard a result if the account or the owner's consent changed during the read.
            $this->requireCurrent($grant);

            return $csv;
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Provider errors can carry account identifiers and request details.
            throw new WorkUnavailable('google_ads_unavailable', 'Google Ads could not return a complete report. Check account access and try again.');
        }
    }

    private function requireCurrent(AgentToolGrant $grant): Customer
    {
        $business = Customer::find($this->customer?->id);
        $manager = (string) $this->client->getLoginCustomerId();
        if (config('agent_work.enabled') && $business && $grant->customer_id === $business->id && $grant->tool === 'google_ads'
            && $grant->exists && ! $grant->isDirty() && ! $business->google_ads_customer_is_manager
            && $grant->resource_id === AgentTools::managedAccount($business)
            && (int) $manager > 0 && (int) $manager !== (int) $grant->resource_id
            && (! $business->google_ads_manager_customer_id || str_replace('-', '', $business->google_ads_manager_customer_id) === $manager)) {
            $tools = app(AgentTools::class);
            foreach ($business->agentHires()->whereKey($grant->hire_ids)->where('status', 'active')->get() as $hire) {
                // forHire rechecks the stored grant, eligible roles and verified workspace owner.
                if (($tools->forHire($hire, $business)['google_ads'] ?? null)?->is($grant)) {
                    return $business;
                }
            }
        }

        throw new WorkUnavailable('google_ads_access', 'Google Ads access has changed. Review the selected managed account.');
    }

    /** @param  iterable<GoogleAdsRow>  $rows */
    private function format(iterable $rows, Customer $business, CarbonImmutable $requestedAt): string
    {
        $days = $allowed = [];
        $timezone = null;
        $currency = $business->currency_code ? $business->billingCurrency() : null;
        foreach ($rows as $row) {
            $account = $row->getCustomer();
            $date = $row->getSegments()?->getDate();
            $metrics = $row->getMetrics();
            if (! $account || (string) $account->getId() !== $business->cleanGoogleCustomerId() || $account->getManager()
                || ! $account->getTimeZone() || ! preg_match('/^[A-Z]{3}$/D', $account->getCurrencyCode())
                || ($currency && $currency !== $account->getCurrencyCode())
                || ($timezone && $timezone !== $account->getTimeZone())
                || ! $metrics?->hasCostMicros() || ! $metrics->hasClicks() || ! $metrics->hasConversions()) {
                throw new WorkUnavailable('google_ads_data', 'Google Ads returned inconsistent account details or incomplete metrics.');
            }

            // LAST_14_DAYS excludes today in the ad account's local time.
            if (! $allowed) {
                $timezone = $account->getTimeZone();
                $currency = $account->getCurrencyCode();
                $today = $requestedAt->setTimezone($timezone)->startOfDay();
                for ($offset = 1; $offset <= 14; $offset++) {
                    $allowed[$today->subDays($offset)->toDateString()] = true;
                }
            }
            if (! isset($allowed[$date]) || isset($days[$date])) {
                throw new WorkUnavailable('google_ads_dates', 'Google Ads returned an unexpected reporting date.');
            }

            $micros = (int) $metrics->getCostMicros();
            $clicks = (int) $metrics->getClicks();
            $conversions = $metrics->getConversions();
            // PerformanceWindow accepts at most nine whole digits and two decimal places.
            if ($micros < 0 || $micros >= 999_999_999_995_000 || $clicks < 0 || $clicks > 999_999_999
                || ! is_finite($conversions) || $conversions < 0 || $conversions >= 999_999_999.995) {
                throw new WorkUnavailable('google_ads_data', 'Google Ads returned daily figures outside the supported range.');
            }

            $cents = intdiv($micros + 5000, 10000);
            $days[$date] = sprintf('%s,%d.%02d,%d,%.2F', $date, intdiv($cents, 100), $cents % 100, $clicks, $conversions);
        }
        if (! $days) {
            throw new WorkUnavailable('google_ads_empty', 'Google Ads returned no recorded activity for the last 14 completed days.');
        }

        // Preserve gaps so PerformanceWindow can flag an incomplete week.
        ksort($days);

        return "date,spend,clicks,conversions\n".implode("\n", $days);
    }
}
