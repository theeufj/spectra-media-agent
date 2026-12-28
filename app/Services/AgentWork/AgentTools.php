<?php

namespace App\Services\AgentWork;

use App\Models\AgentGoogleAuthorization;
use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\Connectors\BusinessFeeds;
use App\Services\AgentWork\Connectors\ConnectorRegistry;
use App\Services\AgentWork\Connectors\SourceCoverage;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\PortalAnalytics;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Credentials never live on a hire, the customer, or in a job payload. */
final class AgentTools
{
    public function __construct(private AgentCatalogue $catalogue) {}

    public function requireOwner(User $user, Customer $customer): void
    {
        abort_if(session()->has('impersonate_user_id') || $user->banned_at, 403);
        abort_unless($customer->agent_invite_only && ! $customer->hasAdvertising() && ! $customer->is_sandbox
            && $user->hasVerifiedEmail() && $user->can('view', $customer) && $user->isOwnerOf($customer), 404);
        $this->catalogue->requireEnabled($customer->id);
    }

    /** Consent is limited to the exact hires displayed, never future assignments. */
    public function sharing(Request $request, Customer $customer, string $tool): array
    {
        return $this->reviewSharing($request->user(), $customer, $tool, $request->all());
    }

    public function reviewSharing(User $user, Customer $customer, string $tool, array $permissions, bool $confirmRecipients = false): array
    {
        $expanded = filter_var($permissions['insights'] ?? false, FILTER_VALIDATE_BOOLEAN) && in_array($tool, ConnectorRegistry::LIVE, true);
        // An explicit empty list saves a business connection. Never infer this
        // intent from a missing field or let it include a later assignment.
        $unshared = ! $expanded && ($permissions['recipientIds'] ?? null) === [];
        $this->requireTool($user, $customer, $tool, $expanded, $unshared);
        $input = Validator::make($permissions, [
            'insights' => in_array($tool, ConnectorRegistry::LIVE, true) ? 'sometimes|boolean' : 'prohibited',
            'insightIds' => $expanded ? 'required|array|list|max:10' : 'prohibited',
            'insightIds.*' => 'uuid|distinct',
            'funnel' => $expanded && $tool === 'ga4' ? 'nullable|string|in:lead,shop,signup' : 'prohibited',
            'write' => 'prohibited',
        ])->validate();
        if (! $expanded) {
            return $unshared || $confirmRecipients ? $this->validatedRecipients($permissions, $customer, $tool) : [];
        }
        $this->checkConsent($customer, $input['insightIds']);

        return ['insights' => true, 'insightIds' => $input['insightIds']] + array_intersect_key($input, ['funnel' => true]);
    }

    private function checkConsent(Customer $business, array $ids): void
    {
        if ($ids !== $this->invitedHires($business)->orderBy('id')->pluck('uuid')->all()) {
            throw ValidationException::withMessages(['insights' => 'Your agent list changed. Reload the workspace and review access again.']);
        }
    }

    public function requireTool(User $user, Customer $customer, string $tool, bool $expanded = false, bool $unshared = false): void
    {
        $this->requireOwner($user, $customer);
        if ($unshared) {
            abort_unless(! $expanded && $customer->website && in_array($tool, ConnectorRegistry::LIVE, true), 404);

            return;
        }
        abort_unless(isset(ConnectorRegistry::TOOLS[$tool]) && $this->assignments($customer, $tool, $expanded)->exists(), 404);
    }

    public function assignmentIds(Customer $customer, string $tool, bool $expanded = false): array
    {
        return $this->assignments($customer, $tool, $expanded)->orderBy('agent_hires.id')->pluck('agent_hires.id')->all();
    }

    public function recipientIds(Customer $customer, string $tool): array
    {
        return $this->assignments($customer, $tool)->orderBy('id')->pluck('uuid')->all();
    }

