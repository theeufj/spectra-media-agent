<?php

namespace App\Services\Learn;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Operator-only opt-in. A matching website in a customer workspace never grants access. */
class HubSearchAccess
{
    public const SITE = 'https://sitetospend.com';

    public function __construct(private readonly AgentTools $tools) {}

    public function enable(AgentHire $hire, User $owner, string $property): string
    {
        $grants = $this->eligible($hire, $owner->id, $property);
        if (! $grants || ! $hire->customer instanceof Customer
            || (app(WebsiteCheck::class)->inspect($hire->customer, $grants['ga4'])['status'] ?? null) !== 'matched') {
            throw new WorkUnavailable('hub_access', 'Verify the owner, SEO Auditor and both SiteToSpend properties before enabling monitoring.');
        }
        $keys = [
            'agent_hire_id' => $hire->id, 'user_id' => $owner->id, 'property' => $property,
            'search_grant_id' => $grants['search_console']->id, 'analytics_grant_id' => $grants['ga4']->id,
        ];
        DB::table('learn_search_bindings')->insertOrIgnore($keys + ['id' => (string) Str::uuid(), 'created_at' => now()]);
        $id = DB::table('learn_search_bindings')->where($keys)->value('id');
        if (! $id) {
            throw new WorkUnavailable('hub_access', 'Another SEO Auditor is already connected.');
        }

        return $id;
    }

    public function binding(): ?object
    {
        return DB::table('learn_search_bindings')->first();
    }

    public function allows(AgentToolGrant $grant): bool
    {
        $binding = $this->binding();
        $current = $binding ? ($this->grants($binding)[$grant->tool] ?? null) : null;

        return $current && $current->is($grant) && $current->resource_id === $grant->resource_id
            && $current->user_id === $grant->user_id && $current->customer_id === $grant->customer_id;
    }

    /** @return array<string, AgentToolGrant> */
    public function grants(object $binding): array
    {
        $hire = AgentHire::find($binding->agent_hire_id);
        $grants = $hire ? $this->eligible($hire, $binding->user_id, $binding->property) : [];

        return $grants && $grants['ga4']->id === $binding->analytics_grant_id
            && $grants['search_console']->id === $binding->search_grant_id ? $grants : [];
    }

    /** @return array<string, AgentToolGrant> */
    private function eligible(AgentHire $hire, int $owner, string $property): array
    {
        $business = $hire->customer;
        if (! config('agent_work.enabled') || config('agent_work.legacy') || ! $business instanceof Customer
            || $business->website !== self::SITE || ($hire->settings['url'] ?? null) !== self::SITE
            || ! $hire->usesOwnerSetup() || $hire->status !== 'active' || $hire->role !== 'seo_auditor'
            || ! $hire->rules()->where('action', 'audit')->where('mode', 'automatic')->exists()
            || ! User::find($owner)?->isFullAdmin()) {
            return [];
        }
        $grants = $this->tools->forHire($hire, $business);
        foreach (['search_console' => 'sc-domain:sitetospend.com', 'ga4' => $property] as $tool => $resource) {
            $grant = $grants[$tool] ?? null;
            if (! $grant || $grant->resource_id !== $resource || $grant->user_id !== $owner
                || ($hire->settings['tool_ids'][$tool] ?? null) !== $grant->id) {
                return [];
            }
        }

        return array_intersect_key($grants, array_flip(['search_console', 'ga4']));
    }
}
