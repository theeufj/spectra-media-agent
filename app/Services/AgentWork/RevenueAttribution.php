<?php

namespace App\Services\AgentWork;

use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Analysis\RevenueJourney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Selected sources only. The caller supplies the UUIDs from the owner's grant, never from a prompt. */
final readonly class RevenueAttribution
{
    public function __construct(private AgentCatalogue $catalogue) {}

    /** @param list<string> $sourceUuids */
    public function report(Customer $business, array $sourceUuids, string $start, string $end, ?AgentWorkItem $item = null): array
    {
        $this->catalogue->requireEnabled($business->id);
        if ($business->is_sandbox || Validator::make(compact('sourceUuids', 'start', 'end'), [
            'sourceUuids' => 'required|array|list|min:1|max:22',
            'sourceUuids.*' => 'required|string|uuid|distinct:ignore_case',
            'start' => 'required|date_format:Y-m-d|after_or_equal:1970-01-01',
            'end' => 'required|date_format:Y-m-d|after_or_equal:start|before:'.now($business->timezone ?: 'UTC')->toDateString(),
        ])->fails() || ($days = 1 + (int) CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end))) > 31) {
            throw new WorkUnavailable('feed_window', 'Choose active sources and up to 31 closed business days.');
        }

        // Pin the exact immutable rows and the scope affected by later corrections under the writer's locks.
        [$sources, $manifest] = DB::transaction(function () use ($business, $sourceUuids, $start, $end, $item) {
            $sources = AgentSource::forCustomer($business)->whereIn('uuid', $sourceUuids)->whereNull('revoked_at')
                ->orderBy('id')->lockForUpdate()->get(['id', 'uuid', 'kind', 'currency'])->keyBy('id');
            if ($sources->count() !== count($sourceUuids) || $sources->pluck('currency')->unique()->count() !== 1
                || $sources->where('kind', 'provider')->count() > 1 || $sources->where('kind', 'website')->count() > 1
                || $sources->where('kind', 'performance')->count() > 20) {
                throw new WorkUnavailable('feed_selection', 'Choose up to one active sales feed, one events feed and 20 advertising feeds for this business, in one currency.');
            }
            $manifest = AgentSourceDay::forCustomer($business)->whereIn('agent_source_id', $sources->keys())
                ->whereBetween('day', [$start, $end])->selectRaw('DISTINCT ON (agent_source_id, day) id, agent_source_id, day')
                ->orderBy('agent_source_id')->orderBy('day')->orderByDesc('revision')->get();
            if ($item) {
                $window = ['start' => $start, 'end' => $end, 'sources' => $sources->pluck('uuid')->all()];
                $pinned = AgentWorkItem::forCustomer($business)->whereKey($item->id)->where('status', 'running')
                    ->where('agent_hire_id', $item->agent_hire_id)->where('scope_version', $item->scope_version)
                    ->where('attempts', $item->attempts)->whereNull('period_end')
                    ->update(['source_versions' => ['feeds' => $window]]);
                if (! $pinned) {
                    throw new WorkUnavailable('feed_request', 'The report request changed. Start a new report.');
                }
            }

            return [$sources, $manifest];
        });

        $available = [];
        $missing = [];
        foreach (['provider', 'website', 'performance'] as $kind) {
            $group = $sources->where('kind', $kind);
            $gap = $group->count() * $days - $manifest->whereIn('agent_source_id', $group->keys())->count();
            $available[$kind] = $group->isNotEmpty() && ! $gap;
            if ($gap) {
                $missing[$kind] = $gap;
            }
        }

        $journey = new RevenueJourney($available);
        $ids = $manifest->whereIn('agent_source_id', $sources->whereIn('kind', array_keys(array_filter($available)))->keys())->pluck('id');
        $events = $sources->firstWhere('kind', 'website')?->id;
        // Stream a few snapshots at once, avoiding materialising 31 full days in memory.
        $rows = AgentSourceDay::forCustomer($business)->whereIn('id', $ids)->orderBy('day')
            ->orderByRaw('case when agent_source_id = ? then 0 else 1 end', [$events])->orderBy('id')->lazy(5);
        foreach ($rows as $snapshot) {
            foreach ($snapshot->rows as $row) {
                $journey->add($snapshot->day, $sources[$snapshot->agent_source_id]->kind, $row);
            }
        }
        if (AgentSource::forCustomer($business)->whereIn('id', $sources->keys())->whereNull('revoked_at')->count() !== $sources->count()) {
            throw new WorkUnavailable('source_revoked', 'A selected feed is no longer available.');
        }

        $currency = $sources->first()->currency;
        $result = $journey->result();
        $selected = array_fill_keys($sources->pluck('kind')->all(), true);
        $summary = ["{$start} to {$end}."];
        if (isset($selected['website'])) {
            $summary[] = 'Each anonymous reference counts once per stage.';
        }
        if (isset($selected['provider'])) {
            $summary[] = 'Net sales reflect confirmed orders less cumulative refunds.';
            if (isset($selected['website'])) {
                $summary[] = 'Order tags take priority over the first tagged website event for the same reference in this period.';
            }
        }
        if (isset($selected['performance'])) {
            $summary[] = 'Platform conversions are estimates and can overlap across accounts.';
        }

        return $result + compact('start', 'end', 'currency') + [
            'complete' => ! $missing,
            'selected' => $selected, 'missing' => $missing,
            'title' => 'Revenue attribution',
            'summary' => implode(' ', $summary),
            'metrics' => $this->metrics($result['totals'], $currency, $selected),
            'findings' => $this->findings($result, $currency, $missing),
        ];
    }

    private function metrics(array $totals, string $currency, array $selected): array
    {
        $counts = $amounts = $metrics = [];
        if (isset($selected['website'])) {
            $counts += ['enquiries' => 'Enquiries', 'bookings' => 'Bookings'];
        }
        if (isset($selected['provider'])) {
            $counts['orders'] = 'Confirmed orders';
            if (isset($selected['website'])) {
                $counts += ['linked_enquiries' => 'Orders linked to enquiries', 'linked_bookings' => 'Orders linked to bookings'];
            }
            $amounts += ['gross_cents' => 'Gross sales', 'refunded_cents' => 'Refunds', 'net_cents' => 'Net sales',
                'unattributed_cents' => 'Net sales without a source'];
        }
        if (isset($selected['performance'])) {
            $counts += ['clicks' => 'Ad clicks', 'impressions' => 'Ad impressions'];
            $amounts['spend_cents'] = 'Ad spend';
            if (isset($selected['provider'])) {
                $amounts['matched_cents'] = 'Net sales matched to spend';
            }
        }
        foreach ($counts as $key => $label) {
            $metrics[] = ['label' => $label, 'value' => isset($totals[$key]) ? number_format($totals[$key]) : 'Unknown'];
        }
        foreach ($amounts as $key => $label) {
            $metrics[] = ['label' => $label, 'value' => self::money($currency, $totals[$key])];
        }
        if (isset($selected['performance'], $selected['provider'])) {
            $metrics[] = ['label' => 'Matched ROAS', 'value' => isset($totals['roas']) ? $totals['roas'].'×' : 'Unknown'];
        }
        if (isset($selected['performance'])) {
            $metrics[] = ['label' => 'Platform conversions', 'value' => isset($totals['conversions']) ? (string) $totals['conversions'] : 'Unknown'];
        }

        return $metrics;
    }

    private static function money(string $currency, ?int $value): string
    {
        return isset($value) ? $currency.' '.PerformanceWindow::money($value) : 'Unknown';
    }

    private function findings(array $result, string $currency, array $missing): array
    {
        $totals = $result['totals'];
        $findings = [];
        if ($missing) {
            $gaps = array_map(static fn ($key, $count) => "{$count} {$key}", array_keys($missing), array_values($missing));
            $findings[] = ['severity' => 'warning', 'title' => 'Missing source days', 'detail' => implode(', ', $gaps).' source days missing. Totals for each affected feed type are unknown.',
                'recommendation' => 'Supply the missing snapshots. Only send empty days for verified zero activity.'];
        }
        if ($totals['unattributed_cents'] > 0) {
            $findings[] = ['severity' => 'warning', 'title' => 'Orders without an acquisition source',
                'detail' => self::money($currency, $totals['unattributed_cents']).' in net sales could not be assigned to a source.',
                'recommendation' => 'Pass an anonymous reference from the enquiry to the confirmed order and preserve source and campaign codes.'];
        }
        if ($totals['untagged_spend_cents'] > 0) {
            $findings[] = ['severity' => 'warning', 'title' => 'Ad spend without a source',
                'detail' => self::money($currency, $totals['untagged_spend_cents']).' in ad costs cannot be linked to sales.',
                'recommendation' => 'Send the same source and campaign codes on costs and orders.'];
        }
        if ($totals['matched_cents'] !== null && $totals['net_cents'] > $totals['matched_cents'] + $totals['unattributed_cents']) {
            $findings[] = ['severity' => 'info', 'title' => 'Tagged sales without matching spend',
                'detail' => self::money($currency, $totals['net_cents'] - $totals['matched_cents'] - $totals['unattributed_cents']).' in net sales had no matching positive spend.',
                'recommendation' => 'Check the period and campaign tags. Organic sources may have no advertising cost.'];
        }
        if ($totals['linked_enquiries'] !== null && $totals['enquiries'] > $totals['linked_enquiries']) {
            $difference = $totals['enquiries'] - $totals['linked_enquiries'];
            $findings[] = ['severity' => 'info', 'title' => 'Check enquiries without a confirmed order',
                'detail' => "{$difference} of {$totals['enquiries']} enquiries had no linked order during the period. Later sales may fall outside this window.",
                'recommendation' => 'Check references and the typical sales cycle before treating these enquiries as lost.'];
        }
        if ($totals['matched_cents'] !== null) {
            $findings[] = ['severity' => 'info', 'title' => 'What counts towards matched ROAS',
                'detail' => 'Only net sales with the same source and campaign code as positive spend count towards return. Divide these by all selected ad costs.',
                'recommendation' => 'Check missing tags and late orders before changing budgets. A match does not establish causation.'];
        }
        foreach (array_slice($result['campaigns'], 0, 5) as $row) {
            $title = $row['source'] ?? 'Unattributed';
            if ($row['campaign_id'] !== null) {
                $title .= ' · '.$row['campaign_id'];
            }
            $activity = [];
            if (isset($row['spend_cents'])) {
                $activity[] = 'Ad spend '.self::money($currency, $row['spend_cents']);
            }
            if (isset($row['net_cents'])) {
                $activity[] = 'Net sales '.self::money($currency, $row['net_cents']);
            }
            if (isset($row['matched_cents'])) {
                $activity[] = 'Matched ROAS '.(isset($row['roas']) ? $row['roas'].'×' : 'unknown');
            }
            foreach (['clicks' => 'clicks', 'conversions' => 'platform conversions', 'enquiries' => 'enquiries',
                'bookings' => 'bookings', 'orders' => 'confirmed orders'] as $key => $label) {
                if (isset($row[$key])) {
                    $activity[] = $row[$key].' '.$label;
                }
            }
            $findings[] = ['severity' => 'info', 'title' => $title,
                'detail' => implode(' · ', $activity),
                'recommendation' => ''];
        }

        return $findings;
    }
}