    /** Direct imports and HubSpot confirm the recipients on the source screen.
     * Google has a separate confirmation when the owner selects the resource.
     */
    public function confirmRecipients(Request $request, Customer $customer, string $tool): array
    {
        return $this->validatedRecipients($request->all(), $customer, $tool);
    }

    private function validatedRecipients(array $permissions, Customer $customer, string $tool): array
    {
        $input = Validator::make($permissions, [
            'recipientIds' => 'present|array|list|max:10',
            'recipientIds.*' => 'uuid|distinct',
        ], ['recipientIds.present' => 'Reload the workspace and review which agents will have access.'])->validate();
        $this->checkRecipients($customer, $tool, $input['recipientIds']);

        return $input;
    }

    private function checkRecipients(Customer $customer, string $tool, array $ids): void
    {
        if ($ids !== $this->recipientIds($customer, $tool)) {
            throw ValidationException::withMessages(['recipientIds' => 'Your agent list changed. Review who will have access and try again.']);
        }
    }

    public function invitedHires(Customer $customer)
    {
        return $customer->agentHires()->where('operator_managed', true)->whereIn('status', ['pending', 'active'])
            ->where(fn ($query) => $query->where('status', 'pending')->orWhere('settings->invited', true));
    }

    private function assignments(Customer $customer, string $tool, bool $expanded = false)
    {
        $hires = $this->invitedHires($customer);

        return $expanded && in_array($tool, ConnectorRegistry::LIVE, true)
            ? $hires
            : $hires->whereIn('role', ConnectorRegistry::TOOLS[$tool][2]);
    }

    public function checklist(Customer $customer, ?User $viewer = null): array
    {
        $grants = AgentToolGrant::forCustomer($customer)->get()->keyBy('tool');
        $hires = $this->invitedHires($customer)->orderBy('id')->get();
        $assigned = $hires->concat($customer->agentHires()->where('status', 'paused')
            ->where('operator_managed', true)->where('settings->invited', true)->get());
        $owners = $customer->users()->wherePivot('role', 'owner')->pluck('users.name', 'users.id');
        $tools = $extra = [];
        foreach (ConnectorRegistry::TOOLS as $key => [$name, $reason, $roles]) {
            $matching = $hires->whereIn('role', $roles);
            $grant = $grants->get($key);
            $live = in_array($key, ConnectorRegistry::LIVE, true);
            if ($matching->isEmpty() && ! $grant && (! $live || ! $customer->website)) {
                continue;
            }
            $expanded = $live && ($grant?->credentials['insights'] ?? false) === true;
            $approved = $expanded ? $hires : $matching;
            $connected = $grant && $this->usable($grant, $customer);
            $shared = $assigned->whereIn('id', $grant->hire_ids ?? []);
            $reviewer = $key === 'google_ads' && $connected && ($grant->credentials['direct'] ?? false) === true
                ? $matching->firstWhere('role', 'paid_media_manager') : null;
            $onboarding = $key === 'ga4' && $connected && $viewer?->id === $grant->user_id
                ? $matching->firstWhere('role', 'conversion_manager') : null;
            $entry = [
                ...($onboarding ? [
                    'onboardingReviewer' => $onboarding->uuid,
                    'onboardingFunnel' => GoogleFunnel::canReadOnboarding($onboarding, $grant),
                ] : []),
                ...($reviewer ? [
                    'campaignReviewer' => $reviewer->uuid,
                    'campaignReview' => DirectAdAccess::canReviewCampaigns($reviewer, $grant),
                ] : []),
                ...($live || $key === 'performance' ? [
                    'health' => ConnectorRegistry::status($grant),
                    'responsible' => $grant ? $owners->get($grant->user_id) : null,
                ] : []),
                ...($live ? [
                    'connected' => $connected,
                    'website_check' => $connected ? WebsiteCheck::saved($customer, $grant) : null,
                    'connection' => $connected && $viewer?->id === $grant->user_id ? $this->connectionKey($grant) : null,
                    'hasRecipients' => $shared->isNotEmpty(),
                    'sharedWith' => $shared->map(fn (AgentHire $hire) => $this->catalogue->name($hire->role)
                        .($hire->status === 'paused' ? ' (paused)' : ''))->values(),
                    'canRefresh' => $connected && $shared->contains('status', 'active'),
                    'insights' => $expanded, 'insightIds' => $hires->pluck('uuid')->values(),
                    'insightAgents' => $hires->whereNotIn('role', $roles)->map(fn (AgentHire $hire) => $this->catalogue->name($hire->role))->values(),
                    'funnel' => $expanded && $key === 'ga4' ? ($grant->credentials['funnel'] ?? null) : null,
                ] : []),
                'key' => $key, 'name' => $name, 'reason' => $reason,
                'recipientIds' => $matching->pluck('uuid')->values(),
                'agents' => $matching->map(fn (AgentHire $hire) => $this->catalogue->name($hire->role))->values(),
                'resource' => $grant?->resource_name,
                'current' => $connected && ($live || $approved->isNotEmpty()) && ! array_diff($approved->modelKeys(), $grant->hire_ids),
                ...($key === 'hubspot' ? [
                    'oauth' => HubSpotAccess::configured(),
                    'comparison' => $connected && $viewer?->id === $grant->user_id
                        ? SourceCoverage::snapshot('hubspot', CarbonImmutable::today($customer->timezone))
                        : null,
                ] : []),
                ...(in_array($key, ['google_ads', 'microsoft_ads'], true) ? [
                    'directAvailable' => DirectAdAccess::availableTo($key, $viewer?->id),
                    'direct' => ($grant?->credentials['direct'] ?? false) === true,
                ] : []),
                'account' => match ($key) {
                    'google_ads' => self::managedAccount($customer),
                    'microsoft_ads' => self::managedMicrosoftAccount($customer),
                    default => null,
                },
            ];
            if ($matching->isEmpty()) {
                $extra[] = $entry;
            } else {
                $tools[] = $entry;
            }
        }

        return [...$tools, ...$extra];
    }

