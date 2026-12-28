<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\AgentWorkItem;
use App\Rules\SafePublicUrl;
use App\Services\Agents\AgentIssue;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriodImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A request pins the exact immutable source days it can read. The same manifest
 * is checked under source locks at publication, without copying raw rows into
 * queue payloads, work events or the business workspace.
 */
final class ConnectedInputs
{
    public static function settings(array $input, string $role): array
    {
        return Validator::make($input, [
            'url' => ['bail', 'required', 'string', 'max:2048', 'url:http,https', new SafePublicUrl],
            'input_mode' => ['required', 'in:connected'],
            'period' => ['required', $role === 'conversion' ? 'in:daily' : 'in:weekly,monthly'],
            'source_ids' => ['required', 'array', 'list', 'min:2', 'max:21'],
            'source_ids.*' => ['required', 'string', 'uuid', 'distinct:ignore_case'],
            'events_csv' => ['prohibited'],
            'performance_csv' => ['prohibited'],
        ])->validate();
    }

    /** Called only inside the operator's assignment transaction. */
    public function bind(int $customerId, array $settings): array
    {
        $sources = $this->sources($customerId, $settings['source_ids']);
        $required = $settings['period'] === 'daily' ? 'website' : 'performance';
        $other = $sources->where('kind', $required)->count();
        if ($sources->count() !== count($settings['source_ids'])
            || $sources->where('kind', 'provider')->count() !== 1
            || $other !== $sources->count() - 1
            || ($required === 'website' && $other !== 1)
            || $sources->pluck('currency')->unique()->count() !== 1) {
            $pair = $required === 'website' ? 'one website' : 'at least one performance account';
            throw ValidationException::withMessages(['source_ids' => "Choose one active sales provider and {$pair} for this business. All sources must use the same currency."]);
        }

        $settings['source_ids'] = $sources->pluck('uuid')->all();
        $settings['currency'] = $sources->first()->currency;

        return $settings;
    }

    /** @return Collection<int,AgentSource> */
    private function sources(int $customerId, array $uuids): Collection
    {
        return AgentSource::forCustomer($customerId)->whereIn('uuid', $uuids)->whereNull('revoked_at')
            ->orderBy('id')->lockForUpdate()->get();
    }

    /** Called while the writer holds the source lock. */
    public function changed(AgentSource $source, string $day): void
    {
        $hires = AgentHire::forCustomer($source->customer_id)->where('operator_managed', true)
            ->where('status', 'active')->whereJsonContains('settings->source_ids', $source->uuid);
        AgentWorkItem::forCustomer($source->customer_id)->where('is_current', true)
            ->whereIn('agent_hire_id', $hires->select('id'))
            ->whereRaw('scope_version = (select h.scope_version from agent_hires h where h.id = agent_work_items.agent_hire_id)')
            ->whereRaw('? BETWEEN COALESCE(comparison_start, period_start) AND period_end', [$day])
            ->update(['needs_refresh' => true]);

        $this->invalidateWindow($source, $day);
    }

    /** A rolling report pins its selected sources before reading, including days still missing.
     * Revoking the source invalidates every rolling window that used it.
     */
    public function invalidateWindow(AgentSource $source, ?string $day = null): void
    {
        AgentWorkItem::forCustomer($source->customer_id)->whereNull('period_end')
            ->whereIn('status', ['running', 'completed'])->where('needs_refresh', false)
            ->whereJsonContains('source_versions->feeds->sources', $source->uuid)
            ->when($day, fn ($query) => $query->where('source_versions->feeds->start', '<=', $day)
                ->where('source_versions->feeds->end', '>=', $day))
            ->update(['needs_refresh' => true]);
    }

