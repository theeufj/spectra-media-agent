<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Credentials never live on a hire, the customer, or in a job payload. */
final class AgentTools
{
    private const TOOLS = [
        'ga4' => ['Google Analytics', 'Read sessions, users and key events for one GA4 property.', ['seo_auditor', 'tag_manager', 'conversion_manager', 'reporting_analyst', 'paid_media_manager']],
        'search_console' => ['Google Search Console', 'See clicks, impressions and search position for one site.', ['seo_auditor']],
        'gtm' => ['Google Tag Manager', 'Inspect the published tags and triggers in one container.', ['tag_manager', 'conversion_manager']],
        'clarity' => ['Microsoft Clarity', 'Read aggregate session counts from the past 72 hours.', ['conversion_manager']],
        'google_ads' => ['Google Ads', 'Read spend, clicks and conversions from your managed account.', ['reporting_analyst', 'paid_media_manager', 'ad_creative_producer']],
        'performance' => ['Ad performance export', 'Share a daily report if your ad account is outside SiteToSpend.', ['reporting_analyst', 'paid_media_manager', 'ad_creative_producer']],
        'hubspot' => ['HubSpot', 'Count closed-won deals without exporting contact details.', ['conversion_manager', 'reporting_analyst']],
        'events' => ['Bookings or CRM export', 'Compare anonymous booking or sale references with website events.', ['conversion_manager']],
        'competitor' => ['Competitor website', 'Choose a public page to compare with your site.', ['competitor_analyst']],
        'brief' => ['Creative brief', 'Describe your offer, brand and audience for the first draft.', ['ad_creative_producer']],
        'budget' => ['Daily budget', 'Set the daily target for spend checks in the same currency as your ad account.', ['paid_media_manager']],
    ];

    public function __construct(private AgentCatalogue $catalogue) {}

    public function requireOwner(User $user, Customer $customer): void
    {
        abort_if(session()->has('impersonate_user_id') || $user->banned_at, 403);
        abort_unless($customer->agent_invite_only && ! $customer->hasAdvertising() && ! $customer->is_sandbox
            && $user->hasVerifiedEmail() && $user->can('view', $customer) && $user->isOwnerOf($customer), 404);
        $this->catalogue->requireEnabled($customer->id);
    }

    public function requireTool(User $user, Customer $customer, string $tool): void
    {
        $this->requireOwner($user, $customer);
        abort_unless(isset(self::TOOLS[$tool]) && $this->assignments($customer, $tool)->exists(), 404);
    }

    public function assignmentIds(Customer $customer, string $tool): array
    {
        return $this->assignments($customer, $tool)->orderBy('agent_hires.id')->pluck('agent_hires.id')->all();
    }

    private function assignments(Customer $customer, string $tool)
    {
        return $customer->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active'])
            ->where(fn ($query) => $query->where('status', 'pending')->orWhere('settings->invited', true))
            ->whereIn('role', self::TOOLS[$tool][2]);
    }

    public function checklist(Customer $customer): array
    {
        $grants = AgentToolGrant::forCustomer($customer)->get()->keyBy('tool');
        $hires = $customer->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active'])
            ->where(fn ($query) => $query->where('status', 'pending')->orWhere('settings->invited', true))->get();
        $tools = [];
        foreach (self::TOOLS as $key => [$name, $reason, $roles]) {
            $matching = $hires->whereIn('role', $roles);
            $grant = $grants->get($key);
            if ($matching->isEmpty() && ! $grant) {
                continue;
            }
            $tools[] = [
                'key' => $key, 'name' => $name, 'reason' => $reason,
                'agents' => $matching->map(fn (AgentHire $hire) => $this->catalogue->name($hire->role))->values(),
                'resource' => $grant?->resource_name,
                'current' => $grant && $matching->isNotEmpty() && $this->validOwner($grant, $customer)
                    && GoogleToolReader::currentClient($grant) && ! array_diff($matching->modelKeys(), $grant->hire_ids)
                    && ($key !== 'google_ads' || $grant->resource_id === self::managedAccount($customer)),
                'account' => $key === 'google_ads' ? self::managedAccount($customer) : null,
            ];
        }

        return $tools;
    }

    /** A business cannot claim another MCC client by supplying its account number. */
    public static function managedAccount(Customer $business): ?string
    {
        $id = $business->cleanGoogleCustomerId();

        return ! $business->google_ads_customer_is_manager && in_array($business->google_ads_link_status, ['active', 'managed'], true)
            && preg_match('/^\d{10}$/D', $id) && $id !== str_replace('-', '', (string) config('googleads.mcc_customer_id')) ? $id : null;
    }