    /** A business cannot claim another MCC client by supplying its account number. */
    public static function managedAccount(Customer $business): ?string
    {
        $id = $business->cleanGoogleCustomerId();

        return ! $business->google_ads_customer_is_manager && in_array($business->google_ads_link_status, ['active', 'managed'], true)
            && preg_match('/^\d{10}$/D', $id) && $id !== str_replace('-', '', (string) config('googleads.mcc_customer_id')) ? $id : null;
    }

    public static function managedMicrosoftAccount(Customer $business): ?string
    {
        $customer = (string) $business->microsoft_ads_customer_id;
        $account = (string) $business->microsoft_ads_account_id;
        $manager = (string) config('microsoftads.manager_account_id');
        if (! preg_match('/^[1-9][0-9]{0,18}$/D', $customer) || ! preg_match('/^[1-9][0-9]{0,18}$/D', $account)
            || ! preg_match('/^[1-9][0-9]{0,18}$/D', $manager) || in_array($manager, [$customer, $account], true)) {
            return null;
        }

        return $customer.':'.$account;
    }

    private static function matchesResource(AgentToolGrant $grant, Customer $business): bool
    {
        if (isset($grant->credentials['direct'])) {
            return DirectAdAccess::matches($business, $grant->tool, $grant->resource_id, $grant->credentials, $grant->user_id, $grant->google_authorization_id);
        }

        return match ($grant->tool) {
            'google_ads' => $grant->resource_id === self::managedAccount($business),
            'microsoft_ads' => $grant->resource_id === self::managedMicrosoftAccount($business),
            'hubspot' => HubSpotAccess::currentClient($grant),
            ConnectorRegistry::FEEDS => BusinessFeeds::valid($business, $grant),
            default => true,
        };
    }

