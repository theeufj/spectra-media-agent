<?php

namespace App\Services\GoogleAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;

/** One aggregate read through the platform MCC. No campaign data or write operations. */
class AgentAdPerformance extends BaseGoogleAdsService
{
    public function export(AgentToolGrant $grant): string
    {
        try {
            $this->ensureClient();
            $business = $this->requireCurrent($grant);
            $requestedAt = CarbonImmutable::now();
            $rows = $this->searchQuery($grant->resource_id, DailyAccountReport::QUERY)->iterateAllElements();
            $csv = DailyAccountReport::format($rows, $business, $business->cleanGoogleCustomerId(), $requestedAt);
            // Discard a result if the account or the owner's consent changed during the read.
            $this->requireCurrent($grant);

            return $csv;
        } catch (WorkUnavailable $e) {
            throw $e;
        } catch (\Throwable) {
            // Provider errors can carry account identifiers and request details.
            throw new WorkUnavailable('google_ads_unavailable', 'Google Ads could not return a complete report. Check account access and try again.');
        }
    }

    private function requireCurrent(AgentToolGrant $grant): Customer
    {
        $business = Customer::find($this->customer?->id);
        $manager = (string) $this->client->getLoginCustomerId();
        if (config('agent_work.enabled') && $business && $grant->customer_id === $business->id && $grant->tool === 'google_ads'
            && $grant->exists && ! $grant->isDirty() && ! isset($grant->credentials['direct']) && ! $business->google_ads_customer_is_manager
            && $grant->resource_id === AgentTools::managedAccount($business)
            && (int) $manager > 0 && (int) $manager !== (int) $grant->resource_id
            && (! $business->google_ads_manager_customer_id || str_replace('-', '', $business->google_ads_manager_customer_id) === $manager)) {
            $tools = app(AgentTools::class);
            foreach ($business->agentHires()->whereKey($grant->hire_ids)->where('status', 'active')->get() as $hire) {
                // forHire rechecks the stored grant, eligible roles and verified workspace owner.
                if (($tools->forHire($hire, $business)['google_ads'] ?? null)?->is($grant)) {
                    return $business;
                }
            }
        }

        throw new WorkUnavailable('google_ads_access', 'Google Ads access has changed. Review the selected managed account.');
    }
}
