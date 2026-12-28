<?php

namespace App\Services\AgentWork\Knowledge;

use App\Models\AgentHire;
use App\Models\AgentKnowledgeChunk;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Services\GeminiService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use Pgvector\Laravel\Distance;
use Throwable;

/**
 * Only invited workspaces. Never search campaign knowledge, scraped pages
 * or the shared query cache, or save a private brief to the retrieval log.
 *
 * @phpstan-type Result array{uuid:string,title:string,version:int,category:string,method:string,excerpt:string,position:?int}
 */
final class BusinessKnowledge
{
    private const PRIORITIES = [
        'social_media_manager' => ['brand', 'audience', 'products', 'positioning'],
        'content_marketing_manager' => ['products', 'brand', 'positioning', 'audience'],
        'crm_lifecycle_manager' => ['products', 'brand', 'audience', 'measurement'],
        'ad_creative_producer' => ['brand', 'products', 'audience', 'positioning'],
        'competitor_analyst' => ['positioning', 'products', 'audience'],
        'conversion_manager' => ['measurement', 'targets', 'products'],
        'paid_media_manager' => ['targets', 'audience', 'measurement'],
        'reporting_analyst' => ['targets', 'measurement', 'profile'],
        'seo_auditor' => ['products', 'positioning', 'audience'],
        'tag_manager' => ['measurement', 'profile', 'targets'],
    ];

    private const NOTE_BUDGET = 3600;

    private const EXCERPT_LENGTH = 1200;

    public function __construct(private readonly GeminiService $gemini, private readonly KnowledgeLibrary $library) {}

