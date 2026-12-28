<?php

namespace App\Services\AgentWork;

use App\Models\AgentSource;
use App\Models\Customer;
use App\Services\Reporting\CrossPlatformAnalyticsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class PerformanceImport
{
    public function __construct(
        private readonly AgentCatalogue $catalogue,
        private readonly CrossPlatformAnalyticsService $analytics,
        private readonly SourceLedger $ledger,
    ) {}

    /** @param  list<string>  $campaigns  SiteToSpend campaign UUIDs */
    public static function binding(string $platform, array $campaigns): string
    {
        $campaigns = array_map('strtolower', $campaigns);
        sort($campaigns);

        return 'performance:'.$platform.':'.hash('sha256', implode(',', $campaigns));
    }

    /**
     * @param  list<string>  $campaigns  SiteToSpend campaign UUIDs
     * @return array{changed:int, unchanged:int, missing:list<string>}
     */
    public function sync(AgentSource $source, string $platform, array $campaigns, string $from, string $to): array
    {
        Validator::make(compact('campaigns', 'from', 'to'), [
            'campaigns' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'campaigns.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        $customer = Customer::where('is_sandbox', false)->find($source->customer_id);
        if (! $customer || ! $this->catalogue->enabledFor($customer->id)) {
            throw ValidationException::withMessages(['business' => 'Choose a business with agent work enabled.']);
        }
        if ($to >= now($customer->timezone ?: 'UTC')->toDateString() || $to > CarbonImmutable::parse($from)->addDays(365)->toDateString()) {
            throw ValidationException::withMessages(['to' => 'Choose up to 366 closed days in the business time zone.']);
        }

        // Serialize the read as well as the write so concurrent runs cannot replay older figures.
        return DB::transaction(function () use ($customer, $source, $platform, $campaigns, $from, $to) {
            // Serialise the first binding across sources. A manual import can
            // overlap an already scheduled campaign just as easily as another schedule.
            if (! $source->native_binding) {
                Customer::lockForUpdate()->findOrFail($customer->id);
            }
            $current = AgentSource::forCustomer($customer)->where('kind', 'performance')
                ->whereNull('revoked_at')->lockForUpdate()->find($source->id);
            if (! $current || $current->currency !== $customer->billingCurrency()) {
                throw ValidationException::withMessages(['source' => 'Choose an active performance source for this business in its ad account currency.']);
            }
            $binding = self::binding($platform, $campaigns);
            $days = $this->analytics->completePlatformDays($customer, $platform, $campaigns, $from, $to);
            if ($days && ! $current->native_binding) {
                $normalised = array_map('strtolower', $campaigns);
                sort($normalised);
                $others = AgentSource::forCustomer($customer)->whereNull('revoked_at')->whereNotNull('import_settings')
                    ->where('kind', 'performance')->where('id', '!=', $current->id)->get();
                foreach ($others as $other) {
                    if ($platform === 'facebook' && str_starts_with($other->native_binding ?? '', 'meta_ads:')) {
                        throw ValidationException::withMessages(['campaign' => 'An active Meta Ads source already covers this account.']);
                    }
                    if ($other->import_settings['platform'] === $platform
                        && array_intersect($normalised, $other->import_settings['campaigns'])) {
                        throw ValidationException::withMessages(['campaign' => 'A source already covers one of these campaigns on this platform.']);
                    }
                }
                $current->import_settings = ['platform' => $platform, 'campaigns' => $normalised];
                $current->save();
            }
            $changed = 0;
            $missing = [];
            foreach (CarbonPeriodImmutable::create($from, $to) as $date) {
                $day = $date->toDateString();
                if (! isset($days[$day])) {
                    $missing[] = $day;
                } elseif ($this->ledger->sync($current, $day, [$days[$day]], $binding)->wasRecentlyCreated) {
                    $changed++;
                }
            }

            return ['changed' => $changed, 'unchanged' => count($days) - $changed, 'missing' => $missing];
        });
    }
}