    private function usable(AgentToolGrant $grant, Customer $business): bool
    {
        return $this->validOwner($grant, $business) && GoogleToolReader::currentClient($grant) && self::matchesResource($grant, $business);
    }

    private function connectionKey(AgentToolGrant $grant): string
    {
        // The grant ID changes on every replacement, even for the same resource.
        return hash('sha256', $grant->customer_id.'|'.$grant->tool.'|'.$grant->id);
    }

    /** A replacement account must invalidate an open comparison, even for a private app token. */
    public function ownerConnection(User $user, Customer $business, string $tool, string $connection, bool $lock = false): AgentToolGrant
    {
        $this->requireOwner($user, $business);
        $saved = AgentToolGrant::forCustomer($business)->where('tool', $tool)->where('user_id', $user->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        if (! $saved || $connection !== $this->connectionKey($saved) || ! $this->usable($saved, $business)) {
            throw ValidationException::withMessages(['connection' => 'This connection changed. Review the source and try again.']);
        }

        return $saved;
    }

    /** Reuse the original owner's connection only for the recipients they just confirmed. */
    public function authorizeConnection(Request $request, Customer $customer, string $tool): void
    {
        abort_unless(in_array($tool, ConnectorRegistry::LIVE, true), 404);
        $user = $request->user();
        $this->requireOwner($user, $customer);
        $input = $request->validate([
            'connection' => 'required|string|size:64', 'consent' => 'required|accepted',
            'campaignReviewFor' => 'sometimes|required|uuid',
            'onboardingFunnelFor' => 'sometimes|required|uuid',
        ]);
        DB::transaction(function () use ($request, $customer, $tool, $user, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $sharing = $this->sharing($request, $business, $tool) ?: $this->confirmRecipients($request, $business, $tool);
            abort_unless($business->website && ($sharing['recipientIds'] ?? null) !== [], 404);
            // Providers can rotate refresh tokens. Copy only the locked, current credentials.
            $saved = $this->ownerConnection($user, $business, $tool, $input['connection'], lock: true);
            $credentials = $saved->credentials;
            unset($credentials['insights'], $credentials['funnel'], $credentials['campaign_review_for'], $credentials['onboarding_funnel_for']);
            if (isset($input['onboardingFunnelFor'])) {
                $credentials['onboarding_funnel_for'] = $input['onboardingFunnelFor'];
            }
            if (isset($input['campaignReviewFor'])) {
                $credentials['campaign_review_for'] = $input['campaignReviewFor'];
            }
            $this->grant($user, $business, $tool, $saved->resource_id, $saved->resource_name, $credentials + $sharing, googleAuthorizationId: $saved->google_authorization_id);
        });
    }

    public function grant(User $user, Customer $customer, string $tool, string $resourceId, string $name, #[\SensitiveParameter] array $credentials,
        ?array $expectedIds = null, ?int $expectedGrantId = null, ?int $googleAuthorizationId = null): AgentToolGrant
    {
        return DB::transaction(function () use ($user, $customer, $tool, $resourceId, $name, $credentials, $expectedIds, $expectedGrantId, $googleAuthorizationId) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            [$grant, $changed] = $this->saveGrant($user, $business, $tool, $resourceId, $name, $credentials, $expectedIds, $expectedGrantId, $googleAuthorizationId);
            if ($changed) {
                $this->refresh($user, $business);
            }

            return $grant;
        });
    }

