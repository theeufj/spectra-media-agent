<?php

namespace App\Services\Creative;

use App\Models\Campaign;
use App\Services\Conversions\CampaignOutcomeEvidence;
use App\Support\Tenant;

final class GoogleSearchCopyApproval
{
    /** Search agents may publish new copy only after approval for pinned campaigns and our own subscription offer. */
    public static function required(Campaign $campaign): bool
    {
        $guardrails = $campaign->getAttribute('spend_guardrails') ?? [];
        if (! is_array($guardrails) || (array_key_exists('preserve_approved_search_copy', $guardrails) && $guardrails['preserve_approved_search_copy'] !== false)) {
            return true;
        }

        $workspace = $campaign->customer;
        if ($workspace?->tenant_key !== 'sitetospend' || ! Tenant::singlePlan($workspace->tenant_key)) {
            return false;
        }

        $domain = Tenant::config($workspace->tenant_key)['domain'];
        $origin = CampaignOutcomeEvidence::origin($workspace->website);

        return in_array($origin, ['https://'.$domain, 'https://www.'.$domain], true)
            && $workspace->plan?->slug === 'sitetospend_internal';
    }
}
