<?php

namespace App\Services\AgentWork;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Services\GoogleAds\AgentAdPerformance;
use App\Services\MicrosoftAds\AgentAdPerformance as MicrosoftAdPerformance;

/** Resolve only linked management accounts, including on a shared read. */
class ManagedAdRead
{
    public function __construct(private SharedToolRead $shared) {}

    public function export(Customer $business, AgentToolGrant $grant, string $period): string
    {
        if ($grant->customer_id !== $business->id || isset($grant->credentials['direct']) || ! match ($grant->tool) {
            'microsoft_ads' => EnabledPlatform::isEnabled('microsoft') && $grant->resource_id === AgentTools::managedMicrosoftAccount($business),
            'google_ads' => $grant->resource_id === AgentTools::managedAccount($business),
            default => false,
        }) {
            throw new WorkUnavailable('ads_access', 'Review the managed advertising account with SiteToSpend.');
        }

        if ($grant->tool === 'google_ads') {
            $reader = new AgentAdPerformance($business);
            $manager = (string) $reader->getClient()?->getLoginCustomerId();
            if ((int) $manager <= 0 || $manager === $grant->resource_id || ($business->google_ads_manager_customer_id
                && str_replace('-', '', $business->google_ads_manager_customer_id) !== $manager)) {
                throw new WorkUnavailable('google_ads_access', 'Check the linked Google Ads manager account.');
            }
        } else {
            $reader = new MicrosoftAdPerformance($business);
            $manager = config('microsoftads.manager_account_id');
        }
        // A manager change must invalidate the short-lived account summary.
        $binding = hash('sha256', $manager.':'.$business->currency_code.':'.$business->timezone);

        return $this->shared->read($grant, $period.':'.$binding, fn () => $reader->export($grant));
    }
}
