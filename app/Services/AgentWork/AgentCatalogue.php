<?php

namespace App\Services\AgentWork;

use App\Models\Customer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

final class AgentCatalogue
{
    private const DESCRIPTIONS = [
        'seo_auditor' => 'Audit approved pages, prioritise technical issues and retest fixes.',
        'tag_manager' => 'Check tag installation, test event triggers and review duplicate GTM tags.',
        'conversion_manager' => 'Locate GA4 funnel losses, check Clarity friction and reconcile confirmed conversions with recorded events.',
        'reporting_analyst' => 'Compare weekly or monthly performance with confirmed sales and highlight missing figures.',
        'paid_media_manager' => 'Check spend against a daily budget and flag changes in efficiency.',
        'competitor_analyst' => 'Compare two public pages and track changes to the competing offer.',
        'ad_creative_producer' => 'Draft ad copy, create and refine images, and export designs in Creative Studio.',
        'crm_lifecycle_manager' => 'Find open HubSpot deals without follow-up and compare enquiries, bookings and confirmed revenue.',
        'social_media_manager' => 'Spot gaps using calendar counts and prepare private captions for Content Studio from your public website.',
        'content_marketing_manager' => 'Turn your public website and approved business knowledge into content briefs and website drafts.',
    ];

    public function name(string $key): string
    {
        return match ($key) {
            'seo_auditor' => 'SEO Auditor',
            'crm_lifecycle_manager' => 'CRM & Lifecycle Manager',
            default => ucwords(str_replace('_', ' ', $key)),
        };
    }

    /** Only public role descriptions. Do not resolve hires, sources, permissions or customer data. */
    public function descriptionsIn(string $text): array
    {
        $text = str_ireplace('Google Tag Manager', 'GTM', $text);
        $references = [];
        foreach (self::DESCRIPTIONS as $key => $description) {
            $name = $this->name($key);
            if (mb_stripos($text, $name) !== false) {
                $references[$name] = $description;
            }
        }

        return $references;
    }

    /** No hire, connector or action details belong in the public directory. */
    public function publicRoles(): array
    {
        $options = [];
        foreach (self::DESCRIPTIONS as $key => $description) {
            $options[] = ['key' => $key, 'name' => $this->name($key), 'description' => $description];
        }

        return $options;
    }

    public function options(): array
    {
        return array_map(fn ($role) => $role + ['actions' => $this->role($role['key'])->actions()], $this->publicRoles());
    }

    public function enabledFor(int $customerId): bool
    {
        if (config('agent_work.enabled') !== true) {
            return false;
        }

        return in_array((string) $customerId, array_map('strval', config('agent_work.customer_ids', [])), true)
            || Customer::whereKey($customerId)->where('advertising_enabled', false)->where('is_sandbox', false)->exists();
    }

    public function requireEnabled(int $customerId): void
    {
        if (! $this->enabledFor($customerId)) {
            throw (new AuthorizationException)->asNotFound();
        }
    }

    public function role(string $key): AgentRole
    {
        $class = config('agent_work.roles', [])[$key] ?? null;
        if (! is_string($class) || ! is_subclass_of($class, AgentRole::class)) {
            throw ValidationException::withMessages(['role' => 'Choose an available agent.']);
        }

        return app($class);
    }
}
