<?php

namespace App\Services\AgentWork\Knowledge;

use App\Jobs\IndexAgentDocument;
use App\Jobs\SyncAgentDocument;
use App\Models\AgentHire;
use App\Models\AgentKnowledgeConnection;
use App\Models\AgentKnowledgeSource;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\StorageHelper;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use RuntimeException;
use Throwable;

final readonly class KnowledgeLibrary
{
    public const CATEGORIES = [
        'profile' => ['Business overview', null],
        'brand' => ['Brand guidelines', ['ad_creative_producer', 'seo_auditor', 'social_media_manager', 'content_marketing_manager', 'crm_lifecycle_manager']],
        'products' => ['Products and services', ['ad_creative_producer', 'seo_auditor', 'competitor_analyst', 'paid_media_manager', 'social_media_manager', 'content_marketing_manager', 'crm_lifecycle_manager']],
        'audience' => ['Customers and audiences', ['ad_creative_producer', 'paid_media_manager', 'competitor_analyst', 'seo_auditor', 'social_media_manager', 'content_marketing_manager', 'crm_lifecycle_manager']],
        'positioning' => ['Positioning and competitors', ['competitor_analyst', 'ad_creative_producer', 'seo_auditor', 'social_media_manager', 'content_marketing_manager']],
        'policy' => ['Policies and exclusions', null],
        'measurement' => ['Events and measurement', ['tag_manager', 'conversion_manager', 'reporting_analyst', 'crm_lifecycle_manager']],
        'targets' => ['Goals and targets', ['reporting_analyst', 'paid_media_manager', 'conversion_manager']],
        'pricing' => ['Approved rates', ['ad_creative_producer', 'paid_media_manager', 'competitor_analyst']],
    ];

    public function __construct(private AgentTools $tools) {}

    /** @return Collection<int, AgentHire> */
    public function hires(Customer $business): Collection
    {
        return $this->tools->invitedHires($business)->whereIn('role', array_keys(config('agent_work.roles')))->get();
    }

    /**
     * Only inspect the latest completed report for each current assignment. Never
     * expose report bodies, excerpts or citations from an earlier version here.
     *
     * @param  Collection<int, AgentHire>  $hires
     * @return array<string, list<int>>
     */
    public function latestCitations(Customer $business, Collection $hires): array
    {
        $active = $hires->where('status', 'active')->keyBy('id');
        if ($active->isEmpty()) {
            return [];
        }

        $latest = AgentWorkItem::forCustomer($business)->whereIn('agent_hire_id', $active->keys())
            ->where('status', 'completed')->groupBy('agent_hire_id')->selectRaw('max(id)');
        $items = AgentWorkItem::forCustomer($business)->whereIn('id', $latest)
            ->with(['events' => fn ($query) => $query->forCustomer($business)->where('event', 'completed')
                ->select('agent_work_item_id', 'evidence->knowledge_sources as sources')->withCasts(['sources' => 'array'])])
            ->get(['id', 'agent_hire_id', 'scope_version', 'needs_refresh', 'revision', 'is_current']);
        $citations = [];
        foreach ($items as $item) {
            $hire = $active->get($item->agent_hire_id);
            if (! $hire || $hire->scope_version !== $item->scope_version || $item->needs_refresh || ($item->revision && ! $item->is_current)) {
                continue;
            }
            foreach ($item->events->first()?->getAttribute('sources') ?? [] as $source) {
                $citations[$source['uuid'].'.'.$source['version']][] = $hire->id;
            }
        }

        return $citations;
    }

    public function save(User $owner, Customer $business, array $data, ?AgentKnowledgeSource $existing, ?AgentKnowledgeConnection $connection = null, ?string $remoteId = null): void
    {
        $source = $existing ?? new AgentKnowledgeSource;
        $source->customer_id = $business->id;
        $source->setUniqueIds();
        if ($connection) {
            abort_unless($connection->customer_id === $business->id && $owner->id === $connection->user_id && filled($remoteId), 404);
            $source->cloud_connection_id = $connection->id;
            $source->cloud_item_hash = hash('sha256', (string) $remoteId);
            $source->details = ['remote_id' => $remoteId];
        }
        if ($source->cloud_connection_id) {
            abort_unless($data['kind'] === 'document' && empty($data['file']), 422);
        }
        $newPath = $oldPath = null;
        if ($file = $data['file'] ?? null) {
            $oldPath = $existing?->path();
            $source->file_ref = (string) Str::uuid();
            $source->filename = $file->getClientOriginalName();
            $newPath = $source->path();
            $this->storeFile($file, $newPath);
        }

        try {
            DB::transaction(function () use ($source, $owner, $business, $data) {
                $customer = Customer::lockForUpdate()->findOrFail($business->id);
                $this->tools->requireOwner($owner, $customer);
                if ($source->exists) {
                    $this->checkVersion($source, (int) $data['version']);
                }
                if ($source->cloud_connection_id) {
                    AgentKnowledgeConnection::forCustomer($customer)->where('user_id', $owner->id)->findOrFail($source->cloud_connection_id);
                    if (! $source->exists && AgentKnowledgeSource::forCustomer($customer)->where('cloud_connection_id', $source->cloud_connection_id)
                        ->where('cloud_item_hash', $source->cloud_item_hash)->exists()) {
                        throw ValidationException::withMessages(['cloud' => 'This document is already linked. Edit its existing source to change access.']);
                    }
                    // Recheck the original file before allowing new recipients.
                    $source->forceFill(['sync_after' => now(), 'sync_error' => null, 'synced_at' => null]);
                }
                // Keep JSON an array even when a subset preserves non-consecutive collection keys.
                $hires = $this->hires($customer)->whereIn('role', $data['roles'])->values();
                if ($source->cloud_connection_id && $hires->pluck('uuid')->sort()->values()->all() !== collect($data['assignments'] ?? [])->sort()->values()->all()) {
                    throw ValidationException::withMessages(['roles' => 'Assignments changed. Refresh and choose the agents again.']);
                }
                if (array_diff($data['roles'], $hires->pluck('role')->all())) {
                    throw ValidationException::withMessages(['roles' => 'Choose agents currently assigned to this business.']);
                }
                if (in_array($data['category'], ['targets', 'measurement'], true) && in_array('ad_creative_producer', $data['roles'], true)) {
                    throw ValidationException::withMessages(['roles' => 'Keep targets and measurement details out of creative requests.']);
                }

                $document = $data['kind'] === 'document';
                $reuse = ! $source->cloud_connection_id && $document && $data['enabled'] && $source->enabled && $source->status === 'ready' && empty($data['file']);
                $source->forceFill([
                    'user_id' => $owner->id, 'title' => $data['title'], 'category' => $data['category'],
                    'roles' => $data['roles'], 'hire_ids' => $hires->modelKeys(), 'enabled' => $data['enabled'],
                    'kind' => $data['kind'], 'version' => (int) $source->version + 1, 'error' => null,
                    'status' => ($source->cloud_connection_id || ($document && $data['enabled'] && ! $reuse)) ? 'processing' : 'ready',
                    'semantic' => $document && ! empty($data['semantic']),
                    'details' => $source->cloud_connection_id ? ['remote_id' => $source->details['remote_id']] : $this->details($data),
                ])->save();
                if ($reuse) {
                    $source->chunks()->update(['version' => $source->version]
                        + ($source->semantic ? [] : ['embedding' => null, 'embedding_model' => null]));
                } else {
                    $source->chunks()->delete();
                }
            });
        } catch (Throwable $error) {
            $this->remove($newPath);
            throw $error;
        }

        $this->remove($oldPath);
        if ($source->cloud_connection_id) {
            SyncAgentDocument::dispatch($business->id, $source->id, $source->version)->afterCommit();
        } elseif ($source->status === 'processing' || ($source->enabled && $source->semantic && $source->chunks()->whereNull('embedding')->exists())) {
            IndexAgentDocument::dispatch($business->id, $source->id, $source->version)->afterCommit();
        }
    }

    private function details(array $data): array
    {
        if ($data['kind'] !== 'rate') {
            return $data['kind'] === 'note' ? ['body' => $data['body']] : [];
        }

        $rate = $data['rate'];
        if (! (new ISOCurrencies)->contains(new Currency($rate['currency']))) {
            throw ValidationException::withMessages(['rate.currency' => 'Enter a valid three-letter currency code.']);
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $rate['amount']), 2, '');
        $rate['amount'] = $whole.'.'.str_pad($fraction, 2, '0');
        $rate['currency'] = strtoupper($rate['currency']);

        return ['rate' => $rate];
    }

    private function storeFile(UploadedFile $file, string $path): void
    {
        $pdf = strtolower($file->getClientOriginalExtension()) === 'pdf';
        $bytes = $file->get();
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (mb_strlen($file->getClientOriginalName()) > 255 || ($pdf ? $mime !== 'application/pdf'
            : ! in_array($mime, ['text/plain', 'text/markdown', 'text/csv', 'application/csv', 'text/x-markdown'], true))) {
            throw ValidationException::withMessages(['file' => 'Choose a PDF or a plain text, Markdown or CSV file.']);
        }

        if (! StorageHelper::putPrivate($path, $bytes, $pdf ? 'application/pdf' : 'text/plain')) {
            throw ValidationException::withMessages(['file' => 'Could not save this document. Please retry.']);
        }
    }

    public function delete(User $owner, Customer $business, AgentKnowledgeSource $source, int $version): void
    {
        DB::transaction(function () use ($owner, $business, $source, $version) {
            $this->tools->requireOwner($owner, Customer::lockForUpdate()->findOrFail($business->id));
            $this->checkVersion($source, $version);
            $source->delete();
        });
        if ($source->file_ref) {
            $this->remove($source->path());
        }
    }

    private function checkVersion(AgentKnowledgeSource $source, int $version): void
    {
        $current = AgentKnowledgeSource::forCustomer($source->customer_id)->lockForUpdate()->findOrFail($source->id);
        if ($version !== $current->version || $source->version !== $current->version) {
            throw ValidationException::withMessages(['version' => 'This source changed. Reopen it to review the latest version.']);
        }
    }

    private function remove(?string $path): void
    {
        if ($path && ! Storage::disk(config('filesystems.private_disk'))->delete($path)) {
            report(new RuntimeException("Could not remove private document {$path}."));
        }
    }
}
