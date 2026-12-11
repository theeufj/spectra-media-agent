<?php

namespace App\Services;

use App\Jobs\FetchGoogleAdsPerformanceData;
use App\Jobs\RetryBillingCampaignPauses;
use App\Mail\AdSpendCampaignsPaused;
use App\Mail\AdSpendCampaignsResumed;
use App\Mail\AdSpendLowBalance;
use App\Mail\AdSpendPaymentFailed;
use App\Mail\AdSpendPaymentWarning;
use App\Models\AdSpendCredit;
use App\Models\AdSpendTransaction;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Notification;
use App\Services\Agents\BudgetIntelligenceAgent;
use App\Services\Billing\AdSpendQuote;
use App\Services\Billing\BillingCampaignRecovery;
use App\Services\Campaigns\GoogleCampaignResources;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Cashier\Exceptions\IncompletePayment;
use Stripe\Exception\CardException;

/**
 * AdSpendBillingService
 *
 * Handles all ad spend billing logic:
 * - Initial credit capture on campaign creation
 * - Daily billing for actual ad spend
 * - Payment failure handling with grace periods
 * - Campaign pausing/resuming based on payment status
 *
 * BILLING FLOW:
 * 1. Campaign created → Charge 7 days estimated spend upfront
 * 2. Daily at midnight → Calculate actual spend, deduct from credit
 * 3. If credit < 3 days remaining → Auto-replenish from card
 * 4. If payment fails → Enter grace period (24h)
 * 5. If still failing after grace → Reduce budget 50%
 * 6. If failing after 48h → Pause all campaigns
 * 7. Payment recovered → Auto-resume campaigns
 */
class AdSpendBillingService
{
    /** @var list<array{strategy:int,resource:string,cents:int}> */
    private array $channelSpend = [];

    private ?string $spendDateOverride = null;

    public function processBillingForDate(Customer $customer, string $spendDate): array
    {
        $this->spendDateOverride = $spendDate;
        try {
            return $this->processDailyBilling($customer);
        } finally {
            $this->spendDateOverride = null;
        }
    }

    protected BudgetIntelligenceAgent $budgetAgent;

    public function __construct(?BudgetIntelligenceAgent $budgetAgent = null)
    {
        $this->budgetAgent = $budgetAgent ?? app(BudgetIntelligenceAgent::class);
    }

    /**
     * `action_taken` when the run ended in an exception rather than a declined
     * card. The daily job releases its billing claim on this value.
     *
     * processDailyBilling() catches everything and returns, so a Facebook
     * Insights timeout read as an ordinary success=false — indistinguishable
     * from the grace/pause flow, which deliberately keeps the claim. That day's
     * spend was then never deducted, and nothing re-bills a skipped day.
     */
    public const ACTION_ERROR = 'error';

