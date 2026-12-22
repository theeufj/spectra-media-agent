<?php

namespace App\Jobs;

use App\Models\AdSpendCredit;
use App\Models\Customer;
use App\Services\Billing\BillingCampaignRecovery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class RetryBillingCampaignPauses implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 900];

    public function __construct(public int $customerId) {}

    public function handle(BillingCampaignRecovery $recovery): void
    {
        // Pausing again must not run after a successful payment has restarted ads.
        Cache::lock("adspend-settlement:{$this->customerId}", 600)->block(10, function () use ($recovery) {
            $customer = Customer::advertising()->find($this->customerId);
            if (! $customer || $customer->service_type === 'setup_only'
                || $customer->adSpendCredit()->value('payment_status') !== AdSpendCredit::PAYMENT_PAUSED) {
                return;
            }
            if ($recovery->pauseAll($customer)['failed'] > 0) {
                throw new \RuntimeException("Campaign pauses remain unverified for customer {$this->customerId}.");
            }
        });
    }
}
