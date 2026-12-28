<?php

namespace App\Services\AgentWork;

use App\Jobs\ImportAgentSource;
use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\Customer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Explicitly opt a tested native source into daily refresh. No credentials go into jobs. */
final readonly class NativeImports
{
    public function __construct(private AgentCatalogue $catalogue) {}

    public function enable(AgentSource $source, array $settings): void
    {
        DB::transaction(function () use ($source, $settings) {
            $customer = Customer::where('is_sandbox', false)->lockForUpdate()->findOrFail($source->customer_id);
            $this->catalogue->requireEnabled($customer->id);
            $current = AgentSource::forCustomer($customer)->whereNull('revoked_at')->lockForUpdate()->findOrFail($source->id);
            $binding = $current->native_binding;
            $performance = $current->kind === 'performance' && isset($settings['platform'], $settings['campaigns'])
                && $binding === PerformanceImport::binding($settings['platform'], $settings['campaigns']);
            $hubSpot = $current->kind === 'provider' && str_starts_with($binding ?? '', 'hubspot:') && $settings === [];
            $meta = ($settings['platform'] ?? null) === 'meta_ads' && $settings == $current->import_settings
                && app(MetaAdsImport::class)->current($customer, $current);
            if (! $performance && ! $hubSpot && ! $meta) {
                throw ValidationException::withMessages(['source' => 'Complete a native import for this source before scheduling it.']);
            }
            $current->import_settings = $settings;
            $current->import_issue = $current->import_failed_since = null;
            $current->next_import_at = $this->nextImport($customer);
            $current->save();
        });
    }

    private function nextImport(Customer $business): CarbonImmutable
    {
        $next = CarbonImmutable::today($business->timezone ?: 'UTC')->setHour(6);

        return ($next->isFuture() ? $next : $next->addDay())->utc();
    }

    public function dispatchDue(): void
    {
        AgentSource::whereNull('revoked_at')->whereNotNull('import_settings')->where('next_import_at', '<=', now())
            ->eachById(function (AgentSource $source) {
                try {
                    if ($this->inUse($source)) {
                        ImportAgentSource::dispatch($source->customer_id, $source->id);
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    public function inUse(AgentSource $source): bool
    {
        if (! $this->catalogue->enabledFor($source->customer_id)) {
            return false;
        }
        $hires = AgentHire::forCustomer($source->customer_id)->where('operator_managed', true)->where('status', 'active')
            ->where('recurrence', '!=', 'manual')->whereJsonContains('settings->source_ids', $source->uuid)
            ->whereHas('rules', fn ($query) => $query->where('mode', '!=', 'blocked'))->get();
        $customer = Customer::agentBusinesses()->find($source->customer_id);

        return $hires->contains(function (AgentHire $hire) use ($customer, $source) {
            // Legacy operator-bound imports have no owner grant. An invited assignment
            // must still have the exact live business feed permission at refresh time.
            if (! $hire->usesOwnerSetup() && ! str_starts_with($source->native_binding ?? '', 'meta_ads:')) {
                return true;
            }

            return $customer && isset($hire->settings['tool_ids']['business_feeds'])
                && app(AgentTools::class)->current($hire, $customer);
        });
    }

    public function run(int $businessId, int $sourceId): void
    {
        $source = AgentSource::forCustomer($businessId)->whereNull('revoked_at')->whereNotNull('import_settings')
            ->where('next_import_at', '<=', now())->find($sourceId);
        if (! $source || ! $this->inUse($source)) {
            return;
        }
        $customer = Customer::where('is_sandbox', false)->findOrFail($businessId);
        $today = CarbonImmutable::today($customer->timezone ?: 'UTC');
        $from = $today->subDays(7)->toDateString();
        $to = $today->subDay()->toDateString();
        $settings = $source->import_settings;
        $issue = null;
        try {
            if ($source->kind === 'performance' && str_starts_with($source->native_binding ?? '', 'meta_ads:')) {
                app(MetaAdsImport::class)->scheduled($source);
            } elseif ($source->kind === 'performance') {
                $result = app(PerformanceImport::class)->sync($source, $settings['platform'], $settings['campaigns'], $from, $to);
                if ($result['missing']) {
                    $issue = 'Missing campaign snapshots on '.implode(', ', $result['missing']).'. Retrying in one hour.';
                }
            } elseif ($source->kind === 'provider' && str_starts_with($source->native_binding ?? '', 'hubspot:')) {
                app(HubSpotImport::class)->sync($source, $from, $to);
            } else {
                throw new \LogicException('Unsupported scheduled reader.');
            }
        } catch (Throwable $e) {
            $this->record($source, 'Import failed. Check the source permissions and data. Retrying in one hour.', now()->toImmutable()->addHour());
            throw $e;
        }

        $this->record($source, $issue, $issue ? now()->toImmutable()->addHour() : $this->nextImport($customer));
    }

    /** A concurrent stop or revocation must win over a worker that is finishing. */
    private function record(AgentSource $source, ?string $issue, CarbonImmutable $next): void
    {
        AgentSource::forCustomer($source->customer_id)->whereKey($source->id)->whereNull('revoked_at')
            ->where('next_import_at', $source->next_import_at)->whereNotNull('import_settings')
            ->update(['next_import_at' => $next, 'import_issue' => $issue,
                'import_failed_since' => $issue ? DB::raw('COALESCE(import_failed_since, CURRENT_TIMESTAMP)') : null]);
    }
}
