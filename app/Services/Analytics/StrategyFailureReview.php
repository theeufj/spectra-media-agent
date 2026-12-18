<?php

namespace App\Services\Analytics;

use App\Models\Campaign;
use App\Models\Strategy;
use App\Services\Observatory\AgentTrace;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Classify account readiness without modifying or retrying any failed generation.
 * Expired, untouched drafts stay in the history only while newer delivery is confirmed.
 */
final class StrategyFailureReview
{
    private const DRAFT_IDLE_DAYS = 14;

    private const MAX_PLACEMENT_AGE_HOURS = 3;

    /** @return array{historical: int, outstanding: int} */
    public function reviewCustomer(int $customerId): array
    {
        return $this->record($this->forCustomers([$customerId])[$customerId] ?? []);
    }

    /**
     * One query for the whole batch. Never load generation errors or advertising copy.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{campaign_id: int, status: string, until: ?string, observed: ?array}>>
     */
    public function forCustomers(array $ids): array
    {
        if (! $ids) {
            return [];
        }

        $newer = DB::table('campaigns as live')
            ->whereColumn('live.customer_id', 'draft.customer_id')
            ->whereColumn('live.created_at', '>', 'draft.updated_at')
            ->where('live.status', 'active')
            ->where('live.platform_status', 'ENABLED')
            ->whereIn('live.primary_status', Campaign::SERVING_PRIMARY_STATUSES)
            ->whereNull('live.strategy_generation_error')
            ->whereNull('live.spend_safety_hold')
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('strategies')
                ->whereColumn('campaign_id', 'live.id')
                ->whereIn('deployment_status', Strategy::DEPLOYED_STATUSES)
                ->whereNull('deployment_error'))
            ->whereRaw("lower(draft.status) = 'draft'")
            ->where('draft.updated_at', '<=', now()->subDays(self::DRAFT_IDLE_DAYS))
            ->whereNull(['draft.primary_status', 'draft.platform_status', 'draft.pending_admin_deployment_at',
                'draft.google_ads_campaign_id', 'draft.facebook_ads_campaign_id', 'draft.microsoft_ads_campaign_id',
                'draft.linkedin_campaign_id', 'draft.spend_safety_hold'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('strategies')->whereColumn('campaign_id', 'draft.id'))
            ->orderByDesc('live.created_at')->orderByDesc('live.id')->limit(1)
            ->select(['live.id as serving_id', 'live.primary_status', 'live.end_date as serving_until',
                'live.placement_statuses->checked_at as checked_at']);

        $rows = DB::table('campaigns as draft')
            ->join('customers', 'customers.id', '=', 'draft.customer_id')
            ->whereIn('draft.customer_id', $ids)
            ->whereNull('customers.deleted_at')->where('customers.is_sandbox', false)
            ->whereNotNull('draft.strategy_generation_error')
            ->leftJoinLateral($newer, 'newer')
            ->orderBy('draft.id')
            ->get(['draft.id', 'draft.status', 'draft.customer_id', 'draft.end_date', 'customers.timezone', 'newer.*']);

        $failures = [];
        foreach ($rows as $row) {
            $failures[$row->customer_id][] = [
                'campaign_id' => $row->id, 'status' => $row->status, 'until' => $row->end_date,
                'observed' => $this->servingEvidence($row),
            ];
        }

        return $failures;
    }

    private function servingEvidence(object $row): ?array
    {
        // Spend checks can advance last_checked_at without checking delivery. Use
        // the hourly placement monitor's own timestamp with its three-hour grace.
        if (! $row->serving_id || ! $row->end_date || ! $row->checked_at) {
            return null;
        }
        try {
            $today = now($row->timezone ?: config('app.timezone'))->toDateString();
            $checked = CarbonImmutable::createFromFormat(DateTimeInterface::ATOM, $row->checked_at);
        } catch (\Throwable) {
            return null;
        }
        if ($row->end_date >= $today || ($row->serving_until && $row->serving_until < $today)
            || ! $checked || $checked->toIso8601String() !== $row->checked_at
            || $checked->isFuture() || $checked->lt(now()->subHours(self::MAX_PLACEMENT_AGE_HOURS))) {
            return null;
        }

        return ['campaign_id' => $row->serving_id, 'status' => $row->primary_status, 'checked_at' => $checked->toIso8601String()];
    }

    /** @return array{historical: int, outstanding: int} */
    public function record(array $failures): array
    {
        $counts = ['historical' => 0, 'outstanding' => 0];
        $trace = app(AgentTrace::class);
        foreach ($failures as $failure) {
            $historical = $failure['observed'] !== null;
            $counts[$historical ? 'historical' : 'outstanding']++;
            $trace->step('strategy_generation', $historical ? 'historical' : 'attention', [
                'issue_code' => 'strategy_failed',
                'reason' => $historical ? 'expired_draft_newer_campaign_serving' : 'strategy_failed',
                'action' => $historical ? 'exclude_from_account_blockers' : 'retain_account_blocker',
                'status' => $failure['status'], 'until' => $failure['until'], 'observed' => $failure['observed'],
            ], $failure['campaign_id']);
        }

        return $counts;
    }
}
