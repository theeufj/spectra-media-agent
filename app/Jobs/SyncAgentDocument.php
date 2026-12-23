<?php

namespace App\Jobs;

use App\Models\AgentKnowledgeConnection;
use App\Models\AgentKnowledgeSource as Source;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\Cloud\CloudConnections;
use App\Services\AgentWork\Knowledge\Cloud\CloudFailure;
use App\Services\AgentWork\Knowledge\DocumentReader;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Queue identifiers only. Never serialize credentials, file names, or provider responses. */
final class SyncAgentDocument implements ShouldQueue
{
    use Queueable;

    public int $timeout = 100;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public int $customerId, public int $sourceId, public int $version, public bool $scheduled = false) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("{$this->customerId}:{$this->sourceId}:{$this->version}"))->dontRelease()->expireAfter(130)];
    }

    public static function dispatchDue(): void
    {
        // Scheduled workers have no acting user. Keep tenant scoping intact
        // if a signed-in caller ever dispatches a subset synchronously.
        Source::query()->whereNotNull('cloud_connection_id')->where('sync_after', '<=', now())
            ->eachById(function (Source $source) {
                try {
                    self::dispatch($source->customer_id, $source->id, $source->version, true);
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }

    /** @return Builder<Source> */
    private function source(): Builder
    {
        return Source::forCustomer($this->customerId)->whereKey($this->sourceId)->where('version', $this->version)
            ->where('kind', 'document')->whereNotNull('cloud_connection_id');
    }

    private function allowed(Source $source): bool
    {
        $owner = User::whereKey($source->user_id)->whereNull('banned_at')->first();
        $customer = $source->customer;
        if (! $owner || ! $customer instanceof Customer || ! $owner->hasVerifiedEmail() || ! $owner->isOwnerOf($customer)
            || ! $customer->agent_invite_only || $customer->hasAdvertising() || $customer->is_sandbox
            || ! app(AgentCatalogue::class)->enabledFor($this->customerId)) {
            return false;
        }

        return ! $source->enabled || app(AgentTools::class)->invitedHires($customer)
            ->whereIn('id', $source->hire_ids)->whereIn('role', $source->roles)->exists();
    }

    public function handle(CloudConnections $cloud, DocumentReader $reader): void
    {
        try {
            $source = $this->source()->first();
            if (! $source || ($this->scheduled && ! $source->sync_after?->isPast())) {
                return;
            }
            $connection = AgentKnowledgeConnection::forCustomer($this->customerId)
                ->where('user_id', $source->user_id)->find($source->cloud_connection_id);
            if (! $connection || ! $this->allowed($source)) {
                if ($connection && $source->customer instanceof Customer && $source->customer->agentHires()
                    ->whereIn('id', $source->hire_ids)->whereIn('role', $source->roles)->where('status', 'paused')->exists()) {
                    $this->issue('Sync paused. Check the original owner and agent access.', true, recheck: true);

                    return;
                }
                throw new CloudFailure('Access changed. Review the connection and agent selection.', true);
            }

            $file = $cloud->provider($connection->provider)->download($cloud->credentials($connection), $source->details['remote_id']);
            $passages = $reader->extract($file['filename'], $file['bytes']);
            // PDF export metadata may change on every download. Compare the actual text.
            $hash = hash('sha256', json_encode($passages, JSON_THROW_ON_ERROR));
            DB::transaction(function () use ($hash, $file, $passages) {
                // Do not hold a database lock during the remote read. A newer
                // version, disconnect or deletion supersedes the whole response.
                $current = $this->source()->lockForUpdate()->first();
                if (! $current) {
                    return;
                }
                if (! $this->allowed($current)) {
                    $this->issue('The original owner or agents changed. Review access.', true, recheck: true);

                    return;
                }
                $changed = ($current->details['digest'] ?? null) !== $hash || $current->status !== 'ready';
                if ($changed) {
                    $current->chunks()->delete();
                    if ($current->status !== 'processing') {
                        $current->version++;
                    }
                    $current->details = ['remote_id' => $current->details['remote_id'], 'digest' => $hash];
                    if ($current->enabled) {
                        $current->insertPassages($passages);
                    }
                }
                $current->forceFill(['status' => 'ready', 'filename' => $file['filename'], 'synced_at' => now(),
                    'sync_after' => now()->addHour(), 'sync_error' => null, 'error' => null])->save();
                if ($changed && $current->enabled && $current->semantic) {
                    IndexAgentDocument::dispatch($this->customerId, $this->sourceId, $current->version)->afterCommit();
                }
            });
        } catch (CloudFailure $e) {
            $this->issue($e->getMessage(), $e->revoked);
        } catch (DomainException) {
            $this->issue('This document could not be read. Check its type, size and selectable text.', true);
        } catch (Throwable $e) {
            $this->issue('The document could not be refreshed. Retrying automatically.', false);
            throw new RuntimeException("Knowledge sync failed for source {$this->sourceId} (".$e::class.').');
        }
    }

    private function issue(string $message, bool $blocked, bool $recheck = false): void
    {
        DB::transaction(function () use ($message, $blocked, $recheck) {
            $source = $this->source()->lockForUpdate()->first();
            if (! $source) {
                return;
            }
            if ($blocked || ! $source->currentCloudAccess()) {
                $source->chunks()->delete();
                $source->forceFill(['status' => 'failed', 'error' => $message]);
            }
            $source->forceFill(['sync_error' => $message, 'sync_after' => $recheck ? now()->addHour() : ($blocked ? null : now()->addMinutes(15))])->save();
        });
    }
}