    public function grant(User $user, Customer $customer, string $tool, string $resourceId, string $name, #[\SensitiveParameter] array $credentials, ?array $expectedIds = null, ?int $expectedGrantId = null): AgentToolGrant
    {
        return DB::transaction(function () use ($user, $customer, $tool, $resourceId, $name, $credentials, $expectedIds, $expectedGrantId) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->requireTool($user, $business, $tool);
            abort_if($tool === 'google_ads' && $resourceId !== self::managedAccount($business), 404);
            $ids = $this->assignmentIds($business, $tool);
            $previous = AgentToolGrant::forCustomer($business)->where('tool', $tool)->first();
            if ($expectedIds !== null && ($ids !== $expectedIds || $previous?->id !== $expectedGrantId)) {
                throw ValidationException::withMessages(['google_access' => 'Your agents or permissions changed. Review the new list before granting access.']);
            }
            // A replacement always has a new identity. Old queued reads cannot
            // silently switch to another property or use a superseded credential.
            $previous?->delete();
            $grant = new AgentToolGrant;
            $grant->customer_id = $business->id;
            $grant->user_id = $user->id;
            $grant->tool = $tool;
            $grant->resource_id = $resourceId;
            $grant->resource_name = $name;
            $grant->hire_ids = $ids;
            $grant->credentials = $credentials;
            $grant->save();
            $this->refresh($user, $business);

            return $grant;
        });
    }

    public function disconnect(User $user, Customer $customer, string $tool): void
    {
        DB::transaction(function () use ($user, $customer, $tool) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->requireOwner($user, $business);
            AgentToolGrant::forCustomer($business)->where('tool', $tool)->firstOrFail()->delete();
            $this->refresh($user, $business);
        });
    }

    private function validOwner(AgentToolGrant $grant, Customer $business): bool
    {
        return $business->users()->whereKey($grant->user_id)->wherePivot('role', 'owner')->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
    }

    /** @return array<string, AgentToolGrant> */
    public function forHire(AgentHire $hire, Customer $business): array
    {
        $result = [];
        if ($hire->customer_id !== $business->id || ! $business->agent_invite_only || $business->hasAdvertising()
            || $business->is_sandbox || ! $hire->operator_managed || $hire->status === 'cancelled') {
            return [];
        }
        foreach (AgentToolGrant::forCustomer($business)->whereJsonContains('hire_ids', $hire->id)->get() as $grant) {
            if (in_array($hire->role, self::TOOLS[$grant->tool][2] ?? [], true) && $this->validOwner($grant, $business)
                && ($grant->tool !== 'google_ads' || $grant->resource_id === self::managedAccount($business))) {
                $result[$grant->tool] = $grant;
            }
        }
        ksort($result);

        return $result;
    }

    public function current(AgentHire $hire, Customer $business): bool
    {
        return $business->agent_invite_only && ! $business->hasAdvertising() && ! $business->is_sandbox
            && $hire->settings['url'] === $business->website
            && $hire->settings['tool_ids'] == array_map(fn ($grant) => $grant->id, $this->forHire($hire, $business));
    }

    /** Caller holds the customer lock. Preserve pauses, cancellations and custom operator assignments. */
    public function refresh(User $user, Customer $business): void
    {
        if (! $business->website) {
            return;
        }
        $hires = $business->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active', 'paused'])
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($hires as $hire) {
            if ($hire->settings && empty($hire->settings['invited'])) {
                continue;
            }
            $grants = $this->forHire($hire, $business);
            $settings = ['invited' => true, 'url' => $business->website,
                'tool_ids' => array_map(fn ($grant) => $grant->id, $grants)];
            $ads = isset($grants['performance']) || isset($grants['google_ads']);
            $ready = match ($hire->role) {
                'seo_auditor', 'tag_manager' => true,
                'conversion_manager' => isset($grants['ga4']) || isset($grants['events']) || isset($grants['hubspot']),
                'reporting_analyst' => $ads || isset($grants['ga4']) || isset($grants['hubspot']),
                'paid_media_manager' => $ads && isset($grants['budget']),
                'competitor_analyst' => isset($grants['competitor']),
                'ad_creative_producer' => isset($grants['brief']),
                default => false,
            };
            if (isset($grants['competitor'])) {
                $settings['competitor_url'] = $grants['competitor']->resource_id;
            }
            if ($hire->settings == $settings) {
                continue;
            }
            $weekly = match ($hire->role) {
                'seo_auditor', 'tag_manager', 'competitor_analyst' => true,
                'conversion_manager' => ! isset($grants['events']),
                'paid_media_manager', 'reporting_analyst' => ! isset($grants['performance']),
                default => false,
            };
            app(AgentHires::class)->prepareInvitation($user, $business, $hire, $settings, $ready, $weekly);
        }
    }
}
