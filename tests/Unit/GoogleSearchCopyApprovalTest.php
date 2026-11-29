<?php

namespace Tests\Unit;

use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Plan;
use App\Services\Creative\GoogleSearchCopyApproval;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleSearchCopyApprovalTest extends TestCase
{
    #[DataProvider('advertisers')]
    public function test_search_copy_approval_is_required_for_the_house_offer_or_an_explicit_campaign_pin(string $tenant, ?string $plan, string $website, array|string $guardrails, bool $expected): void
    {
        $workspace = new Customer(['website' => $website]);
        $workspace->tenant_key = $tenant;
        $workspace->setRelation('plan', $plan === null ? null : new Plan(['slug' => $plan]));
        $campaign = (new Campaign(['spend_guardrails' => $guardrails]))->setRelation('customer', $workspace);

        $this->assertSame($expected, GoogleSearchCopyApproval::required($campaign));
    }

    public static function advertisers(): array
    {
        return [
            'house Search without campaign opt-in' => ['sitetospend', 'sitetospend_internal', 'https://sitetospend.com', [], true],
            'canonical www alias' => ['sitetospend', 'sitetospend_internal', 'https://WWW.SiteToSpend.com:443/', [], true],
            'house default survives an unpinned campaign' => ['sitetospend', 'sitetospend_internal', 'https://sitetospend.com', ['preserve_approved_search_copy' => false], true],
            'client' => ['sitetospend', 'starter', 'https://customer.example', [], false],
            'customer with the house domain' => ['sitetospend', 'starter', 'https://sitetospend.com', [], false],
            'no assigned house plan' => ['sitetospend', null, 'https://sitetospend.com', [], false],
            'house plan for another domain' => ['sitetospend', 'sitetospend_internal', 'https://sitetospend.com.example', [], false],
            'other tenant' => ['realpropertyads', 'sitetospend_internal', 'https://sitetospend.com', [], false],
            'unrecognized tenant' => ['unknown', 'sitetospend_internal', 'https://sitetospend.com', [], false],
            'client with pin' => ['sitetospend', 'starter', 'https://customer.example', ['preserve_approved_search_copy' => true], true],
            'client without pin' => ['sitetospend', 'starter', 'https://customer.example', ['preserve_approved_search_copy' => false], false],
            'malformed pin' => ['sitetospend', 'starter', 'https://customer.example', ['preserve_approved_search_copy' => 'false'], true],
            'null pin' => ['sitetospend', 'starter', 'https://customer.example', ['preserve_approved_search_copy' => null], true],
            'unreadable guardrails' => ['sitetospend', 'starter', 'https://customer.example', 'invalid', true],
        ];
    }
}
