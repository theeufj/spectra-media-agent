<?php

namespace App\Jobs;

use App\Models\AdSpendCredit;
use App\Models\Customer;
use App\Notifications\CriticalAgentAlert;
use App\Services\AdSpendBillingService;
use Carbon\CarbonPeriod;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ProcessDailyAdSpendBilling
 *
 * Scheduled job that runs daily to:
 * 1. Calculate actual ad spend from yesterday for each customer
 * 2. Deduct from their credit balance
 * 3. Auto-replenish if balance is low
 * 4. Handle failed payments with grace period → pause flow
 *
 * Each customer is billed through their last closed local day.
 */
class ProcessDailyAdSpendBilling implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const OPEN_STATUSES = ['pending', 'failed', 'processing', 'awaiting_payment'];

    private array $leaseTokens = [];

    public int $tries = 3;

    public int $backoff = 300; // 5 minutes between retries

    /**
     * Execute the job.
     */
    public function handle(AdSpendBillingService $billingService): void
    {
        Log::info('ProcessDailyAdSpendBilling: Starting daily billing run');

        $results = [
            'processed' => 0,
            'successful' => 0,
            'failed' => 0,
            'skipped' => 0,
            'total_spend' => 0,
        ];

        // Bill every customer with a credit account that either has a running campaign
        // OR whose credit is in a paused/failed/grace state — the latter would otherwise
        // never reach the recovery path once their campaigns are paused (they have no
        // 'active' campaigns left), stranding them permanently. (BILL-2)
        $recoverableStatuses = [
            AdSpendCredit::PAYMENT_PAUSED,
            AdSpendCredit::PAYMENT_FAILED,
            AdSpendCredit::PAYMENT_GRACE_PERIOD,
        ];

        // Selection has to follow the platform, not our lifecycle field.
        //
        // A campaign spends money because Google says ENABLED, not because our
        // `status` column says active. Those two drifted (BILL-8) and this query
        // only looked at the local one, so a campaign live on the platform but
        // not locally active spent without ever being billed — silently, because
        // finding nobody to bill looks exactly like having nobody to bill.
        app(\App\Services\Billing\LaunchFunding::class)->reopenAmendedSpend();
        $customers = $this->eligibleCustomers($recoverableStatuses);

        // The unique customer/spend_date key keeps a retry from settling
        // the same spend twice, including when several dates finish in one run.
        $technicalFailures = 0;

        foreach ($customers as $customer) {
            // An account linked after prepayment may still have a credit row.
            $credit = $customer->getRelation('adSpendCredit');
            if (! $credit instanceof AdSpendCredit || ! $this->hasManagedSpend($customer)) {
                $results['skipped']++;

                continue;
            }
            $timezone = $customer->timezone ?: config('app.timezone');
            try {
                $latestDate = now()->setTimezone($timezone)->subDay()->toDateString();
            } catch (\Throwable $e) {
                report($e);
                $latestDate = now()->subDay()->toDateString();
            }
            // Persist every closed day before a cooldown, decline or worker exit
            // can postpone it. A later run can then resume from the oldest day.
            $runs = DB::table('ad_spend_billing_runs')->where('customer_id', $customer->id)
                ->when($credit->created_at, fn ($q, $created) => $q->where('created_at', '>=', $created))
                ->where('spend_date', '<=', $latestDate);
            $this->queueMissingSpendDates($customer, $latestDate, clone $runs);
            if ((clone $runs)->where('status', 'awaiting_payment')->where('updated_at', '>', now()->subHours(20))->exists()) {
                $results['skipped']++;

                continue;
            }
            $dates = $runs->whereIn('status', self::OPEN_STATUSES)->orderBy('spend_date')->pluck('spend_date');
            if ($dates->isEmpty()) {
                $results['skipped']++;

                continue;
            }
            foreach ($dates as $billingDate) {
                if (! $this->claimBilling($customer, $billingDate, queued: true)) {
                    $results['skipped']++;

                    // Another worker owns the oldest day. Do not bypass its
                    // lease and attempt a second payment for the same customer.
                    break;
                }

                // Queue workers have no session, so the exception reporter cannot
                // work out who a failure belongs to. Say so explicitly for the
                // duration of this customer's billing.
                Context::add('customer_id', $customer->id);

                try {
                    $result = $billingService->processBillingForDate($customer, $billingDate);

                    $results['processed']++;

                    if ($result['success']) {
                        $results['successful']++;
                        $results['total_spend'] += $result['actual_spend'];
                        $this->finishBilling($customer, $billingDate);
                    } else {
                        $results['failed']++;

                        if (($result['action_taken'] ?? null) === AdSpendBillingService::ACTION_ERROR) {
                            $technicalFailures++;
                            $this->releaseBilling($customer, $billingDate);
                        } else {
                            // Allow the grace period to run before retrying a decline.
                            $this->settlement($customer, $billingDate)->update([
                                'status' => 'awaiting_payment', 'lease_expires_at' => null, 'updated_at' => now(),
                            ]);
                        }
                        break;
                    }
                    Log::info('ProcessDailyAdSpendBilling: Processed customer', [
                        'customer_id' => $customer->id,
                        'result' => $result,
                    ]);

                } catch (\Throwable $e) {
                    // \Throwable, not \Exception. The claim is taken before this try,
                    // so an \Error escaping the guard aborted the rest of the run and
                    // left this customer claimed but unbilled — skipped on retry, and
                    // therefore never billed for that day at all.
                    //
                    // Surface in the admin exception dashboard; the batch continues.
                    report($e);
                    $results['failed']++;

                    // Unexpected failure — release the claim so a retry reprocesses this customer.
                    $technicalFailures++;
                    $this->releaseBilling($customer, $billingDate);

                    Log::error('ProcessDailyAdSpendBilling: Customer billing failed', [
                        'customer_id' => $customer->id,
                        'error' => $e->getMessage(),
                    ]);
                    break;
                } finally {
                    Context::forget('customer_id');
                }
            }

        }

        Log::info('ProcessDailyAdSpendBilling: Completed daily billing run', $results);

        // Surface partial failures — per-customer errors are caught above, so onFailure()
        // would otherwise never fire and a customer failing every day would go unnoticed.
        if ($results['failed'] > 0) {
            Log::error('ProcessDailyAdSpendBilling: Completed with failures', $results);
        }

        // Billing nobody is only good news if there was nobody to bill.
        //
        // This job ran clean every morning for a week while spend accumulated
        // unbilled, because a run that deducts nothing logs the same INFO line
        // as a run that deducts everything. The weekly reconciliation eventually
        // caught it; by then seven days had passed.
        $this->alertIfIdleWhileSpending($results);
        if ($technicalFailures > 0) {
            throw new \RuntimeException("{$technicalFailures} billing settlement(s) require retry.");
        }
    }

    private function hasManagedSpend(Customer $customer): bool
    {
        if ($customer->service_type === 'setup_only') {
            return false;
        }

        // Linking a self-funded Google account does not transfer a managed
        // Meta campaign or an independently funded placement to that payer.
        return ! $customer->isSelfFundedAds() || $customer->campaigns()->where(fn ($q) => $q
            ->whereNotNull('facebook_ads_campaign_id')
            ->orWhereNotNull('linkedin_campaign_id')
            ->orWhereNotNull('microsoft_ads_campaign_id')
            ->orWhereHas('strategies', fn ($s) => $s->whereNotNull('facebook_campaign_id')
                ->orWhere('launch_intent->funding->payer', 'agency')))->exists();
    }

    /**
     * Repair gaps only within this credit account's dated settlement history.
     * Legacy billing_date values described the worker's day, not the spend day.
     * A first run starts with the latest closed day, never a historical sweep.
     */
    private function queueMissingSpendDates(Customer $customer, string $latestDate, \Illuminate\Database\Query\Builder $runs): void
    {
        $known = $runs->where('status', '!=', 'legacy')
            ->orderBy('spend_date')->pluck('spend_date');

        $first = $known->first() ?? $latestDate;
        $existing = $known->flip();
        $missing = [];
        foreach (CarbonPeriod::create($first, $latestDate) as $date) {
            $day = $date->toDateString();
            if (! $existing->has($day)) {
                $missing[] = $this->pendingRun($customer, $day);
            }
        }
        foreach (array_chunk($missing, 250) as $rows) {
            DB::table('ad_spend_billing_runs')->insertOrIgnore($rows);
        }
    }

    private function pendingRun(Customer $customer, string $day): array
    {
        return [
            'customer_id' => $customer->id, 'billing_date' => $day,
            'spend_date' => $day, 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /**
     * Claim this customer's billing for the day. False if someone already holds it.
     *
     * insertOrIgnore leans on the unique index, so two workers racing for the
     * same customer resolve in the database rather than in application code.
     */
    private function claimBilling(Customer $customer, string $billingDate, bool $queued = false): bool
    {
        if (! $queued) {
            DB::table('ad_spend_billing_runs')->insertOrIgnore($this->pendingRun($customer, $billingDate));
        }
        $token = (string) \Illuminate\Support\Str::uuid();
        $claimed = DB::table('ad_spend_billing_runs')
            ->where('customer_id', $customer->id)->where('spend_date', $billingDate)
            ->where(function ($query) {
                $query->whereIn('status', ['pending', 'failed'])
                    ->orWhere(fn ($q) => $q->where('status', 'awaiting_payment')->where('updated_at', '<=', now()->subHours(20)))
                    ->orWhere(fn ($q) => $q->where('status', 'processing')->where('lease_expires_at', '<=', now()));
            })->update([
                'status' => 'processing', 'lease_token' => $token,
                'lease_expires_at' => now()->addMinutes(30),
                'attempts' => DB::raw('attempts + 1'), 'updated_at' => now(),
            ]) > 0;
        if ($claimed) {
            $this->leaseTokens[$customer->id.':'.$billingDate] = $token;
        }

        return $claimed;
    }

    private function releaseBilling(Customer $customer, string $billingDate): void
    {
        $this->settlement($customer, $billingDate)->update([
            'status' => 'failed', 'lease_expires_at' => null, 'updated_at' => now(),
        ]);
    }

    private function finishBilling(Customer $customer, string $billingDate): void
    {
        $this->settlement($customer, $billingDate)->update([
            'status' => 'completed', 'completed_at' => now(), 'lease_expires_at' => null, 'updated_at' => now(),
        ]);
    }

    private function settlement(Customer $customer, string $billingDate): \Illuminate\Database\Query\Builder
    {
        return DB::table('ad_spend_billing_runs')->where('customer_id', $customer->id)
            ->where('spend_date', $billingDate)
            ->where('lease_token', $this->leaseTokens[$customer->id.':'.$billingDate] ?? 'not-owned');
    }

    /**
     * Customers whose ad spend should be deducted today.
     *
     * @param  list<string>  $recoverableStatuses
     * @return \Illuminate\Database\Eloquent\Collection<int, Customer>
     */
    private function eligibleCustomers(array $recoverableStatuses): \Illuminate\Database\Eloquent\Collection
    {
        return Customer::advertising()->whereHas('adSpendCredit')
            ->where(function ($query) use ($recoverableStatuses) {
                $query->whereExists(fn ($pending) => $pending->selectRaw('1')->from('ad_spend_billing_runs')->whereColumn('customer_id', 'customers.id')->whereIn('status', self::OPEN_STATUSES))
                    ->orWhereExists(fn ($reserve) => $reserve->selectRaw('1')->from('launch_funding_reservations')
                        ->whereColumn('launch_funding_reservations.customer_id', 'customers.id')->where('payer', 'agency')
                        ->where('status', 'held')->where('held_cents', '>', 0))
                    ->orWhereHas('campaigns', function ($q) {
                        $q->where('status', 'active')
                            ->orWhere('platform_status', 'ENABLED');
                    })
                    ->orWhereHas('adSpendCredit', function ($q) use ($recoverableStatuses) {
                        $q->whereIn('payment_status', $recoverableStatuses);
                    });
            })
            ->with(['adSpendCredit', 'campaigns'])
            ->get();
    }

    /**
     * Warn when the run billed nobody but campaigns were live enough to spend.
     *
     * @param  array<string, int|float>  $results
     */
    private function alertIfIdleWhileSpending(array $results): void
    {
        if ($results['processed'] > 0 || $results['skipped'] > 0) {
            return;
        }

        $couldHaveSpent = Customer::advertising()->whereHas('adSpendCredit')
            ->whereHas('campaigns', fn ($q) => $q->where('platform_status', 'ENABLED'))
            ->count();

        if ($couldHaveSpent === 0) {
            return;
        }

        Log::error('ProcessDailyAdSpendBilling: billed nobody while campaigns were live', [
            'customers_with_live_campaigns' => $couldHaveSpent,
            'results' => $results,
        ]);

        CriticalAgentAlert::deliver(
            'billing',
            'Daily ad spend billing deducted nothing while campaigns were live',
            "The daily billing run processed no customers, but {$couldHaveSpent} customer(s) with a credit account "
                .'have campaigns enabled on the platform. Spend is accruing that is not being deducted.',
            ['results' => $results, 'customers_with_live_campaigns' => $couldHaveSpent],
            \App\Models\NotificationTemplate::RECIPIENTS_ADMINS
        );
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessDailyAdSpendBilling failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
