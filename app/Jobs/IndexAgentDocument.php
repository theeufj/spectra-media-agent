<?php

namespace App\Jobs;

use App\Models\AgentKnowledgeChunk;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Knowledge\DocumentReader;
use App\Services\GeminiService;
use DateTimeInterface;
use DomainException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Pgvector\Laravel\Vector;
use RuntimeException;
use Throwable;

final class IndexAgentDocument implements ShouldQueue
{
    use Queueable;

    private const BATCH_SIZE = 4;

    public int $timeout = 120;

    public int $maxExceptions = 3;

    public int $backoff = 60;

    public function __construct(public int $customerId, public int $sourceId, public int $version) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(12);
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("{$this->customerId}:{$this->sourceId}:{$this->version}"))
            ->releaseAfter(60)->expireAfter($this->timeout + 30)];
    }

    public function handle(DocumentReader $reader, GeminiService $gemini): void
    {
        try {
            $source = $this->current();
            if (! $source) {
                return;
            }

            if ($source->status === 'processing') {
                try {
                    $passages = $reader->passages($source);
                } catch (DomainException $e) {
                    $this->reject($e->getMessage());

                    return;
                }
                $this->publish($passages);
            }

            if ($source->semantic) {
                $this->embed($gemini);
            }
        } catch (Throwable $e) {
            // Storage, query and provider exceptions may include the document.
            // Give the worker a safe exception to retry and report.
            throw new RuntimeException("Indexing agent document {$this->sourceId} failed (".$e::class.').');
        }
    }

    /** @return Builder<AgentKnowledgeSource> */
    private function document(): Builder
    {
        return AgentKnowledgeSource::forCustomer($this->customerId)->whereKey($this->sourceId)
            ->where('kind', 'document')->where('version', $this->version)->where('enabled', true);
    }

    /** Recheck the original grant even on workers without an authenticated user. */
    private function current(bool $lock = false): ?AgentKnowledgeSource
    {
        $query = $this->document();
        if ($lock) {
            $query->lockForUpdate();
        }
        $source = $query->first();
        if (! $source || $source->status === 'failed') {
            return null;
        }

        $customer = $source->customer;
        if (! $customer instanceof Customer || ! $source->authorised() || ! app(AgentTools::class)->invitedHires($customer)
            ->whereIn('id', $source->hire_ids)->whereIn('role', $source->roles)->exists()) {
            $this->reject('Access changed. Choose an available agent and save this document again.');

            return null;
        }

        return $source;
    }

    /** @param list<string> $passages */
    private function publish(array $passages): void
    {
        DB::transaction(function () use ($passages) {
            $source = $this->current(lock: true);
            if ($source?->status !== 'processing') {
                return;
            }

            $rows = [];
            $now = now();
            foreach ($passages as $position => $content) {
                $rows[] = [
                    'customer_id' => $this->customerId,
                    'agent_knowledge_source_id' => $this->sourceId,
                    'version' => $this->version,
                    'position' => $position,
                    'content' => $content,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            AgentKnowledgeChunk::insert($rows);
            $source->forceFill(['status' => 'ready', 'error' => null])->save();
        });
    }

    /** Text is already searchable. Resume only missing vectors, including after a fallback. */
    private function embed(GeminiService $gemini): void
    {
        $pending = AgentKnowledgeChunk::forCustomer($this->customerId)
            ->where('agent_knowledge_source_id', $this->sourceId)->where('version', $this->version)
            ->whereNull('embedding')->orderBy('position')->limit(self::BATCH_SIZE + 1)->get();

        foreach ($pending->take(self::BATCH_SIZE) as $chunk) {
            $source = $this->current();
            if (! $source?->semantic || $source->status !== 'ready') {
                return;
            }

            $usedModel = null;
            $vector = $gemini->embedContent(config('ai.models.embedding'), $chunk->content, [
                'customer_id' => $this->customerId, 'embedding_wait_ms' => 0, 'embedding_timeout_seconds' => 15, 'private' => true,
            ], $usedModel);
            if (! $vector || ! $usedModel) {
                $this->release(60);

                return;
            }

            DB::transaction(function () use ($chunk, $vector, $usedModel) {
                $source = $this->current(lock: true);
                if ($source?->semantic && $source->status === 'ready') {
                    $source->chunks()->where('customer_id', $this->customerId)
                        ->where('version', $this->version)->whereKey($chunk->id)->whereNull('embedding')
                        ->update(['embedding' => new Vector($vector), 'embedding_model' => $usedModel]);
                }
            });
        }

        if ($pending->count() > self::BATCH_SIZE) {
            $this->release(60);
        }
    }

    public function failed(?Throwable $error): void
    {
        $this->reject('Could not finish reading the document. Upload a smaller file or add a note.');
    }

    private function reject(string $message): void
    {
        // A revoked owner or paused assignment must not leave the UI processing
        // forever. Never overwrite a replacement or invalidate searchable text.
        $this->document()->where('status', 'processing')->update(['status' => 'failed', 'error' => $message]);
    }
}
