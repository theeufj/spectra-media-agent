<?php

namespace App\Services\GoogleAds;

use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Google\Ads\GoogleAds\V26\Services\GoogleAdsRow;

/** Identical reporting dates, validation and cent rounding for both ways to read an advertiser. */
final class DailyAccountReport
{
    public const QUERY = 'SELECT '.self::FIELDS;

    public const DIRECT_QUERY = 'SELECT customer.status, customer.test_account, '.self::FIELDS;

    private const FIELDS = 'customer.id, customer.manager, customer.time_zone, customer.currency_code, '
        .'segments.date, metrics.cost_micros, metrics.clicks, metrics.conversions '
        .'FROM customer WHERE segments.date DURING LAST_14_DAYS ORDER BY segments.date ASC';

    /** @param  iterable<GoogleAdsRow>  $rows */
    public static function format(iterable $rows, Customer $business, string $customerId, CarbonImmutable $requestedAt): string
    {
        $days = $allowed = [];
        $timezone = null;
        $currency = $business->currency_code ? $business->billingCurrency() : null;
        foreach ($rows as $row) {
            $account = $row->getCustomer();
            $date = $row->getSegments()?->getDate();
            $metrics = $row->getMetrics();
            if (! $account || (string) $account->getId() !== $customerId || $account->getManager()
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
