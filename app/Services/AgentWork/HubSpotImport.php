<?php

namespace App\Services\AgentWork;

use App\Models\AgentSource;
use App\Models\CrmIntegration;
use App\Models\Customer;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\Crm\CrmConnectorFactory;
use App\Services\Crm\HubSpotConnector;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Read won deals independently of advertising, click attribution and upload jobs. */
final class HubSpotImport
{
    public function __construct(
        private readonly AgentCatalogue $catalogue,
        private readonly SourceLedger $ledger,
    ) {}

    /** @return array{changed:int,unchanged:int} */
    public function sync(AgentSource $source, string $from, string $to, bool $confirmRemovals = false): array
    {
        $business = Customer::where('is_sandbox', false)->find($source->customer_id);
        if (! $business || ! $this->catalogue->enabledFor($business->id)) {
            throw ValidationException::withMessages(['business' => 'Choose a business with agent work enabled.']);
        }
        $zone = $business->timezone ?: 'UTC';
        Validator::make(compact('from', 'to'), [
            'from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before:'.now($zone)->toDateString()],
        ])->validate();
        $start = CarbonImmutable::parse($from, $zone);
        $until = CarbonImmutable::parse($to, $zone)->addDay();
        if ($until > $start->addDays(31)) {
            throw ValidationException::withMessages(['to' => 'Choose at most 31 closed business days.']);
        }

        $crm = CrmIntegration::forCustomer($business)->where('provider', 'hubspot')->first();
        if (! $crm?->isConnected() || ! is_string($crm->credentials['access_token'] ?? null) || blank($crm->credentials['access_token'])) {
            throw ValidationException::withMessages(['crm' => 'An active HubSpot integration is required for this business.']);
        }
        $binding = 'hubspot:'.$crm->id;
        $schedule = $source->getRawOriginal('next_import_at');
        $source = AgentSource::forCustomer($business)->where('kind', 'provider')->whereNull('revoked_at')->find($source->id);
        if (! $source || $source->getRawOriginal('next_import_at') !== $schedule
            || ($source->native_binding !== $binding && ($source->native_binding !== null || $source->days()->exists()))) {
            throw ValidationException::withMessages(['source' => 'Choose an unused provider or the source bound to this HubSpot integration.']);
        }

        // Network calls stay outside database locks. If another import wins the
        // race, discard this response rather than overwriting fresher results.
        $version = $source->days()->whereBetween('day', [$from, $to])->max('id');
        $connector = CrmConnectorFactory::make($crm);
        if (! $connector instanceof HubSpotConnector) {
            throw ValidationException::withMessages(['crm' => 'Choose a HubSpot integration.']);
        }
        try {
            $deals = $connector->wonDeals($start, $until);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['crm' => 'Could not reach HubSpot. Retry after checking the connection.']);
        } catch (\UnexpectedValueException $error) {
            throw ValidationException::withMessages(['crm' => $error->getMessage()]);
        }

        $days = [];
        foreach (CarbonPeriodImmutable::create($from, $to) as $date) {
            $days[$date->toDateString()] = [];
        }
        foreach ($deals as $deal) {
            $props = $deal->properties ?? null;
            $amount = $props->amount ?? null;
            $closed = $props->closedate ?? null;
            if (($props->dealstage ?? null) !== 'closedwon' || ($props->deal_currency_code ?? null) !== $source->currency
                || ! is_string($amount) || ! preg_match('/^\d{1,9}(?:\.\d{1,2}0{0,4})?$/D', $amount)
                || ! is_string($closed) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?Z$/D', $closed, $parts)
                || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw ValidationException::withMessages(['crm' => 'Check each deal’s won stage, closing time, source currency and exact amount in cents.']);
            }
            $day = CarbonImmutable::parse($closed)->setTimezone($zone)->toDateString();
            if (! isset($days[$day])) {
                throw ValidationException::withMessages(['crm' => 'HubSpot returned a deal outside the requested dates.']);
            }
            $days[$day][] = [
                'reference' => $deal->id, 'status' => 'confirmed', 'amount_cents' => PerformanceWindow::cents($amount),
            ];
        }

        return DB::transaction(function () use ($business, $source, $crm, $from, $to, $version, $days, $binding, $confirmRemovals) {
            $current = AgentSource::forCustomer($business)->whereNull('revoked_at')->lockForUpdate()->find($source->id);
            $access = CrmIntegration::forCustomer($business)->where('provider', 'hubspot')->lockForUpdate()->find($crm->id);
            if (! $current || ! $access?->isConnected() || $access->getRawOriginal('credentials') !== $crm->getRawOriginal('credentials')
                || $current->getRawOriginal('next_import_at') !== $source->getRawOriginal('next_import_at')
                || $current->days()->whereBetween('day', [$from, $to])->max('id') !== $version
                || $business->fresh()?->timezone !== $business->timezone) {
                throw ValidationException::withMessages(['crm' => 'Source, access or business settings changed during import. Run it again.']);
            }
            $changed = 0;
            foreach ($days as $day => $rows) {
                // Losing visibility of a deal and actually losing a sale are
                // indistinguishable in a search. Staff must check this case.
                if (! $confirmRemovals) {
                    $last = $current->days()->where('day', $day)->latest('revision')->first();
                    if ($last && array_diff(array_column($last->rows, 'reference'), array_column($rows, 'reference'))) {
                        throw ValidationException::withMessages(['crm' => "A previous deal was missing on {$day}. Confirm the change and CRM access before using --confirm-removals."]);
                    }
                }
                if ($this->ledger->sync($current, $day, $rows, $binding)->wasRecentlyCreated) {
                    $changed++;
                }
            }

            return ['changed' => $changed, 'unchanged' => count($days) - $changed];
        });
    }
}
