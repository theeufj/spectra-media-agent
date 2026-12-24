<?php

namespace App\Services\MicrosoftAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\WorkUnavailable;

/** The platform-managed reporting path must never use a direct sign-in. */
final class AgentAdPerformance extends BaseMicrosoftAdsService
{
    public function __construct(Customer $customer)
    {
        // Defer the management account login until the current grant has been checked.
        $this->customer = $customer;
    }

    public function export(AgentToolGrant $grant): string
    {
        try {
            $business = $this->requireCurrent($grant);
            $this->accessToken = null;
            parent::__construct($business);
            if (! $this->ensureAuthenticated() || blank($this->config['developer_token'] ?? null)) {
                throw new WorkUnavailable('microsoft_ads_access', 'SiteToSpend needs to check its Microsoft Advertising connection.');
            }

            return (new AccountPerformanceReport)->export(
                $grant, $this->accessToken, $this->config['developer_token'],
                fn () => $this->requireCurrent($grant),
                (string) $this->config['manager_account_id'],
                ($this->config['environment'] ?? 'production') === 'sandbox',
            );
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Provider errors and download exceptions may contain credentials.
            throw new WorkUnavailable('microsoft_ads_unavailable', 'Microsoft Advertising could not return a complete report. Check account access and retry.');
        }
    }

    private function requireCurrent(AgentToolGrant $grant): Customer
    {
        $business = Customer::find($this->customer->id);
        if ($business && config('agent_work.enabled') && EnabledPlatform::isEnabled('microsoft')
            && $grant->tool === 'microsoft_ads' && $grant->exists && ! $grant->isDirty() && ! ($grant->credentials['direct'] ?? false)
            && $grant->customer_id === $business->id && $grant->resource_id === AgentTools::managedMicrosoftAccount($business)) {
            $tools = app(AgentTools::class);
            foreach ($business->agentHires()->whereKey($grant->hire_ids)->where('status', 'active')->get() as $hire) {
                if (($tools->forHire($hire, $business)['microsoft_ads'] ?? null)?->is($grant)) {
                    return $business;
                }
            }
        }

        throw new WorkUnavailable('microsoft_ads_access', 'Microsoft Advertising access has changed. Review the selected managed account.');
    }
}
