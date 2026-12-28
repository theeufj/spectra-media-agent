<?php

namespace App\Services\AgentWork;

use App\Models\AgentSource;
use App\Models\Customer;
use App\Services\FacebookAds\AgentAdPerformance;
use App\Services\FacebookAds\FacebookCampaignMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One explicitly verified account per workspace. The reader never uses the organic publishing grant. */
final readonly class MetaAdsImport
{
    public function __construct(private AgentCatalogue $catalogue, private SourceLedger $ledger, private NativeImports $imports) {}

    public function current(Customer $business, AgentSource $source): bool
    {
        $goal = $source->import_settings['goal'] ?? null;
        $account = self::account($business);

        return $source->kind === 'performance' && $source->customer_id === $business->id && ! $source->revoked_at
            && $business->agent_invite_only && ! $business->hasAdvertising() && ! $business->is_sandbox
            && $source->currency === $business->billingCurrency() && $business->facebook_bm_owned
            && $account !== null && is_string($goal) && FacebookCampaignMetrics::pixelEvent($goal) !== null
            && ($source->import_settings['platform'] ?? null) === 'meta_ads'
            && $source->native_binding === self::binding($business, $account, $goal)
            && AgentAdPerformance::configured() && $this->catalogue->enabledFor($business->id);
    }

    /** Only a full operator may call this after independently checking the workspace-to-account mapping. */
    public function connect(Customer $business, string $account, string $goal): void
    {
        $account = (string) preg_replace('/^act_/', '', $account);
        $this->requireMapping($business, $account);
        $source = $this->existing($business);
        if ($source && (! $this->current($business, $source) || $source->import_settings['goal'] !== $goal)) {
            throw ValidationException::withMessages(['meta' => 'A different Meta Ads source exists. Review the current binding before changing it.']);
        }
        $this->sync($business, $account, $goal, $source, false);
    }

    public function scheduled(AgentSource $source): void
    {
        $business = Customer::agentBusinesses()->findOrFail($source->customer_id);
        if (! $this->current($business, $source) || ! $source->next_import_at || $source->next_import_at->isFuture() || ! $this->imports->inUse($source)) {
            self::changed();
        }

        $this->sync($business, (string) self::account($business), $source->import_settings['goal'], $source, true);
    }

    private function sync(Customer $business, string $account, string $goal, ?AgentSource $source, bool $scheduled): void
    {
        $end = CarbonImmutable::today($business->timezone ?: 'UTC')->subDay();
        $binding = self::binding($business, $account, $goal);
        $version = $source?->days()->max('id');
        $days = (new AgentAdPerformance($business))->days($account, $goal, $end->subDays(27)->toDateString(), $end->toDateString());
        try {
            DB::transaction(function () use ($business, $account, $goal, $source, $scheduled, $binding, $version, $days) {
                $locked = Customer::agentBusinesses()->lockForUpdate()->findOrFail($business->id);
                $this->requireMapping($locked, $account);
                $current = $this->existing($locked, true);
                if ($current?->id !== $source?->id || $binding !== self::binding($locked, $account, $goal)
                    || ($current && (! $this->current($locked, $current) || $current->days()->max('id') !== $version
                        || $current->getRawOriginal('next_import_at') !== $source?->getRawOriginal('next_import_at')
                        || ($scheduled && ! $this->imports->inUse($current))))) {
                    self::changed();
                }

                if (! $current) {
                    if ($source || $scheduled) {
                        self::changed();
                    }
                    $locked->forceFill(['facebook_ads_account_id' => $account, 'facebook_bm_owned' => true])->saveQuietly();
                    $current = new AgentSource([
                        'name' => 'Meta Ads · '.ucfirst($goal).' · '.substr($account, -4),
                        'kind' => 'performance', 'currency' => $locked->billingCurrency(),
                    ]);
                    $current->customer_id = $locked->id;
                    $current->import_settings = ['platform' => 'meta_ads', 'goal' => $goal];
                    $current->save();
                }
                foreach ($days as $day => $rows) {
                    $this->ledger->sync($current, $day, $rows, $binding);
                }
                if (! $scheduled) {
                    $this->imports->enable($current, $current->import_settings);
                }
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['meta' => 'That account or source is already in use. Check the business mapping.']);
        }
    }

    private static function account(Customer $business): ?string
    {
        $id = preg_replace('/^act_/', '', (string) $business->facebook_ads_account_id);

        return is_string($id) && preg_match('/^[1-9]\d{0,24}$/D', $id) ? $id : null;
    }

    private function requireMapping(Customer $business, string $account): void
    {
        $this->catalogue->requireEnabled($business->id);
        abort_unless($business->agent_invite_only && ! $business->is_sandbox && ! $business->hasAdvertising(), 404);
        if (! preg_match('/^[1-9]\d{0,24}$/D', $account)
            || ! in_array($business->billingCurrency(), AgentSource::CURRENCIES, true)
            || (filled($business->facebook_ads_account_id) && self::account($business) !== $account)
            || Customer::whereKeyNot($business->id)->whereIn('facebook_ads_account_id', [$account, 'act_'.$account])->exists()) {
            throw ValidationException::withMessages(['meta' => 'Check the managed account assignment and business currency.']);
        }
        if (AgentSource::forCustomer($business)->whereNull('revoked_at')->where('native_binding', 'like', 'performance:facebook:%')->exists()) {
            throw ValidationException::withMessages(['meta' => 'Resolve the existing Facebook performance feed before adding the entire account.']);
        }
    }

    private static function binding(Customer $business, string $account, string $goal): string
    {
        return 'meta_ads:'.hash('sha256', implode('|', [config('services.facebook.business_manager_id'),
            $account, $goal, $business->billingCurrency(), $business->timezone ?: 'UTC']));
    }

    private function existing(Customer $business, bool $lock = false): ?AgentSource
    {
        return AgentSource::forCustomer($business)->whereNull('revoked_at')->where('native_binding', 'like', 'meta_ads:%')
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    private static function changed(): never
    {
        throw ValidationException::withMessages(['meta' => 'The Meta Ads connection changed. Refresh the source before importing.']);
    }
}
