<?php

namespace App\Services\AgentWork\Analysis;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Rules\SafePublicUrl;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\Reporting\CrossPlatformAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * An export is authoritative when supplied. Never blend it with local campaign
 * snapshots or fill missing days with zero. Spend remains in integer cents.
 *
 * @phpstan-type Daily array{spend:int, clicks:int, conversions:float}
 */
final readonly class PerformanceWindow
{
    private const AMOUNT = '/^\d{1,9}(?:\.\d{1,2})?$/D';

    /**
     * @param  array<string,Daily>  $days
     * @param  array<string,Daily>  $prior
     */
    private function __construct(
        public array $days,
        public array $prior,
        public string $period,
        public string $source,
        public array $warnings,
    ) {}

    public static function settings(array $input, bool $budget = false): array
    {
        $rules = [
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new SafePublicUrl],
            'performance_csv' => ['nullable', 'string', 'max:50000'],
        ];
        if ($budget) {
            $rules['daily_budget'] = ['bail', 'required', 'numeric', 'gt:0', 'regex:'.self::AMOUNT];
        }

        $settings = Validator::make($input, $rules, [
            'daily_budget.regex' => 'Enter a positive amount with up to nine digits and two decimal places.',
        ])->validate();

        if (filled($settings['performance_csv'] ?? null)) {
            self::parse($settings['performance_csv']);
        } else {
            unset($settings['performance_csv']);
        }

        return $settings;
    }

    public static function forHire(AgentHire $hire): self
    {
        $today = CarbonImmutable::today($hire->timezone ?: 'UTC');
        $csv = $hire->settings['performance_csv'] ?? null;

        if ($csv) {
            $all = self::parse($csv);
            $end = CarbonImmutable::parse(array_key_last($all), $today->timezone);
            if ($end->isAfter($today)) {
                throw new WorkUnavailable('future_performance', 'Remove dates after today in the business time zone and run again.');
            }
            $source = match ($hire->settings['performance_source'] ?? null) {
                'google_ads' => 'Imported from Google Ads in the account currency.',
                'microsoft_ads' => 'Imported from Microsoft Advertising in the account currency. Reporting days use UTC.',
                default => 'Saved CSV, in the supplied currency.',
            };
        } else {
            $end = $today->subDay();
            $customer = Customer::findOrFail($hire->customer_id);
            $source = 'Saved campaign snapshots in '.$customer->billingCurrency().'. Only recorded platforms are included.';
            $all = [];
            // Use the existing read-only four-platform rollup. Include a day
            // of margin because the service uses the application time zone.
            foreach (app(CrossPlatformAnalyticsService::class)->getDailyTimeSeries($customer, 15) as $row) {
                $total = $row['total'];
                $all[substr($row['date'], 0, 10)] = [
                    'spend' => (int) round($total['cost'] * 100),
                    'clicks' => (int) $total['clicks'],
                    'conversions' => (float) $total['conversions'],
                ];
            }
        }

        $days = $prior = $warnings = [];
        for ($i = 13; $i >= 0; $i--) {
            $date = $end->subDays($i)->toDateString();
            if (isset($all[$date])) {
                if ($i >= 7) {
                    $prior[$date] = $all[$date];
                } else {
                    $days[$date] = $all[$date];
                }
            }
        }
        if (! $days) {
            throw new WorkUnavailable('no_performance', 'No campaign snapshots were found in the last seven completed days. Add a daily performance CSV and run again.');
        }

        if (count($days) < 7) {
            $warnings[] = [
                'severity' => 'warning',
                'title' => 'Incomplete week',
                'detail' => count($days).' of 7 days have data. Totals cover supplied days only.',
                'recommendation' => 'Check the export period and include zero rows for confirmed days without delivery.',
            ];
        }
        if ($end->isSameDay($today)) {
            $warnings[] = [
                'severity' => 'warning',
                'title' => 'Today is still in progress',
                'detail' => 'The latest row may only cover part of today in the business time zone.',
                'recommendation' => 'Refresh after the day closes before making budget decisions.',
            ];
        } elseif (array_key_last($days) < $today->subDay()->toDateString()) {
            $warnings[] = [
                'severity' => 'warning',
                'title' => 'Latest figures are historical',
                'detail' => 'The last recorded day is '.array_key_last($days).'.',
                'recommendation' => 'Refresh the data before acting on these findings.',
            ];
        }

        return new self($days, $prior, $end->subDays(6)->toDateString().' to '.$end->toDateString(), $source, $warnings);
    }

    /** @return list<string> */
    public static function dates(#[\SensitiveParameter] string $csv): array
    {
        return array_keys(self::parse($csv));
    }

    /** @return array<string,Daily> */
    private static function parse(string $csv): array
    {
        $daily = [];
        $rows = ExportRows::read('performance_csv', $csv, ['date', 'spend', 'clicks', 'conversions'], 366);
        foreach ($rows as $line => [$date, $spend, $clicks, $conversions]) {
            if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) || isset($daily[$date])) {
                throw ValidationException::withMessages(['performance_csv' => "Use one row per date in YYYY-MM-DD format. Check line {$line}."]);
            }

            if (! preg_match(self::AMOUNT, $spend) || ! preg_match('/^\d{1,9}$/D', $clicks) || ! preg_match(self::AMOUNT, $conversions)) {
                throw ValidationException::withMessages(['performance_csv' => "Check line {$line}. Enter non-negative totals up to nine digits, whole clicks and at most two decimals for spend and conversions."]);
            }
            $daily[$date] = [
                'spend' => self::cents($spend),
                'clicks' => (int) $clicks,
                'conversions' => (float) $conversions,
            ];
        }
        ksort($daily);

        return $daily;
    }

    public static function cents(string $amount): int
    {
        return intdiv(CampaignSpendGuardrails::moneyToMicros($amount), 10000);
    }

    public static function money(int $cents): string
    {
        // A month of sales can exceed the number of cents a float can represent exactly.
        return ($cents < 0 ? '-' : '').number_format(abs(intdiv($cents, 100))).sprintf('.%02d', abs($cents % 100));
    }

    public static function costPerConversion(array $days): string
    {
        return self::averageCost(array_sum(array_column($days, 'spend')), array_sum(array_column($days, 'conversions')));
    }

    public static function averageCost(int $spendCents, float $conversions, ?string $currency = null): string
    {
        if ($conversions <= 0 || $spendCents / $conversions >= PHP_INT_MAX) {
            return 'Unavailable';
        }

        return ($currency ? $currency.' ' : '').self::money((int) round($spendCents / $conversions));
    }
}