    /**
     * Initialize credit account for a customer when they create their first campaign.
     *
     * $daysToCharge is what the setup modal showed the customer: a campaign
     * that only runs three days is quoted three days of runway. This used to be
     * hardcoded to 7 here while the caller read the posted value and used it
     * only for top-ups, so a first-time customer shown $150 was charged $350.
     */
    public function initializeCreditAccount(Customer $customer, float $dailyBudget, int $daysToCharge = 7): AdSpendCredit
    {
        // Serialize per-customer: without a DB unique constraint, two concurrent calls
        // (racing deploys, a double-clicked deploy button) would both see "no account",
        // both charge the card, and create duplicate credit rows. The lock makes the
        // check-charge-create sequence atomic. (BILL-3)
        $lock = Cache::lock("adspend_init:{$customer->id}", 60);

        try {
            $lock->block(20);

            // Re-read inside the lock — the relation accessor may be stale.
            $existing = $customer->adSpendCredit()->first();
            if ($existing) {
                return $existing;
            }

            // Calculate initial credit (the quoted number of days of estimated spend)
            $initialCredit = AdSpendCredit::calculateInitialCredit($dailyBudget, $daysToCharge);

            // Charge the customer's card for the initial credit
            $chargeResult = $this->chargeCustomer(
                $customer,
                $initialCredit,
                "Initial ad spend credit ({$daysToCharge} days)",
                $this->idempotencyKey('initial', $customer, 'setup', $initialCredit)
            );

            if (! $chargeResult['success']) {
                throw new \Exception('Failed to charge initial ad spend credit: '.$chargeResult['error']);
            }

            $credit = DB::transaction(function () use ($customer, $initialCredit, $daysToCharge, $chargeResult) {
                Customer::whereKey($customer->id)->lockForUpdate()->firstOrFail();
                if ($existing = $customer->adSpendCredit()->first()) {
                    return $existing;
                }
                // Create the credit account
                $credit = AdSpendCredit::create([
                    'customer_id' => $customer->id,
                    'initial_credit_amount' => $initialCredit,
                    'current_balance' => $initialCredit,
                    'currency' => $customer->billingCurrency(),
                    'status' => AdSpendCredit::STATUS_ACTIVE,
                    'payment_status' => AdSpendCredit::PAYMENT_CURRENT,
                    'last_successful_charge_at' => now(),
                    'stripe_payment_method_id' => $chargeResult['payment_method_id'] ?? null,
                ]);

                // Record the initial credit transaction
                $credit->transactions()->create([
                    'type' => AdSpendTransaction::TYPE_CREDIT,
                    'amount' => $initialCredit,
                    'balance_after' => $initialCredit,
                    'description' => "Initial ad spend credit ({$daysToCharge} days prepaid)",
                    'stripe_charge_id' => $chargeResult['charge_id'] ?? null,
                ]);

                return $credit;
            });

            Log::info('AdSpendBilling: Initialized credit account', [
                'customer_id' => $customer->id,
                'initial_credit' => $initialCredit,
                'days_to_charge' => $daysToCharge,
            ]);

            return $credit;
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * Process daily billing for a customer.
     * Called by the scheduled job each day.
     */
    public function processDailyBilling(Customer $customer): array
    {
        return Cache::lock("adspend-settlement:{$customer->id}", 600)->block(10,
            fn () => $this->settleDailyBilling($customer));
    }

    private function settleDailyBilling(Customer $customer): array
    {
        $result = [
            'customer_id' => $customer->id,
            'success' => false,
            'actual_spend' => 0,
            'action_taken' => null,
            'error' => null,
        ];

        try {
            // The daily batch loads customers before it acquires the lock.
            // Re-read inside it in case a payer has since cleared the hold.
            $credit = $customer->adSpendCredit()->first();

            if (! $credit) {
                $result['error'] = 'No credit account found';

                return $result;
            }

            // Keep trying unconfirmed stops even if the immediate retry job
            // exhausted its attempts or a later spend read fails.
            if ($credit->payment_status === AdSpendCredit::PAYMENT_PAUSED) {
                $this->pauseAllCampaigns($customer);
            }

            // Read every platform before moving money, including a paused
            // account's recovery charge. A failed read retries the whole date.
            $this->channelSpend = [];
            $actualSpend = $this->getActualAdSpend($customer);
            $result['actual_spend'] = $actualSpend;

            // If campaigns are already paused, check if we should try to recover
            if ($credit->payment_status === AdSpendCredit::PAYMENT_PAUSED) {
                $recovery = $this->attemptPaymentRecovery($customer, $credit);
                if (! $recovery['success']) {
                    return $recovery;
                }
                $credit->refresh();
            }

            // Subtract anything already taken for that same day.
            //
            // The idempotency marker upstream is per customer per *run* date, so
            // it does not stop a day being billed twice by two different paths.
            // A reconciliation catch-up settled 18 August at 21:53, then the
            // nightly run billed 18 August again the next morning — 246.56 taken
            // for 207.70 of spend, balance to zero, account into grace period,
            // while the campaign kept running.
            $alreadyDeducted = $this->deductionsFor($credit, $this->billingDate($customer));

            if ($alreadyDeducted > 0) {
                $actualSpend = round($actualSpend - $alreadyDeducted, 2);
                $result['actual_spend'] = $actualSpend;

                Log::info('AdSpendBilling: part of this day was already deducted', [
                    'customer_id' => $customer->id,
                    'billing_date' => $this->billingDate($customer),
                    'already_deducted' => $alreadyDeducted,
                    'remaining' => $actualSpend,
                ]);
            }

            if ($actualSpend <= 0) {
                $this->consumeChannelHolds($customer);
                $result['success'] = true;
                $result['action_taken'] = 'No spend to bill';

                return $result;
            }

            $billingDate = $this->billingDate($customer);

            // deduct() re-reads the balance under lock and refuses rather than
            // overdraw, so its return value is the only reliable statement that
            // money moved. All three call sites here discarded it and reported
            // success regardless — so a refusal logged "Deducted from credit
            // balance" while taking nothing, and the day is never retried
            // because the run is already claimed.
            //
            // Calling deduct() directly also removes the unlocked
            // `current_balance >= $actualSpend` pre-check, which was reading a
            // stale in-memory balance to decide whether the locked write would
            // succeed.
            if (DB::transaction(function () use ($credit, $actualSpend, $billingDate, $customer) {
                if (! $credit->deduct($actualSpend, 'Daily ad spend - '.$billingDate, $billingDate)) {
                    return false;
                }
                $this->consumeChannelHolds($customer);

                return true;
            })) {
                $result['success'] = true;
                $result['action_taken'] = 'Deducted from credit balance';

                // Check if we need to auto-replenish
                $this->checkAndReplenish($customer, $credit);
            } else {
                // Not enough credit, need to charge card. Take what is actually
                // there first, and measure the shortfall against what the
                // locked deduction accepted.
                $credit->refresh();
                $available = (float) $credit->current_balance;
                $deductedNow = 0.0;

                if ($available > 0 && $credit->deduct($available, 'Daily ad spend (partial) - '.$billingDate, $billingDate)) {
                    $deductedNow = $available;
                }

                $shortfall = round($actualSpend - $deductedNow, 2);

                // Try to charge the shortfall plus replenishment
                $replenishAmount = $this->fundingWindow($customer, $credit)['top_up'];
                $totalToCharge = round($shortfall + $replenishAmount, 2);

                $chargeResult = $this->chargeCustomer(
                    $customer,
                    $totalToCharge,
                    'Ad spend replenishment',
                    $this->idempotencyKey('replenish', $customer, $billingDate, $totalToCharge)
                );

                if ($chargeResult['success']) {
                    $credit->addCredit($totalToCharge, 'Credit replenishment', $chargeResult['charge_id']);

                    if (! $credit->deduct($shortfall, 'Daily ad spend (remaining) - '.$billingDate, $billingDate)) {
                        // The credit just added should cover this. If it does
                        // not, say so rather than reporting a settled day.
                        report(new \RuntimeException(
                            "Ad spend deduction refused after replenishment for customer {$customer->id} on {$billingDate}"
                        ));

                        $result['success'] = false;
                        $result['error'] = 'Card charged but the outstanding spend could not be deducted';
                        $result['action_taken'] = 'Charged card; deduction refused';

                        return $result;
                    }

                    $this->consumeChannelHolds($customer);
                    $credit->restoreAccount();
                    $result['success'] = true;
                    $result['action_taken'] = 'Charged card and replenished credit';
                } else {
                    // Payment failed - enter grace period or escalate
                    $this->handlePaymentFailure($customer, $credit, $chargeResult['error']);
                    $result['success'] = false;
                    $result['error'] = 'Payment failed: '.$chargeResult['error'];
                    $result['action_taken'] = 'Entered payment failure flow';
                }
            }

            return $result;

        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a TypeError here used to sail past and
            // abort the whole nightly run rather than this one customer.
            report($e);
            Log::error('AdSpendBilling: Daily billing failed', [
                'customer_id' => $customer->id,
                'error' => $e->getMessage(),
            ]);
            $result['success'] = false;
            $result['error'] = $e->getMessage();

            // Tell the caller this was an exception, not a declined card. The
            // two are both success=false but want opposite handling: a decline
            // keeps the day's billing claim (the grace/pause flow owns it from
            // here), while an exception — a Facebook Insights timeout inside
            // getActualAdSpend, say — deducted nothing and must be retried, or
            // the day is silently never billed.
            $result['action_taken'] = self::ACTION_ERROR;

            return $result;
        }
    }

    /**
     * Put a billing event in front of the customer, not just in their inbox.
     *
     * Every one of these was a bare Mail::to() send, which bypasses the
     * notification system entirely and therefore can never reach the bell. A
     * customer whose campaigns were paused for a failed payment saw nothing at
     * all inside the product — the one place they would look to find out why
     * their ads had stopped.
     *
     * Deliberately best-effort: a notification that cannot be written must not
     * abort a billing run that has already moved money.
     */
    protected function notifyInApp(
        Customer $customer,
        string $type,
        string $title,
        string $message,
        string $actionUrl = '/billing/ad-spend',
        string $actionText = 'View ad spend',
    ): void {
        try {
            foreach ($customer->users as $user) {
                Notification::notify(
                    $user,
                    $type,
                    $title,
                    $message,
                    $actionUrl,
                    $actionText,
                    $customer,
                );
            }
        } catch (\Throwable $e) {
            report($e);
            Log::error('AdSpendBilling: could not write in-app notification: '.$e->getMessage(), [
                'customer_id' => $customer->id,
                'type' => $type,
            ]);
        }
    }

    /**
     * Handle payment failure with grace period logic.
     */
    protected function handlePaymentFailure(Customer $customer, AdSpendCredit $credit, string $error): void
    {
        Log::warning('AdSpendBilling: Payment failed', [
            'customer_id' => $customer->id,
            'failed_count' => $credit->failed_charge_count + 1,
            'error' => $error,
        ]);

        $user = $customer->users()->wherePivot('role', 'owner')->first()
            ?? $customer->users()->first();

        // Determine action based on failure count
        switch ($credit->failed_charge_count) {
            case 0:
                // First failure - enter 24-hour grace period
                $credit->enterGracePeriod(24);

                if ($user) {
                    Mail::to($user->email)->send(new AdSpendPaymentWarning($customer, $credit, $error));
                }

                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_WARNING,
                    'We could not take your ad spend payment',
                    'Please update your payment method within 24 hours to avoid a budget reduction or pause.',
                );
                break;

            case 1:
                // Second failure - extend grace period, reduce budget
                $credit->markPaymentFailed();
                $this->reduceCampaignBudgets($customer, 0.5); // 50% budget

                if ($user) {
                    Mail::to($user->email)->queue(new AdSpendPaymentFailed($customer, $credit, $error));
                }

                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_WARNING,
                    'We requested lower daily budgets',
                    'Payment failed again. Check whether your daily budgets have been halved as requested and update your payment method.',
                );
                break;

            default:
                // Third+ failure - pause all campaigns
                $credit->pauseCampaigns();
                $summary = $this->pauseAllCampaigns($customer);
                $unverified = $summary['failed'] > 0;
                if ($unverified) {
                    RetryBillingCampaignPauses::dispatch($customer->id)->delay(now()->addMinute());
                }

                if ($user) {
                    Mail::to($user->email)->queue(new AdSpendCampaignsPaused($customer, $credit, $summary));
                }

                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_WARNING,
                    $unverified ? 'Some campaign pauses need review' : 'Ad spend billing is on hold',
                    $unverified
                        ? 'Payment failed. We could not confirm every pause. Some ads may still spend while we retry. Check campaign status now.'
                        : 'Payment failed. Check campaign status to see which ads have been paused, then update your payment method.',
                );
                break;
        }
    }

    /**
     * Attempt to recover payment and resume campaigns.
     */
    protected function attemptPaymentRecovery(Customer $customer, AdSpendCredit $credit): array
    {
        $result = [
            'customer_id' => $customer->id,
            'success' => false,
            'actual_spend' => 0,
            'action_taken' => null,
            'error' => null,
        ];

        // Use the same payment as the dashboard retry. Paused campaigns
        // have no active budget, which previously triggered a flat 350 charge.
        $quote = AdSpendQuote::recovery($customer, $credit);
        if (! $quote) {
            return [...$result, 'success' => true, 'action_taken' => 'No additional approved media allocation to prepay'];
        }
        $chargeResult = $this->addCreditForOperation(
            $customer,
            $quote['authorized_amount_cents'] / 100,
            'Ad spend recovery',
            $quote['operation_id'],
        );

        if ($chargeResult['success']) {
            $credit->refresh();
            if (! $credit->canRunCampaigns()) {
                throw new \RuntimeException('Ad spend recovery did not clear the payment hold.');
            }

            // Resume campaigns and restore budgets to 100%. This branch is only
            // reached from the PAYMENT_PAUSED state, so the pause sweep did run.
            $recovery = $this->recoverCampaigns($customer, true);
            $needsReview = $recovery['failed'] > 0 || $recovery['skipped'] > 0;

            $user = $customer->users()->wherePivot('role', 'owner')->first()
                ?? $customer->users()->first();
            if ($user && ! $needsReview && $recovery['resumed'] > 0) {
                Mail::to($user->email)->queue(new AdSpendCampaignsResumed($customer, $credit));
            }

            if ($needsReview) {
                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_WARNING,
                    'Payment received — your campaigns need review',
                    'Your payment went through. Some campaigns could not be restarted or remain on hold. Review their status before restarting them.',
                );
            } else {
                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_SUCCESS,
                    $recovery['resumed'] > 0 ? 'Payment received and campaign restarts confirmed' : 'Your ad spend payment was received',
                    $recovery['resumed'] > 0
                        ? 'The platforms confirmed your campaigns are enabled. Check delivery on the campaign page.'
                        : 'Your payment went through and your ad spend credit is available.',
                );
            }

            $result['success'] = true;
            $result['campaign_recovery'] = $recovery;
            $result['action_taken'] = $needsReview
                ? 'Payment recovered, campaign recovery needs review'
                : ($recovery['resumed'] > 0 ? 'Payment recovered, campaigns resumed' : 'Payment recovered');

            Log::info('AdSpendBilling: Payment recovered', [
                'customer_id' => $customer->id,
            ]);
        } else {
            $result['error'] = 'Recovery payment failed: '.$chargeResult['error'];
            $result['action_taken'] = 'Recovery attempt failed';
        }

        return $result;
    }

    /**
     * Check if credit needs replenishment and auto-charge.
     */
    protected function checkAndReplenish(Customer $customer, AdSpendCredit $credit): void
    {
        $window = $this->fundingWindow($customer, $credit);
        $dailyBudget = $window['daily'];
        if (! $window['scoped'] && $dailyBudget <= 0) {
            $dailyBudget = $credit->getAverageDailySpend();
        }
        $daysRemaining = $dailyBudget > 0 ? $window['available'] / $dailyBudget : 999;
        $replenishAmount = $window['scoped'] ? $window['top_up'] : AdSpendCredit::calculateInitialCredit($dailyBudget, 7);
        if ($daysRemaining < 3 && $daysRemaining > 0 && $replenishAmount > 0) {
            $chargeResult = $this->chargeCustomer(
                $customer,
                $replenishAmount,
                'Auto-replenishment',
                $this->idempotencyKey('autoreplenish', $customer, $this->billingDate($customer), $replenishAmount)
            );

            if ($chargeResult['success']) {
                $credit->addCredit($replenishAmount, 'Auto-replenishment', $chargeResult['charge_id']);

                Log::info('AdSpendBilling: Auto-replenished credit', [
                    'customer_id' => $customer->id,
                    'amount' => $replenishAmount,
                ]);
            } else {
                // Send low balance warning
                $user = $customer->users()->wherePivot('role', 'owner')->first()
                    ?? $customer->users()->first();
                if ($user) {
                    Mail::to($user->email)->queue(new AdSpendLowBalance($customer, $credit, $daysRemaining));
                }

                $this->notifyInApp(
                    $customer,
                    Notification::TYPE_BILLING_WARNING,
                    'Your ad spend credit is running low',
                    'About '.$daysRemaining.' days of spend left. We top up automatically, but a declined card would pause your ads.',
                );
            }
        }
    }

    /**
     * A stable key for one intended charge.
     *
     * Stripe replays the original response for a repeated key rather than
     * charging again, so this must be derived only from what identifies the
     * charge — never from the clock or a random value.
     */
    protected function idempotencyKey(string $purpose, Customer $customer, string $scope, float $amount): string
    {
        return sprintf('adspend:%s:%d:%s:%d', $purpose, $customer->id, $scope, (int) round($amount * 100));
    }

    /**
     * Charge the customer's card via Stripe.
     */
    protected function chargeCustomer(
        Customer $customer,
        float $amount,
        string $description,
        string $idempotencyKey,
    ): array {
        try {
            $user = $customer->adSpendPayer();

            if (! $user || ! $user->hasDefaultPaymentMethod()) {
                return [
                    'success' => false,
                    'error' => 'No payment method on file for this account',
                ];
            }
            $paymentMethod = $user->defaultPaymentMethod();
            if (! $paymentMethod) {
                return ['success' => false, 'error' => 'No payment method on file for this account'];
            }

            // Amount in cents for Stripe
            $amountCents = (int) round($amount * 100);

            // Charge in the customer's own currency (their ad-account currency) so we
            // never bill USD for AUD spend. Ad spend is deducted 1:1 in this currency.
            //
            // Built directly rather than through Cashier's charge(): an
            // idempotency key is a request option, and charge() -> createPayment()
            // calls paymentIntents->create($params) with no second argument, so
            // there is no way to pass one through it. Without the key, a lost
            // response or a retry bills the card again for the full amount.
            $params = [
                'amount' => $amountCents,
                'currency' => strtolower($customer->billingCurrency()),
                'payment_method' => $paymentMethod->id,
                'confirmation_method' => 'automatic',
                'confirm' => true,
                'description' => $description,
                'metadata' => [
                    'customer_id' => (string) $customer->id,
                    'type' => 'ad_spend_credit',
                ],
                'payment_method_types' => ['card'],
            ];

            if ($user->hasStripeId()) {
                $params['customer'] = $user->stripe_id;
            }

            $intent = app(\App\Services\Billing\AdSpendPaymentGateway::class)->collect($customer, $params, $idempotencyKey);
            $payment = new \Laravel\Cashier\Payment($intent);

            // charge() did this for us; keep it so IncompletePayment still
            // surfaces requires_action the way the callers below expect.
            $payment->validate();
            if ($intent->status !== 'succeeded' || $intent->amount !== $amountCents || strtolower($intent->currency) !== strtolower($customer->billingCurrency())) {
                throw new \RuntimeException('Payment is not settled for the expected amount and currency.');
            }

            return [
                'success' => true,
                'charge_id' => $payment->id,
                'payment_method_id' => $paymentMethod->id,
            ];

        } catch (CardException $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        } catch (IncompletePayment $e) {
            return [
                'success' => false,
                'error' => 'Payment requires additional action',
            ];
        } catch (\Throwable $e) {
            report($e);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get actual ad spend from yesterday's performance data.
     * Uses campaign platform IDs directly — not strategy deployment status, which can be
     * missing for campaigns deployed outside the strategy wizard or still in 'deploying' state.
     */
    /**
     * The day being billed, in the advertising account's own timezone.
     *
     * Ad platforms report by their account's timezone; this application runs in
     * UTC. For an Australian account that is ten hours apart, so now()->subDay()
     * asks for 17 August while the account has already closed off the 18th —
     * billing sat permanently a day behind, and every reconciliation compared
     * mismatched windows and reported a divergence that was really an offset.
     *
     * Falls back to the app timezone when a customer has none recorded, which
     * is the previous behaviour rather than a guess.
     */
    /**
     * What has already been taken for a given billing day.
     *
     * Matched on the day the entry bills for, which its description records —
     * not on when the row was written, since a catch-up posted today may settle
     * a day from last week.
     */
    protected function deductionsFor(AdSpendCredit $credit, string $billingDate): float
    {
        return abs((float) $credit->transactions()
            ->where('type', AdSpendTransaction::TYPE_DEDUCTION)
            ->where(function ($query) use ($billingDate) {
                // billed_for is the real answer. The description match is kept
                // only for rows written before that column existed and whose
                // backfill did not resolve — a money guard should not depend on
                // a human-readable string, but nor should it lose old rows.
                $query->whereDate('billed_for', $billingDate)
                    ->orWhere(function ($legacy) use ($billingDate) {
                        $legacy->whereNull('billed_for')
                            ->where('description', 'like', '%'.$billingDate);
                    });
            })
            ->sum('amount'));
    }

    protected function billingDate(Customer $customer): string
    {
        if ($this->spendDateOverride !== null) {
            return $this->spendDateOverride;
        }
        $timezone = $customer->timezone ?: config('app.timezone');

        try {
            return now()->setTimezone($timezone)->subDay()->toDateString();
        } catch (\Throwable $e) {
            // An invalid timezone string must not stop billing entirely.
            report($e);

            return now()->subDay()->toDateString();
        }
    }

    protected function getActualAdSpend(Customer $customer): float
    {
        $totalCents = 0;
        $googleMicros = 0;

        try {
            // Bill on ACTUAL recorded spend, independent of the local `status` field.
            // `status` is a lifecycle flag set only by deploy/pause code paths and is
            // never reconciled against the platform, so a live campaign can sit as
            // DRAFT/paused locally (e.g. created by a remediation agent, or a deploy that
            // reached the platform but never flipped status) while it spends real money.
            // Keying billing off `status` silently under-bills — the leak behind the
            // ReconcileAdSpend divergence. Any campaign with a platform ID is a billing
            // candidate; getXAdsSpend returns 0 for days with no recorded spend. (BILL-8)
            $googleStrategies = fn ($query) => $query->where(function ($google) {
                $google->where('google_ads_campaign_id', '!=', '')
                    ->orWhere(fn ($platform) => $platform->whereRaw('LOWER(platform) LIKE ?', ['%google%'])
                        ->where(fn ($ids) => $ids->whereNotNull('execution_result->platform_ids->campaign')
                            ->orWhereNotNull('execution_result->platform_ids->campaign_id')));
            });
            $billableCampaigns = $customer->campaigns()
                ->with('strategies')
                ->where(function ($q) use ($googleStrategies) {
                    $q->whereNotNull('google_ads_campaign_id')
                        ->orWhereHas('strategies', $googleStrategies)
                        ->orWhereHas('strategies', fn ($s) => $s->whereNotNull('facebook_campaign_id'))
                        ->orWhereNotNull('facebook_ads_campaign_id')
                        ->orWhereNotNull('microsoft_ads_campaign_id')
                        ->orWhereNotNull('linkedin_campaign_id');
                })
                ->get();

            $seenResources = [];
            foreach ($billableCampaigns as $campaign) {
                if ($customer->service_type === 'setup_only') {
                    continue;
                }
                $campaign->setRelation('customer', $customer);
                $inventory = \App\Services\Campaigns\CampaignResourceInventory::entries($campaign);
                foreach (['google', 'facebook'] as $platform) {
                    $entries = array_values(array_filter($inventory, fn ($entry) => $entry['platform'] === $platform));
                    $scoped = $campaign->strategies->contains(fn ($s) => ($s->launch_intent['version'] ?? 1) === 2
                        && \App\Services\Campaigns\CampaignResourceInventory::platform($s) === $platform);
                    if ($platform === 'google') {
                        if (! $scoped && $customer->isSelfFundedAds()) {
                            continue;
                        }
                        // The sync also recognises old execution-result IDs.
                        $google = GoogleCampaignResources::inspect($campaign);
                        if ($google['errors'] !== []) {
                            throw new \RuntimeException(implode(' ', $google['errors']));
                        }
                        $entries = array_values($google['entries']);
                    }
                    if (! $entries) {
                        if ($scoped) {
                            continue;
                        }
                        // Some pre-inventory records used noncanonical platform IDs.
                        if ($platform === 'facebook' && $campaign->facebook_ads_campaign_id) {
                            $totalCents += (int) round($this->getFacebookAdsSpend($customer, $campaign) * 100);
                        }

                        continue;
                    }
                    foreach ($entries as $entry) {
                        $identity = implode(':', [$platform, $entry['account_id'], $entry['resource_id']]);
                        if (isset($seenResources[$identity])) {
                            throw new \RuntimeException('An ad platform resource belongs to multiple campaigns. Resolve its identity before billing.');
                        }
                        $seenResources[$identity] = true;
                        $strategy = $campaign->strategies->firstWhere('id', $entry['strategy_id']);
                        if (! $strategy && $scoped) {
                            throw new \RuntimeException('An ad platform resource has an ambiguous billing allocation. Reconcile its exact owner before billing.');
                        }
                        $binding = $strategy?->launch_intent['funding'] ?? [];
                        $requiresProof = ($strategy?->launch_intent['version'] ?? 1) === 2;
                        if ($requiresProof) {
                            if (($binding['payer'] ?? null) === 'customer') {
                                continue;
                            }
                            if (($binding['account'] ?? null) !== $entry['account_id'] || ($binding['payer'] ?? null) !== 'agency'
                                || ($binding['currency'] ?? null) !== $customer->billingCurrency() || strtoupper((string) $customer->adSpendCredit()->value('currency')) !== $binding['currency']) {
                                throw new \RuntimeException('Ad spend needs reconciliation: provider resource has no matching payer and currency.');
                            }
                        } elseif ($platform === 'google' && $customer->isSelfFundedAds()) {
                            continue;
                        }
                        if ($platform === 'google') {
                            $micros = $this->googleSpendMicros($customer, $campaign, $entry, $requiresProof);
                            $googleMicros += $micros;
                            $cents = $this->microsToCents($micros);
                        } else {
                            $resourceCampaign = clone $campaign;
                            $resourceCampaign->facebook_ads_campaign_id = $entry['resource_id'];
                            $cents = (int) round($this->getFacebookAdsSpend($customer, $resourceCampaign) * 100);
                            $totalCents += $cents;
                        }
                        if ($strategy && ($strategy->launch_intent['version'] ?? 1) === 2) {
                            $this->channelSpend[] = ['strategy' => $strategy->id, 'resource' => $entry['resource_id'], 'cents' => $cents];
                        }
                    }
                }
                if (! empty($campaign->microsoft_ads_campaign_id)) {
                    $totalCents += (int) round($this->getMicrosoftAdsSpend($customer, $campaign) * 100);
                }
                if (! empty($campaign->linkedin_campaign_id)) {
                    $totalCents += (int) round($this->getLinkedInAdsSpend($customer, $campaign) * 100);
                }
            }

        } catch (\Throwable $e) {
            // Returning the partial total billed the customer for however many
            // campaigns happened to be read before the failure, and presented it
            // as the whole day's spend.
            report($e);
            Log::error('AdSpendBilling: Failed to get actual spend', [
                'customer_id' => $customer->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        return ($totalCents + $this->microsToCents($googleMicros)) / 100;
    }

    private function consumeChannelHolds(Customer $customer): void
    {
        foreach ($this->channelSpend as $spend) {
            app(\App\Services\Billing\LaunchFunding::class)->settle($spend['strategy'], $spend['resource'], $this->billingDate($customer), $spend['cents']);
        }
    }

    private function microsToCents(int $micros): int
    {
        return intdiv(abs($micros) + 5000, 10000) * ($micros < 0 ? -1 : 1);
    }

    /** Only a complete provider report can distinguish no spend from no sync. */
    private function googleSpendMicros(Customer $customer, Campaign $campaign, array $entry, bool $requiresProof): int
    {
        $date = $this->billingDate($customer);
        $micros = DB::table('google_campaign_spend_reports')
            ->where('campaign_id', $campaign->id)->where('spend_date', $date)
            ->where('resource_name', $entry['resource_name'])->value('cost_micros');
        if ($micros === null) {
            // A catch-up date may be outside the rolling report window.
            FetchGoogleAdsPerformanceData::dispatch($campaign->withoutRelations(), $date);
            throw new \RuntimeException("Google spend is incomplete for campaign {$campaign->id} on {$date}.");
        }

        $metric = $campaign->googleAdsPerformanceData()->where('date', $date)
            ->where('google_campaign_id', $entry['resource_id'])->first();
        if ((int) $micros === 0 && (! $metric || (float) $metric->cost === 0.0)) {
            // The API omits days without delivery. No currency conversion or
            // wallet deduction is involved in a confirmed zero.
            return 0;
        }
        if (! $metric || $metric->google_account_id !== $entry['account_id']
            || $metric->currency !== $customer->billingCurrency()
            || ($requiresProof && $metric->strategy_id !== $entry['strategy_id'])
            || $this->microsToCents((int) $micros) !== (int) round($metric->cost * 100)) {
            throw new \RuntimeException("Google spend does not match the funded account, currency or cost for campaign {$campaign->id} on {$date}.");
        }

        return (int) $micros;
    }

    /**
     * Get spend from Facebook Ads for yesterday.
     */
    protected function getFacebookAdsSpend(Customer $customer, Campaign $campaign): float
    {
        if (empty($campaign->facebook_ads_campaign_id)) {
            return 0;
        }

        try {
            if (empty($customer->facebook_ads_account_id)) {
                throw new \RuntimeException("Facebook ad account missing for campaign {$campaign->id}.");
            }
            $insightService = app(\App\Services\FacebookAds\InsightService::class, ['customer' => $customer]);
            $strict = collect(\App\Services\Campaigns\CampaignResourceInventory::entries($campaign))->contains(function ($entry) use ($campaign) {
                $strategy = $campaign->strategies->firstWhere('id', $entry['strategy_id']);

                return $entry['platform'] === 'facebook' && $entry['resource_id'] === $campaign->facebook_ads_campaign_id
                    && ($strategy?->launch_intent['version'] ?? 1) === 2;
            });

            // Get yesterday's spend
            $yesterday = $this->billingDate($customer);

            $insights = $insightService->getCampaignInsights(
                $campaign->facebook_ads_campaign_id,
                $yesterday,
                $yesterday,
                $strict ? ['spend', 'account_id', 'account_currency', 'campaign_id', 'date_start', 'date_stop'] : ['spend']
            );

            if ($insights === null) {
                throw new \RuntimeException('Meta spend lookup failed before the billing day could be settled.');
            }
            if ($strict && $insights !== []) {
                $row = $insights[0] ?? [];
                if (count($insights) !== 1 || ! isset($row['spend']) || ! preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $row['spend'])
                    || ($row['account_id'] ?? null) !== preg_replace('/^act_/', '', (string) $customer->facebook_ads_account_id)
                    || ($row['account_currency'] ?? null) !== $customer->billingCurrency() || ($row['campaign_id'] ?? null) !== $campaign->facebook_ads_campaign_id
                    || ($row['date_start'] ?? null) !== $yesterday || ($row['date_stop'] ?? null) !== $yesterday) {
                    throw new \RuntimeException('Meta daily spend did not verify the exact funded account, campaign, currency and date.');
                }
            }
            if ($insights === []) {
                return 0;
            }

            // A single campaign and a single day without breakdowns has
            // exactly one total when there is delivery.
            $row = $insights[0] ?? null;
            if (count($insights) !== 1 || ! is_array($row)
                || ! is_numeric($row['spend'] ?? null) || ! is_finite((float) $row['spend']) || $row['spend'] < 0
                || ($row['date_start'] ?? $yesterday) !== $yesterday || ($row['date_stop'] ?? $yesterday) !== $yesterday) {
                throw new \RuntimeException("Facebook spend unavailable or invalid for campaign {$campaign->id} on {$yesterday}.");
            }

            $spend = (float) $row['spend'];
            Log::info('AdSpendBilling: Retrieved Facebook Ads spend', [
                'campaign_id' => $campaign->id,
                'facebook_campaign_id' => $campaign->facebook_ads_campaign_id,
                'date' => $yesterday,
                'spend' => $spend,
            ]);

            return $spend;
        } catch (\Throwable $e) {
            // Never resolve a failed lookup to zero. A zero here is
            // indistinguishable from a genuine no-spend day, so the customer
            // was under-billed, the run was marked settled, and Log::warning
            // does not reach runtime_exceptions — the failure was invisible.
            report($e);
            Log::error('AdSpendBilling: Failed to get Facebook Ads spend', [
                'campaign_id' => $campaign->id,
                'facebook_campaign_id' => $campaign->facebook_ads_campaign_id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Get spend from Microsoft Ads for yesterday.
     */
    protected function getMicrosoftAdsSpend(Customer $customer, Campaign $campaign): float
    {
        if (empty($campaign->microsoft_ads_campaign_id)) {
            return 0;
        }

        try {
            $yesterday = $this->billingDate($customer);
            $spend = \App\Models\MicrosoftAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', $yesterday)
                ->sum('cost');

            return (float) $spend;
        } catch (\Throwable $e) {
            // Never resolve a failed lookup to zero. A zero here is
            // indistinguishable from a genuine no-spend day, so the customer
            // was under-billed, the run was marked settled, and Log::warning
            // does not reach runtime_exceptions — the failure was invisible.
            report($e);
            Log::error('AdSpendBilling: Failed to get Microsoft Ads spend', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * Get spend from LinkedIn Ads for yesterday.
     */
    protected function getLinkedInAdsSpend(Customer $customer, Campaign $campaign): float
    {
        if (empty($campaign->linkedin_campaign_id)) {
            return 0;
        }

        try {
            $yesterday = $this->billingDate($customer);
            $spend = \App\Models\LinkedInAdsPerformanceData::where('campaign_id', $campaign->id)
                ->where('date', $yesterday)
                ->sum('cost');

            return (float) $spend;
        } catch (\Throwable $e) {
            // Never resolve a failed lookup to zero. A zero here is
            // indistinguishable from a genuine no-spend day, so the customer
            // was under-billed, the run was marked settled, and Log::warning
            // does not reach runtime_exceptions — the failure was invisible.
            report($e);
            Log::error('AdSpendBilling: Failed to get LinkedIn Ads spend', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /** Refill only the currently serviceable allocation, after preserving other channels' wallet commitments. */
    public function fundingWindow(Customer $customer, AdSpendCredit $credit): array
    {
        $scoped = $customer->campaigns()->whereHas('strategies', fn ($q) => $q->where('launch_intent->version', 2))->exists();
        $daily = $target = 0;
        $fundedIds = [];
        $payerId = $scoped ? $customer->adSpendPayer(allowWithoutPaymentMethod: true)?->id : null;
        foreach ($customer->campaigns()->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('primary_status')->orWhereNotIn('primary_status', ['PAUSED', 'REMOVED', 'NOT_ELIGIBLE', 'ENDED']))
            ->with('strategies')->get() as $campaign) {
            $campaign->setRelation('customer', $customer);
            $new = $campaign->strategies->filter(fn ($strategy) => ($strategy->launch_intent['version'] ?? 1) === 2);
            if ($new->isEmpty()) {
                if (! $customer->isSelfFundedAds()) {
                    $amount = \App\Services\Billing\LaunchFunding::cents($campaign->daily_budget);
                    $daily += $amount;
                    $target += 7 * $amount;
                }

                continue;
            }
            $days = \App\Services\Billing\LaunchFunding::runwayDays($campaign);
            $entries = collect(\App\Services\Campaigns\CampaignResourceInventory::entries($campaign));
            foreach ($new as $strategy) {
                $binding = $strategy->launch_intent['funding'] ?? [];
                if (! $days || ! $strategy->isDeployed() || ($binding['payer'] ?? null) !== 'agency'
                    || ($binding['currency'] ?? null) !== $customer->billingCurrency() || ($strategy->launch_intent['payer_user_id'] ?? null) !== $payerId
                    || ! $entries->contains(fn ($e) => $e['strategy_id'] === $strategy->id && $e['account_id'] === ($binding['account'] ?? null))) {
                    continue;
                }
                $amount = min(\App\Services\Billing\LaunchFunding::cents($strategy->daily_budget), (int) ($strategy->launch_intent['daily_cents'] ?? 0));
                $daily += $amount;
                $target += $days * $amount;
                $fundedIds[] = $strategy->id;
            }
        }
        $unavailable = $scoped ? (int) DB::table('launch_funding_reservations')->where('customer_id', $customer->id)->whereIn('status', ['held', 'collecting'])
            ->whereNotIn('strategy_id', $fundedIds)->sum('held_cents') : 0;
        $available = max(0, \App\Services\Billing\LaunchFunding::cents($credit->fresh()->current_balance) - $unavailable);

        return ['daily' => $daily / 100, 'available' => $available / 100, 'scoped' => $scoped,
            'top_up' => ($scoped ? max(0, $target - $available) : $target) / 100];
    }

    /**
     * Reduce budgets for all active campaigns.
     */
    protected function reduceCampaignBudgets(Customer $customer, float $multiplier): void
    {
        $campaigns = $customer->campaigns()
            ->where('status', 'active')
            ->get();

        foreach ($campaigns as $campaign) {
            try {
                $control = app(\App\Services\Billing\ChannelSpendControl::class);
                if ($control->applies($campaign)) {
                    // A campaign-wide reduction would move a directly billed or unready sibling's allocation.
                    if ($multiplier < 1) {
                        $control->apply($campaign, resume: false);
                    }

                    continue;
                }
                if (! $campaign->google_ads_campaign_id && ! $campaign->facebook_ads_campaign_id
                    && ! $campaign->microsoft_ads_campaign_id && ! $campaign->linkedin_campaign_id
                    && ! $campaign->strategies()->whereNotNull('google_ads_campaign_id')->exists()) {
                    continue;
                }
                $campaign->update(['billing_budget_multiplier' => max(0, min(1, $multiplier))]);
                $newBudget = round(($campaign->daily_budget ?? 0) * $multiplier, 2);
                if (! $this->budgetAgent->updateCampaignBudgetPublic($customer, $campaign, $newBudget)) {
                    throw new \RuntimeException('Platform rejected the billing budget limit.');
                }
            } catch (\Throwable $e) {
                report($e);
                Log::error('AdSpendBilling: Failed to reduce budget', [
                    'campaign_id' => $campaign->id,
                    'error' => $e->getMessage(),
                ]);
                if ($multiplier < 1) {
                    try {
                        app(BillingCampaignRecovery::class)->pause($customer, $campaign);
                    } catch (\Throwable $pauseError) {
                        report($pauseError);
                    }
                }
            }
        }
    }

    /** @return array{paused: int, failed: int} */
    protected function pauseAllCampaigns(Customer $customer): array
    {
        return app(BillingCampaignRecovery::class)->pauseAll($customer);
    }

    /** @return array{resumed: int, failed: int, skipped: int} */
    protected function resumeAllCampaigns(Customer $customer): array
    {
        $summary = $this->resumeBillingPausedResources($customer);
        foreach (app(BillingCampaignRecovery::class)->resumeAll($customer) as $key => $count) {
            $summary[$key] += $count;
        }

        return $summary;
    }

    private function resumeBillingPausedResources(Customer $customer): array
    {
        $summary = ['resumed' => 0, 'failed' => 0, 'skipped' => 0];
        $control = app(\App\Services\Billing\ChannelSpendControl::class);
        foreach ($customer->campaigns()->whereNotNull('search_delivery_state->billing_resource_pauses')->get() as $scoped) {
            $result = $control->apply($scoped, resume: true);
            foreach ($result as $key => $count) {
                $summary[$key] += $count;
            }
        }

        return $summary;
    }

    /**
     * Resume payment-paused campaigns and restore their budgets to 100%.
     *
     * The single entry point used by the daily recovery job AND the user-facing
     * retry / update-payment-method paths, so a successful recovery charge
     * always actually brings the campaigns back — not just the ledger flags.
     * The 1.0 budget multiplier re-pushes the stored daily_budget and is a
     * no-op when nothing was reduced, so it always runs.
     *
     * $campaignsWerePaused says whether the pause sweep had actually run for
     * this account. It has to come from the caller: restoreAccount() clears
     * campaigns_paused_at and every path here charges (and so restores) first,
     * after which the credit row can no longer answer the question. A top-up on
     * an account that only ever reached grace period must restore budgets
     * without un-pausing campaigns nobody's billing paused.
     *
     * @return array{resumed: int, failed: int, skipped: int}
     */
    public function recoverCampaigns(Customer $customer, bool $campaignsWerePaused = true): array
    {
        $summary = $campaignsWerePaused
            ? $this->resumeAllCampaigns($customer)
            : $this->resumeBillingPausedResources($customer);

        $this->reduceCampaignBudgets($customer, 1.0);

        return $summary;
    }

    /**
     * Add credit to a customer's account (manual top-up).
     */
    public function addCreditForOperation(Customer $customer, float $amount, string $description, string $operationId): array
    {
        $credit = $customer->adSpendCredit()->first();

        if (! $credit) {
            return [
                'success' => false,
                'error' => 'No credit account found',
            ];
        }

        // The gateway persists this operation and rejects amount/currency drift.
        // Keep retries on the same Stripe intent across minute boundaries.
        $key = "adspend:manual:{$customer->id}:{$operationId}";
        $chargeResult = $this->chargeCustomer(
            $customer,
            $amount,
            // A worker and the dashboard can retry the same payment. Stripe
            // requires identical parameters, including this description.
            'Ad spend credit',
            $key
        );

        if (! $chargeResult['success']) {
            return $chargeResult;
        }

        return DB::transaction(function () use ($credit, $amount, $description, $chargeResult) {
            $locked = AdSpendCredit::query()->lockForUpdate()->findOrFail($credit->id);
            // A replay must not clear a payment hold that started after the
            // original top-up. Restore the account together with the ledger.
            $credited = $locked->transactions()->where('type', AdSpendTransaction::TYPE_CREDIT)
                ->where('stripe_charge_id', $chargeResult['charge_id'])->exists();
            if (! $credited) {
                $locked->addCredit($amount, $description, $chargeResult['charge_id']);
                $locked->restoreAccount();
            }

            return [
                'success' => true,
                'new_balance' => $locked->current_balance,
                'charge_id' => $chargeResult['charge_id'],
            ];
        });
    }
}
