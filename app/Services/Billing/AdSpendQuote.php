<?php

namespace App\Services\Billing;

use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Services\AdSpendBillingService;
use Illuminate\Http\Request;

/** The same calculation supplies the displayed price and the server-side payment check. */
final class AdSpendQuote
{
    public static function deployment(Customer $customer, Campaign $campaign, ?AdSpendCredit $credit): array
    {
        // Card setup has no authority to collect money. Each channel gets
        // a separate capped reservation after final launch approval.
        return self::quote($customer, $credit, 0, [
            'campaign_id' => $campaign->id,
            'daily_budget' => LaunchFunding::cents($campaign->daily_budget) / 100,
            'days_to_charge' => LaunchFunding::runwayDays($campaign),
        ]);
    }

    public static function recovery(Customer $customer, ?AdSpendCredit $credit): ?array
    {
        if (! $credit || ! in_array($credit->payment_status, [
            AdSpendCredit::PAYMENT_FAILED, AdSpendCredit::PAYMENT_PAUSED, AdSpendCredit::PAYMENT_GRACE_PERIOD,
        ], true)) {
            return null;
        }

        $window = app(AdSpendBillingService::class)->fundingWindow($customer, $credit);
        if ($window['scoped']) {
            $amount = LaunchFunding::cents($window['top_up']);

            return $amount > 0 ? self::quote($customer, $credit, $amount) : null;
        }

        return self::quote($customer, $credit, max(5000, (int) round($credit->getAverageDailySpend() * 700)));
    }

    private static function quote(Customer $customer, ?AdSpendCredit $credit, int $amount, array $campaign = []): array
    {
        $quote = $campaign + [
            'customer_uuid' => $customer->uuid,
            'currency' => $customer->billingCurrency(),
            'authorized_amount_cents' => $amount,
        ];
        // Retries, including a reload after a lost Stripe response, refer to one
        // payment. A later identical shortfall has a different ledger position.
        $quote['operation_id'] = hash('sha256', json_encode([
            $quote, $credit?->id, $credit?->current_balance, $credit?->transactions()->max('id'), $credit?->payment_status,
            $credit?->failed_charge_count, $credit?->grace_period_ends_at, $credit?->campaigns_paused_at,
        ], JSON_THROW_ON_ERROR));

        return $quote;
    }

    public static function matches(Request $request, ?array $quote): bool
    {
        return $quote !== null
            && $request->input('customer_uuid') === $quote['customer_uuid']
            && $request->input('operation_id') === $quote['operation_id']
            && $request->input('currency') === $quote['currency']
            && $request->input('authorized_amount_cents') === $quote['authorized_amount_cents'];
    }
}