    /** Save the entire reviewed selection or none of it. Queue work only for the final set of sources. */
    public function grantGoogleGroup(User $user, Customer $customer, array $resources, #[\SensitiveParameter] array $pending): void
    {
        DB::transaction(function () use ($user, $customer, $resources, $pending) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->requireOwner($user, $business);
            $credentials = $pending['credentials'];
            abort_unless($business->website && $resources && $pending['customer_id'] === $business->id && $pending['user_id'] === $user->id
                && GoogleReportingAccess::matches($credentials['ads_client'], $user->id, $credentials['client_id']), 403);
            $authorization = new AgentGoogleAuthorization;
            $authorization->customer_id = $business->id;
            $authorization->user_id = $user->id;
            $authorization->credentials = $credentials;
            $authorization->save();

            $refresh = false;
            foreach ($resources as $tool => $resource) {
                $snapshot = $pending['tools'][$tool];
                $scope = $credentials['granted'][$tool] ?? null;
                abort_unless($scope && $scope === GoogleReportingAccess::SCOPES[$tool], 403);
                $access = [
                    'scope' => $scope, 'client_id' => $credentials['client_id'], 'ads_client' => $credentials['ads_client'],
                    ...($tool === 'google_ads' ? ['direct' => true, 'account' => $resource['id']] : []),
                ] + $snapshot['sharing'];
                [, $changed] = $this->saveGrant($user, $business, $tool, $resource['id'], $resource['name'], $access,
                    $snapshot['assignments'], $snapshot['grant_id'], $authorization->id);
                $refresh = $refresh || $changed;
            }
            if ($refresh) {
                $this->refresh($user, $business);
            }
        });
    }

    /** Caller holds the customer lock. @return array{AgentToolGrant, bool} */
    private function saveGrant(User $user, Customer $business, string $tool, string $resourceId, string $name, #[\SensitiveParameter] array $credentials,
        ?array $expectedIds, ?int $expectedGrantId, ?int $googleAuthorizationId): array
    {
        $expanded = ($credentials['insights'] ?? false) === true && in_array($tool, ConnectorRegistry::LIVE, true);
        $this->requireTool($user, $business, $tool, $expanded, ($credentials['recipientIds'] ?? null) === []);
        // Derive both the consent check and the stored IDs from one snapshot.
        // A concurrent resume must never turn an empty approval into a grant.
        $recipients = $this->assignments($business, $tool, $expanded)->orderBy('id')->lockForUpdate()->get(['id', 'uuid', 'role']);
        $approved = $expanded ? ($credentials['insightIds'] ?? []) : ($credentials['recipientIds'] ?? null);
        if ($approved !== null && $approved !== $recipients->pluck('uuid')->all()) {
            throw ValidationException::withMessages([($expanded ? 'insights' : 'recipientIds') => 'Your agent list changed. Review who will have access and try again.']);
        }
        if (isset($credentials['campaign_review_for']) && ($tool !== 'google_ads' || ($credentials['direct'] ?? null) !== true
            || $recipients->firstWhere('uuid', $credentials['campaign_review_for'])?->role !== 'paid_media_manager')) {
            throw ValidationException::withMessages(['campaignReviewFor' => 'Review the Paid Media Manager assignment and Google Ads connection.']);
        }
        if (isset($credentials['onboarding_funnel_for']) && ($tool !== 'ga4' || isset($credentials['funnel'])
            || $recipients->firstWhere('uuid', $credentials['onboarding_funnel_for'])?->role !== 'conversion_manager')) {
            throw ValidationException::withMessages(['onboardingFunnelFor' => 'Choose one Analytics funnel and review the Conversion Manager assignment.']);
        }
        unset($credentials['insightIds'], $credentials['recipientIds']);
        if (isset($credentials['direct'])) {
            abort_unless($business->website && DirectAdAccess::matches($business, $tool, $resourceId, $credentials, $user->id, $googleAuthorizationId), 404);
        } else {
            abort_if($tool === 'google_ads' && $resourceId !== self::managedAccount($business), 404);
            abort_if($tool === 'microsoft_ads' && $resourceId !== self::managedMicrosoftAccount($business), 404);
        }
        $ids = $recipients->modelKeys();
        if ($ids && in_array($tool, ['google_ads', 'microsoft_ads'], true)) {
            $other = AgentToolGrant::forCustomer($business)->whereIn('tool', ['google_ads', 'microsoft_ads'])->where('tool', '!=', $tool)->first();
            if ($other && $business->agentHires()->whereIn('id', $other->hire_ids)->where('status', '!=', 'cancelled')->exists()
                && (! $expanded || ($other->credentials['insights'] ?? false) !== true)) {
                throw ValidationException::withMessages(['account' => 'Approve expanded access on both accounts or remove the other connection.']);
            }
        }
        $previous = AgentToolGrant::forCustomer($business)->where('tool', $tool)->first();
        if ($expectedIds !== null && ($ids !== $expectedIds || $previous?->id !== $expectedGrantId)) {
            $field = isset($credentials['direct']) ? 'ads_access' : ($tool === 'hubspot' ? 'hubspot_access' : 'google_access');
            throw ValidationException::withMessages([$field => 'Your agents or permissions changed. Review the new list before granting access.']);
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
        $grant->google_authorization_id = $googleAuthorizationId;
        // Re-sharing the same property with another agent must not remove a known warning.
        if ($tool === 'ga4' && $previous?->resource_id === $resourceId && $previous->user_id === $user->id) {
            $grant->website_check = $previous->website_check;
            $grant->website_checked_at = $previous->website_checked_at;
        }
        $grant->save();
        $this->forgetUnusedAuthorization($previous);
        // A later selection in the same Google review can still roll back the entire group.
        if (! $previous && in_array($tool, ConnectorRegistry::LIVE, true)) {
            DB::afterCommit(static fn () => PortalAnalytics::milestone('source_connected'));
        }

        return [$grant, (bool) ($ids || $previous?->hire_ids)];
    }

    private function forgetUnusedAuthorization(?AgentToolGrant $previous): void
    {
        $id = $previous?->google_authorization_id;
        if ($id && ! AgentToolGrant::forCustomer($previous->customer_id)->where('google_authorization_id', $id)->exists()) {
            AgentGoogleAuthorization::forCustomer($previous->customer_id)->where('user_id', $previous->user_id)->whereKey($id)->delete();
        }
    }

    public function disconnect(User $user, Customer $customer, string $tool): void
    {
        DB::transaction(function () use ($user, $customer, $tool) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->requireOwner($user, $business);
            $grant = AgentToolGrant::forCustomer($business)->where('tool', $tool)->firstOrFail();
            $grant->delete();
            $this->forgetUnusedAuthorization($grant);
            if ($grant->hire_ids) {
                $this->refresh($user, $business);
            }
        });
    }

