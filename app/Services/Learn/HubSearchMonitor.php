<?php

namespace App\Services\Learn;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\LearnArticle;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Daily, resumable measurements for SiteToSpend's public catalogue only. */
final readonly class HubSearchMonitor
{
    public function __construct(private HubSearchAccess $access, private GoogleToolReader $google, private WebsiteCheck $websites) {}

    /** One delivery reads aggregate reports or at most four index results. */
    public function advance(): bool
    {
        $binding = $this->access->binding();
        if (! $binding) {
            return false;
        }
        // The first tick at or after 7am Sydney starts a new snapshot, including after a missed tick.
        $now = CarbonImmutable::now('Australia/Sydney');
        $day = ($now->hour < 7 ? $now->subDay() : $now)->startOfDay();
        $key = ['binding_id' => $binding->id, 'day' => $day->toDateString()];
        $snapshot = DB::table('learn_search_snapshots')->where($key)->first();
        if ($snapshot && $snapshot->status !== 'collecting') {
            return false;
        }
        $grants = $this->access->grants($binding);
        if (! $grants) {
            return false;
        }
        if (! $snapshot) {
            $urls = LearnArticle::live()->orderBy('id')->get(['id', 'section', 'slug'])
                ->mapWithKeys(fn (LearnArticle $article) => [$article->id => HubSearchAccess::SITE.$article->path()])->all();
            if (! $urls) {
                return false;
            }
            $state = ['urls' => $urls, 'inspections' => [], 'search' => null, 'organic' => null, 'retry' => false,
                'start' => $day->subDays(9)->toDateString(), 'end' => $day->subDays(3)->toDateString()];
            DB::table('learn_search_snapshots')->where('binding_id', $binding->id)
                ->where('day', '<', $day->subDays(90)->toDateString())->delete();
        } else {
            $state = $this->decode($snapshot);
        }

        $pending = array_values(array_diff($state['urls'], array_keys($state['inspections'])));
        if (! $snapshot || ! $pending) {
            if ($snapshot) {
                // Just one additional pass, only for missing API responses.
                $state['retry'] = true;
                $state['inspections'] = array_filter($state['inspections'], fn ($item) => $item['indexing'] !== 'error');
            }
            $this->readTotals($state, $grants, $binding->agent_hire_id);
        } else {
            // Four 15-second inspections and a five-second token refresh leave
            // ten seconds for permission checks and persistence within the 75s job.
            $batch = array_slice($pending, 0, 4);
            try {
                $result = $this->google->hubInspections($grants['search_console'], $batch);
            } catch (WorkUnavailable $e) {
                Log::warning('Knowledge Hub inspection unavailable', ['code' => $e->issueCode]);
                $result = array_fill_keys($batch, ['indexing' => 'error', 'reason' => null, 'crawled' => null]);
            }
            $state['inspections'] += $result;
        }

        $missing = $state['search'] === null || $state['organic'] === null
            || in_array('error', array_column($state['inspections'], 'indexing'), true);
        $more = count($state['inspections']) < count($state['urls']) || ($missing && ! $state['retry']);
        $status = $more ? 'collecting' : ($missing ? 'partial' : 'complete');
        $saved = DB::transaction(function () use ($binding, $key, $status, $state) {
            if (! DB::table('learn_search_bindings')->where('id', $binding->id)->lockForUpdate()->exists()
                || ! $this->access->grants($binding)) {
                return false;
            }
            DB::table('learn_search_snapshots')->updateOrInsert($key, [
                'payload' => Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR)),
                'status' => $status, 'checked_at' => now(),
            ]);

            return true;
        });
        if ($saved) {
            Log::info('Knowledge Hub SEO Auditor', ['status' => $status, 'total' => count($state['urls']),
                'inspected' => count($state['inspections']), 'retry' => $state['retry'],
                'search' => $state['search'] !== null, 'organic' => $state['organic'] !== null]);
        }

        return $saved && $more;
    }

    private function readTotals(array &$state, array $grants, int $hireId): void
    {
        $urls = array_values($state['urls']);
        foreach (['search', 'organic'] as $source) {
            if ($state[$source] !== null) {
                continue;
            }
            try {
                if ($source === 'search') {
                    $state[$source] = $this->google->hubSearch($grants['search_console'], $state['start'], $state['end'], $urls);
                } else {
                    $business = AgentHire::findOrFail($hireId)->customer;
                    if (! $business instanceof Customer || ($this->websites->inspect($business, $grants['ga4'])['status'] ?? null) !== 'matched') {
                        throw new WorkUnavailable('website', 'Check the Analytics web stream.');
                    }
                    $state[$source] = $this->google->hubOrganic($grants['ga4'], $state['start'], $state['end'], $urls);
                }
            } catch (WorkUnavailable $e) {
                Log::warning('Knowledge Hub report unavailable', ['source' => $source, 'code' => $e->issueCode]);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function decode(object $snapshot): array
    {
        return json_decode(Crypt::decryptString($snapshot->payload), true, flags: JSON_THROW_ON_ERROR);
    }

    private function values(array $state, string $url): array
    {
        return ($state['inspections'][$url] ?? ['indexing' => 'pending', 'reason' => null, 'crawled' => null])
            + ($state['search'][$url] ?? ['impressions' => null, 'clicks' => null, 'position' => null])
            + ['sessions' => $state['organic'][$url] ?? null];
    }

    /** Local reads only. Never transfer the article table to a customer workspace or an MCP client. */
    public function latest(?AgentHire $hire = null): ?array
    {
        $binding = $this->access->binding();
        if (! $binding || ($hire && $hire->id !== $binding->agent_hire_id)) {
            return null;
        }
        $query = DB::table('learn_search_snapshots')->where('binding_id', $binding->id);
        $snapshot = (clone $query)->latest('day')->first();
        if (! $snapshot || ! $this->access->grants($binding)) {
            return $hire ? null : ['status' => 'blocked', 'checked_at' => now()->toIso8601String(), 'rows' => [], 'total' => 0,
                'start' => now()->subDays(9)->toDateString(), 'end' => now()->subDays(3)->toDateString(), 'search_ok' => false, 'organic_ok' => false];
        }
        $day = CarbonImmutable::parse($snapshot->day);
        $prior = $query->where('day', $day->subWeek()->toDateString())->first();
        $state = $this->decode($snapshot);
        $previous = $prior ? $this->decode($prior) : null;
        $rows = [];
        foreach (LearnArticle::live()->whereIn('id', array_keys($state['urls']))->orderBy('id')->get() as $article) {
            $url = HubSearchAccess::SITE.$article->path();
            if ($state['urls'][$article->id] !== $url) {
                continue;
            }
            $rows[] = ['id' => $article->id, 'title' => $article->published['title'], 'url' => $url,
                'previous' => ($previous['urls'][$article->id] ?? null) === $url ? $this->values($previous, $url) : null]
                + $this->values($state, $url);
        }
        $checked = CarbonImmutable::parse($snapshot->checked_at);

        return ['checked_at' => $checked->toIso8601String(), 'start' => $state['start'], 'end' => $state['end'],
            'status' => $checked->lt(now()->subHours(26)) ? 'partial' : $snapshot->status,
            'search_ok' => $state['search'] !== null, 'organic_ok' => $state['organic'] !== null,
            'total' => count($rows), 'rows' => $rows];
    }
}