    /** @return array{results:list<Result>, warning:?string} */
    public function resolve(AgentHire $hire, #[\SensitiveParameter] string $query, bool $includeRates = true, ?array $categories = null): array
    {
        $context = $this->context($hire, $query, $includeRates, $categories, '');

        return ['results' => $context['results'], 'warning' => $context['warning']];
    }

    /** @return array{results:list<Result>, warning:?string, notesOmitted:bool} */
    public function forReport(AgentHire $hire, string $task, array $categories, #[\SensitiveParameter] string $localTerms): array
    {
        return $this->context($hire, $task, false, $categories, $localTerms);
    }

    /** @return array{results:list<Result>, warning:?string, notesOmitted:bool} */
    private function context(
        AgentHire $hire,
        #[\SensitiveParameter] string $query,
        bool $includeRates,
        ?array $categories,
        #[\SensitiveParameter] string $localTerms,
    ): array {
        $sources = $this->eligibleSources($hire, $includeRates, $categories);
        $query = Str::trim(str_replace("\0", '', $query));
        $offer = trim(preg_split('/\R/u', $query, 2)[0]);

        $embedding = null;
        if ($query !== '' && $this->hasEmbeddings($sources)) {
            $embedding = $this->embed($hire, $query);
            // A source or its sharing grant may have changed during provider I/O.
            $sources = $this->eligibleSources($hire, $includeRates, $categories);
        }

        $results = [];
        $warnings = [];
        $priority = array_flip(['policy', ...(self::PRIORITIES[$hire->role] ?? [])]);
        $notes = $sources->where('kind', 'note')->sortBy(fn ($source) => $priority[$source->category] ?? 10);
        $remaining = self::NOTE_BUDGET;
        foreach ($notes as $source) {
            $body = trim($source->details['body'] ?? '');
            if ($body === '') {
                continue;
            }
            // Keep whole notes so exclusions and qualifications stay intact.
            if (count($results) >= 12 || mb_strlen($body) > $remaining) {
                $warnings['notes'] = 'Some notes did not fit. Shorten or deselect notes to include them.';

                continue;
            }
            $remaining -= mb_strlen($body);
            $results[] = $this->result($source, 'direct', $body);
        }

        $rates = $sources->where('kind', 'rate');
        if ($rates->isNotEmpty()) {
            $rate = $this->rate($rates, $offer);
            if ($rate) {
                $results[] = $rate;
            } else {
                $warnings['rate'] = 'No unique current rate matched the offer on the first line. Pricing was withheld.';
            }
        }

        $documents = $sources->where('kind', 'document');
        if ($query !== '' && $documents->isNotEmpty()) {
            if (! $embedding && $documents->contains('semantic', true)) {
                $warnings['search'] = 'Search by meaning was unavailable. Documents were searched by keyword.';
            }
            // Page text and business-specific vocabulary are for local keyword search only.
            $keywords = trim($query.' '.$localTerms);
            array_push($results, ...$this->passages($documents, $keywords, $offer, $embedding));
        }

        return ['results' => $results, 'warning' => $warnings ? implode(' ', $warnings) : null, 'notesOmitted' => isset($warnings['notes'])];
    }

    /** @return Collection<int, AgentKnowledgeSource> */
    public function eligibleSources(AgentHire $hire, bool $includeRates = true, ?array $categories = null): Collection
    {
        // Resolve the live assignment even when called by an unauthenticated
        // queue worker with a hire snapshot taken before revocation.
        $business = Customer::find($hire->customer_id);
        if (! $business || ! isset(self::PRIORITIES[$hire->role])
            || $this->library->hires($business)->find($hire->id)?->role !== $hire->role) {
            return new Collection;
        }

        // All rows are enabled and belong to this one business. Check each
        // uploader's live ownership once for this read, never across requests.
        $owners = [];

        return AgentKnowledgeSource::forCustomer($hire->customer_id)
            ->whereJsonContains('roles', $hire->role)->whereJsonContains('hire_ids', $hire->id)
            ->where('enabled', true)->where('status', 'ready')
            ->when(! $includeRates, fn ($q) => $q->where('kind', '!=', 'rate'))
            ->when($categories !== null, fn ($q) => $q->whereIn('category', $categories))
            ->latest('id')->get()
            ->filter(function (AgentKnowledgeSource $source) use ($business, &$owners) {
                $source->setRelation('customer', $business);

                return $source->currentCloudAccess() && ($owners[$source->user_id] ??= $source->authorised());
            })->keyBy('id');
    }

    /**
     * @param  Collection<int, AgentKnowledgeSource>  $rates
     * @return Result|null
     */
    private function rate(Collection $rates, string $offer): ?array
    {
        $source = $this->currentRate($rates, $offer);
        if (! $source) {
            return null;
        }

        $rate = $source->details['rate'];
        $terms = filled($rate['terms'] ?? null) ? $rate['terms'].' ' : '';
        $excerpt = "{$rate['offer']} — {$rate['currency']} {$rate['amount']}. {$terms}"
            ."(Valid from {$rate['valid_from']} to {$rate['valid_until']})";

        return $this->result($source, 'exact', $excerpt);
    }

    /** @param Collection<int, AgentKnowledgeSource> $rates Rates from eligibleSources for this hire. */
    public function currentRate(Collection $rates, #[\SensitiveParameter] string $offer): ?AgentKnowledgeSource
    {
        $business = $rates->first()?->customer;
        if (! $business instanceof Customer) {
            return null;
        }
        $today = now($business->timezone)->toDateString();
        $normalise = static fn (string $text) => Str::lower(Str::squish($text));
        $target = $normalise(preg_split('/\R/u', Str::trim($offer), 2)[0]);
        $result = null;
        foreach ($rates as $source) {
            if ($source->kind !== 'rate' || $source->customer_id !== $business->id) {
                continue;
            }
            $rate = $source->details['rate'];
            if ($target === '' || $target !== $normalise($rate['offer'])
                || $today < $rate['valid_from'] || $today > $rate['valid_until']) {
                continue;
            }
            if ($result !== null) {
                return null;
            }
            $result = $source;
        }

        return $result;
    }

    /** @param Collection<int, AgentKnowledgeSource> $sources */
    private function hasEmbeddings(Collection $sources): bool
    {
        $documents = $sources->where('kind', 'document')->where('semantic', true);

        return $documents->isNotEmpty() && $this->chunks($documents)
            ->whereIn('embedding_model', array_filter([config('ai.models.embedding'), config('ai.models.embedding_fallback')]))
            ->whereNotNull('embedding')->exists();
    }

    private function embed(AgentHire $hire, #[\SensitiveParameter] string $query): ?array
    {
        try {
            $vector = $this->gemini->embedContent(config('ai.models.embedding'), $query, [
                'customer_id' => $hire->customer_id, 'embedding_wait_ms' => 0,
                'embedding_timeout_seconds' => 3, 'embedding_query' => true,
            ], $model);

            return $model && $vector && array_is_list($vector)
                && array_all($vector, fn ($v) => (is_float($v) || is_int($v)) && is_finite($v))
                && array_any($vector, fn ($v) => $v != 0)
                    ? ['model' => $model, 'vector' => $vector] : null;
        } catch (Throwable) {
            // Provider errors may echo private input. Continue with text search.
            return null;
        }
    }

    /**
     * @param  Collection<int, AgentKnowledgeSource>  $documents
     * @return Builder<AgentKnowledgeChunk>
     */
    private function chunks(Collection $documents): Builder
    {
        return AgentKnowledgeChunk::forCustomer($documents->first()->customer_id)
            // Require both the authorised version and the live version. An edit
            // between authorisation and search must never grant the replacement.
            ->where(function ($query) use ($documents) {
                foreach ($documents->groupBy('version') as $version => $group) {
                    $query->orWhere(fn ($q) => $q->where('version', $version)
                        ->whereIn('agent_knowledge_source_id', $group->modelKeys()));
                }
            })
            ->whereHas('source', fn ($q) => $q->where('enabled', true)->where('status', 'ready')
                ->whereColumn('agent_knowledge_sources.version', 'agent_knowledge_chunks.version'));
    }

    /**
     * @param  Collection<int, AgentKnowledgeSource>  $documents
     * @return list<Result>
     */
    private function passages(Collection $documents, string $query, string $offer, ?array $embedding): array
    {
        // Bind only words to to_tsquery. The brief cannot supply operators.
        preg_match_all('/[\pL\pN]{2,64}/u', mb_strtolower($query), $words);
        $terms = array_slice(array_unique(array_diff($words[0], [
            'and', 'the', 'for', 'with', 'from', 'this', 'that', 'our', 'your', 'are', 'about', 'can', 'how', 'what',
        ])), 0, 32);
        $ranked = [];
        if ($terms) {
            $search = implode(' | ', $terms);
            $text = $this->chunks($documents)
                ->whereRaw("to_tsvector('simple', content) @@ to_tsquery('simple', ?)", [$search])
                ->orderByRaw('(strpos(lower(content), lower(?)) > 0) desc', [$offer])
                ->orderByRaw("ts_rank(to_tsvector('simple', content), to_tsquery('simple', ?)) desc", [$search])
                ->orderBy('id')->limit(9)->get();
            foreach ($text as $index => $chunk) {
                $exact = $offer !== '' && mb_stripos($chunk->content, $offer) !== false;
                $ranked[$chunk->id] = ['chunk' => $chunk, 'method' => 'text', 'score' => ($exact ? 1 : 0) + 1 / (10 + $index)];
            }
        }

        $semantic = $documents->where('semantic', true);
        if ($embedding && $semantic->isNotEmpty()) {
            // Fuse ranks rather than comparing PostgreSQL text scores with cosine distance.
            $neighbors = $this->chunks($semantic)->where('embedding_model', $embedding['model'])
                ->whereRaw('vector_norm(embedding) > 0 and vector_dims(embedding) = ?', [count($embedding['vector'])])
                ->nearestNeighbors('embedding', $embedding['vector'], Distance::Cosine)->limit(9)->get();
            foreach ($neighbors as $index => $chunk) {
                if ((float) $chunk->getAttribute('neighbor_distance') > 0.65) {
                    continue;
                }
                $ranked[$chunk->id] ??= ['chunk' => $chunk, 'method' => 'semantic', 'score' => 0];
                $ranked[$chunk->id]['score'] += 1 / (10 + $index);
            }
        }

        usort($ranked, fn ($a, $b) => $b['score'] <=> $a['score']);
        $selected = [];
        foreach ($ranked as $candidate) {
            $chunk = $candidate['chunk'];
            $source = $documents[$chunk->agent_knowledge_source_id];
            $excerpt = $this->excerpt($chunk->content, [$offer, ...$terms]);
            $selected[$excerpt] ??= $this->result($source, $candidate['method'], $excerpt, $chunk->position + 1);
            if (count($selected) === 3) {
                break;
            }
        }

        return array_values($selected);
    }

    private function excerpt(string $content, array $terms): string
    {
        $length = mb_strlen($content);
        if ($length <= self::EXCERPT_LENGTH) {
            return $content;
        }

        $start = 0;
        foreach ($terms as $term) {
            if ($term !== '' && ($position = mb_stripos($content, $term)) !== false) {
                $before = min(250, max(0, self::EXCERPT_LENGTH - mb_strlen($term)));
                $start = max(0, min($length - self::EXCERPT_LENGTH, $position - $before));
                break;
            }
        }

        return mb_substr($content, $start, self::EXCERPT_LENGTH);
    }

    /** @return Result */
    private function result(AgentKnowledgeSource $source, string $method, string $excerpt, ?int $position = null): array
    {
        return ['uuid' => $source->uuid, 'title' => $source->title, 'version' => $source->version,
            'category' => $source->category, 'method' => $method, 'excerpt' => $excerpt, 'position' => $position];
    }

    /** Keep the original passage identity, never its contents, in citation metadata. */
    public static function citation(array $result): array
    {
        return array_intersect_key($result, array_flip(['uuid', 'version', 'method', 'position']));
    }

    /** Recheck access after provider I/O, including the validity of any exact rate. */
    public function current(AgentHire $hire, array $citations): bool
    {
        if (! $citations) {
            return true;
        }
        $sources = $this->eligibleSources($hire);
        $byUuid = $sources->keyBy('uuid');
        foreach ($citations as $citation) {
            $source = $byUuid->get($citation['uuid']);
            if (! $source || $source->version !== $citation['version']) {
                return false;
            }
            if ($source->kind === 'rate' && $this->currentRate(
                $sources->where('kind', 'rate'), $source->details['rate']['offer']
            )?->id !== $source->id) {
                return false;
            }
        }

        return true;
    }

    /** Only resolve names for the exact versions the owner can still share. */
    public function titles(AgentHire $hire): SupportCollection
    {
        return $this->eligibleSources($hire)->mapWithKeys(fn (AgentKnowledgeSource $source) => [
            $source->uuid.'.'.$source->version => $source->title,
        ]);
    }

    public static function present(array $citations, SupportCollection $titles): array
    {
        $visible = [];
        foreach ($citations as $citation) {
            $title = $titles->get($citation['uuid'].'.'.$citation['version']);
            if ($title !== null) {
                $visible[] = ['title' => $title, 'version' => $citation['version'],
                    'position' => $citation['position'], 'method' => $citation['method']];
            }
        }

        return $visible;
    }
}