    private function validOwner(AgentToolGrant $grant, Customer $business): bool
    {
        return $business->users()->whereKey($grant->user_id)->wherePivot('role', 'owner')->whereNotNull('email_verified_at')->whereNull('banned_at')->exists();
    }

    /** @return array<string, AgentToolGrant> */
    public function forHire(AgentHire $hire, Customer $business, ?string $only = null): array
    {
        $result = [];
        if ($hire->customer_id !== $business->id || ! $business->agent_invite_only || $business->hasAdvertising()
            || $business->is_sandbox || ! $hire->operator_managed || $hire->status === 'cancelled') {
            return [];
        }
        $grants = AgentToolGrant::forCustomer($business)->whereJsonContains('hire_ids', $hire->id)
            ->when($only !== null, fn ($query) => $query->where('tool', $only));
        foreach ($grants->get() as $grant) {
            $expanded = in_array($grant->tool, ConnectorRegistry::LIVE, true) && ($grant->credentials['insights'] ?? false) === true;
            $roles = $grant->tool === ConnectorRegistry::FEEDS
                ? ConnectorRegistry::FEED_ROLES : (ConnectorRegistry::TOOLS[$grant->tool][2] ?? []);
            if (($expanded || in_array($hire->role, $roles, true)) && $this->validOwner($grant, $business)
                && self::matchesResource($grant, $business)) {
                $result[$grant->tool] = $grant;
            }
        }
        ksort($result);

        return $result;
    }

