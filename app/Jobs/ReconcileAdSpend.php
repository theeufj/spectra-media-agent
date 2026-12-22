<?php

namespace App\Jobs;

use App\Models\AdSpendCredit;
use App\Models\AdSpendTransaction;
use App\Models\Customer;
use App\Models\GoogleAdsPerformanceData;
use App\Models\User;
use App\Notifications\AdSpendReconciliationAlert;
use App\Services\Billing\BillablePerformance;
use App\Services\Campaigns\CampaignResourceInventory;
use App\Services\Campaigns\GoogleCampaignResources;
use App\Services\GoogleAds\CommonServices\ReadDailyCampaignPerformance;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Weekly ad-spend reconciliation (BILL-7).
 *
 * Compares each customer's cumulative platform ad spend against the credit-ledger
 * deductions over a trailing window and alerts admins when they diverge beyond
 * tolerance. A human reviews any divergence because providers can restate
 * spend. Only legacy deductions without a billed date use the worker's day.
 */
class ReconcileAdSpend implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Trailing window length in days. */
    private const WINDOW_DAYS = 7;

    /** Alert only when the gap exceeds BOTH an absolute floor and a relative share. */
    private const ABS_THRESHOLD = 5.0;

    private const REL_THRESHOLD = 0.10;

    public function handle(): void
    {
        // Spend days that are finalised and already billed: [now-8, now-2].
        $spendStart = now()->subDays(self::WINDOW_DAYS + 1)->toDateString();
        $spendEnd = now()->subDays(2)->toDateString();
        $windowLabel = "{$spendStart} to {$spendEnd}";

        $discrepancies = [];

        Customer::advertising()->whereHas('adSpendCredit')
            ->with('adSpendCredit')
            ->chunkById(100, function ($customers) use ($spendStart, $spendEnd, &$discrepancies) {
                foreach ($customers as $customer) {
                    try {
                        if ($customer->service_type === 'setup_only') {
                            continue;
                        }
                        $campaigns = $customer->campaigns()->with('strategies')->get();
                        $customer->setRelation('campaigns', $campaigns);
                        if ($campaigns->isEmpty()) {
                            continue;
                        }

                        $platformSpend = $this->platformSpend($customer, $campaigns, $spendStart, $spendEnd);
                        $deductions = $this->deductions($customer->adSpendCredit, $spendStart, $spendEnd);

                        // Nothing happened either side — not a discrepancy worth flagging.
                        if ($platformSpend <= 0 && $deductions <= 0) {
                            continue;
                        }

                        $discrepancy = abs($platformSpend - $deductions);
                        $basis = max($platformSpend, $deductions);
                        $relative = $basis > 0 ? $discrepancy / $basis : 0.0;

                        if ($discrepancy > self::ABS_THRESHOLD && $relative > self::REL_THRESHOLD) {
                            $entry = [
                                'customer_id' => $customer->id,
                                'customer' => $customer->name,
                                'currency' => $customer->adSpendCredit->currency ?? $customer->billingCurrency(),
                                'platform_spend' => round($platformSpend, 2),
                                'deductions' => round($deductions, 2),
                                'discrepancy' => round($discrepancy, 2),
                                'relative' => round($relative, 4),
                            ];
                            $discrepancies[] = $entry;

                            Log::error('ReconcileAdSpend: discrepancy detected', $entry);
                        }
                    } catch (\Throwable $e) {
                        report($e);
                        Log::error('ReconcileAdSpend: customer failed', ['customer_id' => $customer->id, 'error' => $e->getMessage()]);
                    }
                }
            });

        Log::info('ReconcileAdSpend: completed', [
            'window' => $windowLabel,
            'discrepancies' => count($discrepancies),
        ]);

        if (! empty($discrepancies)) {
            $admins = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->get();
            foreach ($admins as $admin) {
                $admin->notify(new AdSpendReconciliationAlert($discrepancies, $windowLabel));
            }
        }
    }

    /**
     * Fetch an independent Google total for all known placements in this
     * account. Retain historical local spend for campaigns without a Google ID.
     */
    private function platformSpend(Customer $customer, $campaigns, string $start, string $end): float
    {
        $resources = [];
        $historical = [];
        foreach ($campaigns as $campaign) {
            $campaign->setRelation('customer', $customer);
            $scoped = $campaign->strategies->contains(fn ($s) => ($s->launch_intent['version'] ?? 1) === 2
                && CampaignResourceInventory::platform($s) === 'google');
            if (! $scoped && $customer->isSelfFundedAds()) {
                continue;
            }
            $google = GoogleCampaignResources::inspect($campaign);
            if ($google['errors'] !== []) {
                throw new \RuntimeException(implode(' ', $google['errors']));
            }
            if ($google['entries'] === []) {
                $historical[] = $campaign->id;
            }
            foreach ($google['entries'] as $entry) {
                $strategy = $campaign->strategies->firstWhere('id', $entry['strategy_id']);
                if (! $strategy && $scoped) {
                    continue;
                }
                $funding = $strategy?->launch_intent['funding'] ?? [];
                $managed = ($strategy?->launch_intent['version'] ?? 1) === 2
                    ? ($funding['payer'] ?? '') === 'agency' && ($funding['account'] ?? '') === $entry['account_id']
                        && ($funding['currency'] ?? '') === $customer->billingCurrency()
                    : ! $customer->isSelfFundedAds();
                if ($managed) {
                    $resources[$entry['resource_name']] = $entry['resource_name'];
                }
            }
        }

        $total = 0;
        if ($resources !== []) {
            $micros = app(ReadDailyCampaignPerformance::class, ['customer' => $customer])
                ->windowMicros($customer->cleanGoogleCustomerId(), array_values($resources), $start, $end);
            $total = intdiv(abs($micros) + 5000, 10000) * ($micros < 0 ? -1 : 1);
        }
        foreach (AdSpendCredit::PLATFORM_SPEND_MODELS as $label => $model) {
            $ids = $model === GoogleAdsPerformanceData::class ? $historical : $campaigns->modelKeys();
            $total += (int) round(app(BillablePerformance::class)->query($customer, $label)->whereIn('campaign_id', $ids)
                ->whereBetween('date', [$start, $end])->sum('cost') * 100);
        }

        return $total / 100;
    }

    /** Sum absolute deductions from the credit ledger over the window. */
    private function deductions(?AdSpendCredit $credit, $start, $end): float
    {
        if (! $credit) {
            return 0.0;
        }

        return (float) abs(
            AdSpendTransaction::where('ad_spend_credit_id', $credit->id)
                ->where('type', 'deduction')
                ->where(function ($query) use ($start, $end) {
                    $query->whereBetween('billed_for', [$start, $end])
                        ->orWhere(fn ($legacy) => $legacy->whereNull('billed_for')->whereBetween('created_at', [\Carbon\Carbon::parse($start)->addDay()->startOfDay(), \Carbon\Carbon::parse($end)->addDay()->endOfDay()]));
                })
                ->sum('amount')
        );
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('ReconcileAdSpend failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
