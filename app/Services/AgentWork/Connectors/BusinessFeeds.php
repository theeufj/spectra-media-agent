<?php

namespace App\Services\AgentWork\Connectors;

use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\MetaAdsImport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Grants cover the exact daily ledgers and assignments seen by the owner. */
final readonly class BusinessFeeds
{
    public function __construct(private AgentTools $tools, private AgentCatalogue $catalogue) {}

    private static function available(Customer $business, AgentSource $source): bool
    {
        return ! str_starts_with($source->native_binding ?? '', 'meta_ads:')
            || app(MetaAdsImport::class)->current($business, $source);
    }

    public static function valid(Customer $business, AgentToolGrant $grant): bool
    {
        $ids = $grant->credentials['source_uuids'] ?? [];
        if (! $ids || $grant->customer_id !== $business->id) {
            return false;
        }
        $rows = AgentSource::forCustomer($business)->whereNull('revoked_at')->whereIn('uuid', $ids)->get();

        return $rows->count() === count($ids)
            && $rows->every(fn (AgentSource $source) => self::available($business, $source));
    }

    private function version(?AgentToolGrant $grant): string
    {
        return $grant ? hash('sha256', $grant->customer_id.'|feeds|'.$grant->id) : 'new';
    }

    public function options(Customer $business): ?array
    {
        $grant = AgentToolGrant::forCustomer($business)->where('tool', ConnectorRegistry::FEEDS)->first();
        $today = CarbonImmutable::today($business->timezone ?: 'UTC');
        $yesterday = $today->subDay()->toDateString();
        // A newer revision replaces a day. It cannot fill a different day's gap.
        $coverage = AgentSourceDay::forCustomer($business)->whereBetween('day', [$today->subWeek()->toDateString(), $yesterday])
            ->selectRaw('agent_source_id, COUNT(DISTINCT day) AS days_supplied')
            ->groupBy('agent_source_id')->toBase()->pluck('days_supplied', 'agent_source_id');
        $sources = AgentSource::forCustomer($business)->whereNull('revoked_at')
            ->withMax('days', 'day')->orderBy('name')->get()
            ->map(function (AgentSource $source) use ($business, $yesterday, $coverage) {
                $latest = $source->getAttribute('days_max_day');
                $days = $coverage->get($source->id, 0);

                return $source->only(['uuid', 'name', 'kind', 'currency']) + [
                    'meta' => str_starts_with($source->native_binding ?? '', 'meta_ads:'),
                    'available' => self::available($business, $source),
                    'latest' => $latest,
                    'days' => $days,
                    'state' => match (true) {
                        filled($source->import_issue) => 'error',
                        ! $latest => 'waiting',
                        $latest < $yesterday => 'stale',
                        $days < 7 => 'partial',
                        default => 'ready',
                    },
                    'nextImport' => $source->next_import_at?->toIso8601String(),
                ];
            });
        if ($sources->isEmpty() && ! $grant) {
            return null;
        }
        $hires = $business->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active', 'paused'])
            ->whereIn('role', ConnectorRegistry::FEED_ROLES)->orderBy('id')->get()->filter->usesOwnerSetup();

        return [
            'sources' => $sources, 'version' => $this->version($grant),
            'lastClosedDay' => $yesterday, 'timezone' => $business->timezone ?: 'UTC',
            'selection' => $grant?->credentials['source_uuids'] ?? [],
            'health' => ConnectorRegistry::status($grant, $business->timezone ?: 'UTC'),
            'agents' => $hires->map(fn (AgentHire $hire) => [
                'uuid' => $hire->uuid, 'name' => $this->catalogue->name($hire->role),
                'paused' => $hire->status === 'paused',
                'shared' => in_array($hire->id, $grant->hire_ids ?? [], true),
            ])->values(),
        ];
    }

    /**
     * Use only the saved selection. Never accept replacement source IDs from a comparison request.
     *
     * @return list<string>
     */
    public function selectedForReview(Customer $business, string $version): array
    {
        $grant = AgentToolGrant::forCustomer($business)->where('tool', ConnectorRegistry::FEEDS)->sharedLock()->first();
        if (! $grant || $version !== $this->version($grant) || ! self::valid($business, $grant)) {
            throw ValidationException::withMessages(['feeds' => 'The saved feeds changed or are unavailable. Reload and review your selection.']);
        }

        return $grant->credentials['source_uuids'];
    }

    public function save(Customer $customer, User $user, array $input): void
    {
        DB::transaction(function () use ($customer, $user, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->tools->requireOwner($user, $business);
            abort_unless(filled($business->website), 404);
            $previous = AgentToolGrant::forCustomer($business)->where('tool', ConnectorRegistry::FEEDS)->lockForUpdate()->first();
            if ($this->version($previous) !== $input['version']) {
                throw ValidationException::withMessages(['feeds' => 'Sharing changed. Reload and check the selection.']);
            }
            $hires = $business->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active', 'paused'])
                ->whereIn('role', ConnectorRegistry::FEED_ROLES)->whereIn('uuid', $input['agents'])->orderBy('id')->lockForUpdate()->get();
            $sources = AgentSource::forCustomer($business)->whereNull('revoked_at')->whereIn('uuid', $input['feeds'])
                ->orderBy('id')->lockForUpdate()->get();
            if ($hires->count() !== count($input['agents']) || ! $hires->every->usesOwnerSetup()
                || $sources->count() !== count($input['feeds']) || ! $sources->every(fn (AgentSource $source) => self::available($business, $source))) {
                throw ValidationException::withMessages(['feeds' => 'A feed or assignment is unavailable. Refresh the workspace.']);
            }
            if ($sources->where('kind', 'provider')->count() > 1 || $sources->where('kind', 'website')->count() > 1
                || $sources->where('kind', 'performance')->count() > 20 || $sources->pluck('currency')->unique()->count() > 1) {
                throw ValidationException::withMessages(['feeds' => 'Use one sales feed, one website and up to 20 ad feeds in the same currency.']);
            }
            if ($hires->contains('role', 'paid_media_manager') && ! $sources->contains('kind', 'performance')) {
                throw ValidationException::withMessages(['feeds' => 'Include a performance feed for Paid Media Manager.']);
            }
            if ($hires->contains('role', 'crm_lifecycle_manager') && ! $sources->contains(fn ($s) => $s->kind !== 'performance')) {
                throw ValidationException::withMessages(['feeds' => 'Include a website or sales feed for CRM & Lifecycle Manager.']);
            }
            $previous?->delete();
            if ($sources->isNotEmpty()) {
                $grant = new AgentToolGrant;
                $grant->customer_id = $business->id;
                $grant->user_id = $user->id;
                $grant->tool = ConnectorRegistry::FEEDS;
                $grant->resource_id = 'daily';
                $grant->resource_name = 'Business feeds';
                $grant->credentials = ['source_uuids' => $sources->pluck('uuid')->all()];
                $grant->hire_ids = $hires->modelKeys();
                $grant->save();
            }
            if ($hires->isNotEmpty() || $previous?->hire_ids) {
                $this->tools->refresh($user, $business);
            }
        });
    }
}