    public function current(AgentHire $hire, Customer $business, bool $checkClients = false): bool
    {
        if (! $business->agent_invite_only || $business->hasAdvertising() || $business->is_sandbox
            || ! isset($hire->settings['url'], $hire->settings['tool_ids']) || $hire->settings['url'] !== $business->website) {
            return false;
        }
        $grants = $this->forHire($hire, $business);

        return ($hire->settings['source_ids'] ?? []) === ($grants[ConnectorRegistry::FEEDS]->credentials['source_uuids'] ?? [])
            && $hire->settings['tool_ids'] == array_map(fn ($grant) => $grant->id, $grants)
            && (! $checkClients || array_all($grants, GoogleToolReader::currentClient(...)));
    }

    /** Once the website is known, which assigned grants are enough for a first report?
     *
     * @param  array<string, int>  $toolIds  Approved grant IDs by tool for this hire.
     */
    public static function readyFor(string $role, array $toolIds): bool
    {
        $connectedAds = isset($toolIds['google_ads']) || isset($toolIds['microsoft_ads']);
        $ads = $connectedAds || isset($toolIds['performance']);
        if (isset($toolIds[ConnectorRegistry::FEEDS]) && in_array($role, ConnectorRegistry::FEED_ROLES, true)) {
            return true;
        }

        return match ($role) {
            'seo_auditor', 'tag_manager', 'social_media_manager', 'content_marketing_manager' => true,
            'crm_lifecycle_manager' => isset($toolIds['hubspot']),
            'conversion_manager' => $connectedAds || isset($toolIds['ga4']) || isset($toolIds['events']) || isset($toolIds['hubspot']) || isset($toolIds['clarity']),
            'reporting_analyst' => $ads || isset($toolIds['clarity']) || isset($toolIds['ga4']) || isset($toolIds['hubspot']),
            'paid_media_manager' => $connectedAds || ($ads && isset($toolIds['budget'])),
            'competitor_analyst' => isset($toolIds['competitor']),
            'ad_creative_producer' => isset($toolIds['brief']),
            default => false,
        };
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
            if (! $hire->usesOwnerSetup()) {
                continue;
            }
            $grants = $this->forHire($hire, $business);
            $settings = ['invited' => true, 'url' => $business->website,
                'tool_ids' => array_map(fn ($grant) => $grant->id, $grants)];
            if (($hire->settings['url'] ?? null) === $business->website) {
                $settings += Pages\MonitorSettings::ownerOptions($hire);
            }
            $connectedAds = isset($grants['google_ads']) || isset($grants['microsoft_ads']);
            $ready = self::readyFor($hire->role, $settings['tool_ids']);
            if (isset($grants[ConnectorRegistry::FEEDS])) {
                $settings['source_ids'] = $grants[ConnectorRegistry::FEEDS]->credentials['source_uuids'];
            }
            if (isset($grants['competitor'])) {
                $settings['competitor_url'] = $grants['competitor']->resource_id;
            }
            if ($hire->settings == $settings) {
                continue;
            }
            $weekly = isset($grants[ConnectorRegistry::FEEDS]) || match ($hire->role) {
                'crm_lifecycle_manager', 'social_media_manager', 'content_marketing_manager' => true,
                'seo_auditor', 'tag_manager', 'competitor_analyst' => true,
                'conversion_manager' => $connectedAds || isset($grants['ga4']) || isset($grants['hubspot']) || isset($grants['clarity']),
                'paid_media_manager' => $connectedAds,
                'reporting_analyst' => $connectedAds || isset($grants['clarity']) || isset($grants['ga4']) || isset($grants['hubspot']),
                default => false,
            };
            app(AgentHires::class)->prepareInvitation($user, $business, $hire, $settings, $ready, $weekly);
        }
    }
}