    /** @return array<string,array<string,int>>|AgentIssue */
    public function versions(AgentHire $hire, WorkPeriod $period): array|AgentIssue
    {
        $sources = $this->sources($hire->customer_id, $hire->settings['source_ids']);
        if ($sources->count() !== count($hire->settings['source_ids'])) {
            return new AgentIssue('source_revoked', 'A source is no longer available. Ask SiteToSpend to replace it before running this period.');
        }
        $since = $period->comparisonStart ?? $period->start;
        $latest = AgentSourceDay::forCustomer($hire->customer_id)->whereIn('agent_source_id', $sources->pluck('id'))
            ->whereBetween('day', [$since, $period->end])
            ->selectRaw('DISTINCT ON (agent_source_id, day) id, agent_source_id, day')
            ->orderBy('agent_source_id')->orderBy('day')->orderByDesc('revision')->get()->groupBy('agent_source_id');

        $current = $comparison = $gaps = [];
        $completePrior = true;
        foreach ($sources as $source) {
            $dates = ($latest[$source->id] ?? collect())->pluck('id', 'day');
            foreach (CarbonPeriodImmutable::create($since, $period->end) as $date) {
                $day = $date->toDateString();
                if ($day < $period->start) {
                    if (isset($dates[$day])) {
                        $comparison[$source->uuid][$day] = $dates[$day];
                    } else {
                        $completePrior = false;
                    }
                } elseif (isset($dates[$day])) {
                    $current[$source->uuid][$day] = $dates[$day];
                } else {
                    $gaps[] = $source->name.' ('.$day.')';
                }
            }
        }
        if ($gaps) {
            $missing = implode(', ', array_slice($gaps, 0, 3));
            $extra = count($gaps) > 3 ? ' and '.(count($gaps) - 3).' more' : '';

            return new AgentIssue('missing_days', "Waiting for {$missing}{$extra}. Totals will stay unpublished until all sources report.");
        }

        return $completePrior ? array_replace_recursive($current, $comparison) : $current;
    }

    public function read(AgentHire $hire, AgentWorkItem $item): array
    {
        if ($hire->id !== $item->agent_hire_id || $hire->customer_id !== $item->customer_id || ! $item->source_versions) {
            throw new WorkUnavailable('invalid_inputs', 'This request has no verified source data.');
        }
        $sources = AgentSource::forCustomer($hire->customer_id)->whereIn('uuid', $hire->settings['source_ids'])
            ->whereNull('revoked_at')->orderBy('id')->get();
        $manifest = $item->source_versions;
        if ($sources->count() !== count($manifest)) {
            throw new WorkUnavailable('source_revoked', 'A source is no longer available.');
        }
        $current = $previous = [];
        foreach ($sources as $source) {
            $dates = $manifest[$source->uuid];
            $prior = array_filter($dates, static fn ($day) => $day < $item->period_start, ARRAY_FILTER_USE_KEY);
            $current[] = $this->window($source, array_diff_key($dates, $prior));
            if ($prior) {
                $previous[] = $this->window($source, $prior);
            }
        }

        return [
            'start' => $item->period_start, 'end' => $item->period_end,
            'currency' => $hire->settings['currency'], 'sources' => $current,
            'previous' => $previous ? [
                'start' => $item->comparison_start,
                'end' => CarbonImmutable::parse($item->period_start)->subDay()->toDateString(),
                'sources' => $previous,
            ] : null,
        ];
    }

    private function window(AgentSource $source, array $dates): array
    {
        // Sixty-two days of provider data can mean 310,000 transactions.
        // Decode a day at a time. The other feeds contain at most one
        // performance row per day or a single day of website events.
        $days = $this->rows($source, $dates);

        return $source->only(['name', 'kind', 'uuid']) + [
            'days' => $source->kind === 'provider' ? $days : iterator_to_array($days),
        ];
    }

    private function rows(AgentSource $source, array $dates): \Generator
    {
        $days = $source->days()->where('customer_id', $source->customer_id)->whereIn('id', array_values($dates))
            ->orderBy('day')->lazy(7);
        foreach ($days as $snapshot) {
            if (($dates[$snapshot->day] ?? null) !== $snapshot->id) {
                throw new WorkUnavailable('invalid_inputs', 'A source day does not match this request.');
            }
            yield $snapshot->day => $snapshot->rows;
            unset($dates[$snapshot->day]);
        }
        if ($dates) {
            throw new WorkUnavailable('missing_days', 'A source version is no longer available.');
        }
    }
}
