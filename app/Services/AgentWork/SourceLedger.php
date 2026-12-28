<?php

namespace App\Services\AgentWork;

use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Full snapshots of closed business days. An empty snapshot explicitly confirms zero. */
final class SourceLedger
{
    public function __construct(
        private readonly AgentCatalogue $catalogue,
        private readonly ConnectedInputs $inputs,
    ) {}

    public function ingest(AgentSource $source, string $day, int $revision, array $rows): AgentSourceDay
    {
        return $this->write($source, $day, $rows, $revision, null);
    }

    /** Two independent full snapshots. A conflict on either side rolls back both and any report invalidations. */
    public function ingestBookingDay(AgentSource $sales, AgentSource $events, string $day, int $revision, string $currency, array $providerRows, array $websiteRows): bool
    {
        return DB::transaction(function () use ($sales, $events, $day, $revision, $currency, $providerRows, $websiteRows) {
            abort_unless($sales->kind === 'provider' && $events->kind === 'website'
                && $sales->customer_id === $events->customer_id && $sales->token_hash && $events->token_hash, 404);
            // Lock in the same order as RevenueAttribution. Each write rechecks its original token and kind.
            $sources = AgentSource::forCustomer($sales->customer_id)->whereNull('revoked_at')
                ->whereIn('id', [$sales->id, $events->id])->orderBy('id')->lockForUpdate()->get();
            abort_unless($sources->count() === 2, 404);
            if (! $sources->every(fn (AgentSource $source) => $source->currency === $currency)) {
                throw ValidationException::withMessages(['currency' => 'Match the currency of both feeds.']);
            }

            $orders = $this->ingest($sales, $day, $revision, $providerRows);
            $visits = $this->ingest($events, $day, $revision, $websiteRows);

            return $orders->wasRecentlyCreated || $visits->wasRecentlyCreated;
        });
    }

    /** Internal readers own their source and derive revisions under its lock. */
    public function sync(AgentSource $source, string $day, array $rows, string $binding): AgentSourceDay
    {
        Validator::make(compact('binding'), ['binding' => ['required', 'string', 'max:255', 'not_regex:/[[:cntrl:]]/']])->validate();

        return $this->write($source, $day, $rows, null, $binding);
    }

    public static function validateDay(Customer $customer, string $day, ?int $revision): void
    {
        $today = now($customer->timezone ?: 'UTC')->toDateString();
        Validator::make(compact('day', 'revision'), [
            'day' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before:'.$today],
            'revision' => ['nullable', 'integer', 'between:1,2147483647'],
        ])->validate();
    }

    private function write(AgentSource $source, string $day, array $rows, ?int $revision, ?string $binding): AgentSourceDay
    {
        $rows = SourceRows::validate($source->kind, $rows);

        return DB::transaction(function () use ($source, $day, $revision, $rows, $binding) {
            // Serialise corrections, credentials and revocation on this one
            // source. A request already in flight must not outlive rotation.
            $current = AgentSource::forCustomer($source->customer_id)->whereNull('revoked_at')
                ->lockForUpdate()->findOrFail($source->id);
            abort_if($current->kind !== $source->kind, 404);
            if ($binding === null) {
                abort_if($current->native_binding !== null || $current->token_hash !== $source->token_hash, 404);
            } else {
                $this->bindReader($current, $binding);
            }
            $this->catalogue->requireEnabled($current->customer_id);
            $customer = Customer::where('is_sandbox', false)->findOrFail($current->customer_id);
            self::validateDay($customer, $day, $revision);

            $last = $current->days()->where('day', $day)->latest('revision')->first();
            if ($last && ($revision === null || $revision <= $last->revision)) {
                // JSONB can reorder object keys. Compare canonical rows,
                // preserving row order because reports cite row numbers.
                if (($revision === null || $revision === $last->revision) && SourceRows::validate($current->kind, $last->rows) === $rows) {
                    return $last;
                }

                abort_if($revision !== null, 409, 'This day already has a different snapshot. Send a higher revision.');
            }
            $revision ??= ($last->revision ?? 0) + 1;

            if ($rows && $current->kind !== 'performance') {
                $key = $current->kind === 'provider' ? 'reference' : 'event_id';
                $this->bindIdentifiers($current, $day, array_column($rows, $key));
            }

            $snapshot = $current->days()->create([
                'customer_id' => $current->customer_id, 'day' => $day, 'revision' => $revision, 'rows' => $rows,
            ]);
            $this->inputs->changed($current, $day);

            return $snapshot;
        });
    }

    private function bindReader(AgentSource $source, string $binding): void
    {
        if ($source->native_binding === $binding) {
            return;
        }
        if ($source->native_binding !== null || $source->days()->exists()) {
            throw ValidationException::withMessages(['binding' => 'Create a new source to switch readers or replace a token feed.']);
        }

        $source->native_binding = $binding;
        $source->token_hash = null;
        try {
            $source->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['binding' => 'This reader is already linked to an active source for this business.']);
        }
    }

    private function bindIdentifiers(AgentSource $source, string $day, array $identifiers): void
    {
        $references = DB::table('agent_source_references');
        if ($references->clone()->where('agent_source_id', $source->id)
            ->whereIn('identifier', $identifiers)->where('day', '!=', $day)->exists()) {
            throw ValidationException::withMessages(['rows' => 'An identifier already belongs to another day. Correct it on its original date.']);
        }

        $references->insertOrIgnore(array_map(static fn (string $id) => [
            'agent_source_id' => $source->id, 'day' => $day, 'identifier' => $id,
        ], $identifiers));
    }
}
