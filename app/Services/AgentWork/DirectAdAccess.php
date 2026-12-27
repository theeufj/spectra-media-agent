<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Models\EnabledPlatform;
use App\Services\GoogleAds\DirectAdReporting as GoogleReports;
use App\Services\MicrosoftAds\DirectAdReporting as MicrosoftReports;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Provider scopes inherit the user's rights. Keep the bearer token private
 * to account discovery and the two fixed reporting readers. Never hand it
 * to an agent, campaign service or arbitrary HTTP request.
 */
final class DirectAdAccess
{
    private const GOOGLE = GoogleReportingAccess::SCOPES['google_ads'];

    private const MICROSOFT = 'https://ads.microsoft.com/msads.manage';

    private const ENTRA = 'https://login.microsoftonline.com/common/oauth2/v2.0/';

    public function __construct(private AgentTools $tools, private SharedToolRead $shared) {}

    public static function configured(string $tool): bool
    {
        if (! in_array($tool, config('platform_architecture.agent_reporting.direct_providers'), true)) {
            return false;
        }
        $client = config("services.agent_ads.$tool");
        foreach (['client_id', 'client_secret'] as $field) {
            $value = $client[$field] ?? null;
            if (! is_string($value) || blank($value) || trim($value) !== $value) {
                return false;
            }
        }

        if (! filter_var($client['reporting_enabled'] ?? EnabledPlatform::isEnabled($tool), FILTER_VALIDATE_BOOL)) {
            return false;
        }

        return match ($tool) {
            'google_ads' => ! in_array($client['client_id'], [
                config('services.agent_google_login.client_id'), config('services.agent_google.client_id'), config('services.google.client_id'),
            ], true),
            'microsoft_ads' => ! in_array(strtolower($client['client_id']), [
                strtolower((string) config('microsoftads.client_id')), strtolower((string) config('knowledge_cloud.onedrive.client_id')),
            ], true)
                && config('microsoftads.environment') === 'production'
                && filled(config('microsoftads.developer_token')),
            default => false,
        };
    }

    /** Keep a scope under review off other owners' consent screens and scheduled reads. */
    public static function availableTo(string $tool, ?int $ownerId): bool
    {
        $testOwner = config("services.agent_ads.$tool.test_owner_id");

        return ($testOwner === null || $testOwner === '' || ($ownerId && (string) $testOwner === (string) $ownerId))
            && self::configured($tool);
    }

    public static function matches(Customer $business, string $tool, string $resource, #[\SensitiveParameter] array $credentials, int $ownerId, ?int $googleAuthorizationId = null): bool
    {
        return ($credentials['direct'] ?? null) === true && ($credentials['account'] ?? null) === $resource
            && (! isset($credentials['setup_status']) || ($tool === 'microsoft_ads' && MicrosoftReports::allowsSetupReports($business)))
            && self::availableTo($tool, $ownerId) && ($credentials['client_id'] ?? null) === config("services.agent_ads.$tool.client_id")
            && ($credentials['scope'] ?? null) === self::scope($tool)
            && ($googleAuthorizationId === null
                ? is_string($credentials['refresh_token'] ?? null) && filled($credentials['refresh_token'])
                : $tool === 'google_ads' && ($credentials['ads_client'] ?? false) === true)
            && preg_match($tool === 'google_ads' ? '/^\d{10}$/D' : '/^[1-9]\d{0,18}:[1-9]\d{0,18}$/D', $resource);
    }

    private static function scope(string $tool): string
    {
        return match ($tool) {
            'google_ads' => self::GOOGLE,
            'microsoft_ads' => self::MICROSOFT,
            default => throw new WorkUnavailable('ads_access', 'Unsupported advertising provider.'),
        };
    }

    private function reader(string $tool): GoogleReports|MicrosoftReports
    {
        return match ($tool) {
            'google_ads' => app(GoogleReports::class),
            'microsoft_ads' => app(MicrosoftReports::class),
            default => throw $this->unavailable(),
        };
    }

    public function consentUrl(string $tool, string $state, #[\SensitiveParameter] string $verifier, int $ownerId): string
    {
        if (! self::availableTo($tool, $ownerId)) {
            throw new WorkUnavailable('ads_access', 'Direct sign-in is unavailable for this source. Please contact SiteToSpend.');
        }
        if ($tool === 'google_ads') {
            return GoogleReportingAccess::url(config('services.agent_ads.google_ads.client_id'), route('agents.ads.callback', $tool), [self::GOOGLE], $state, $verifier);
        }

        return self::ENTRA.'authorize?'.http_build_query([
            'client_id' => config("services.agent_ads.$tool.client_id"),
            'redirect_uri' => route('agents.ads.callback', $tool),
            'response_type' => 'code',
            'scope' => self::MICROSOFT.' offline_access',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account', 'response_mode' => 'query',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function discover(string $tool, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, Customer $business): array
    {
        $token = $this->exchange($tool, [
            'grant_type' => 'authorization_code', 'redirect_uri' => route('agents.ads.callback', $tool),
            'code' => $code, 'code_verifier' => $verifier,
        ]);
        if (! isset($token['refresh_token'])) {
            throw new WorkUnavailable('ads_access', 'Ongoing access was not authorised. Reconnect and approve reporting access.');
        }
        $reader = $this->reader($tool);
        $resources = $reader instanceof MicrosoftReports
            ? $reader->discover($token['access_token'], $business)
            : $reader->discover($token['access_token']);
        if (! $resources) {
            throw new WorkUnavailable('ads_access', 'No accessible advertiser accounts found. Choose a user with direct access to the ad account.');
        }

        return ['resources' => $resources, 'credentials' => [
            'direct' => true, 'scope' => self::scope($tool), 'client_id' => config("services.agent_ads.$tool.client_id"),
            'refresh_token' => $token['refresh_token'],
        ]];
    }

    private function exchange(string $tool, #[\SensitiveParameter] array $parameters): array
    {
        if (! self::configured($tool)) {
            throw $this->unavailable();
        }

        $url = 'https://oauth2.googleapis.com/token';
        if ($tool === 'microsoft_ads') {
            $url = self::ENTRA.'token';
            $parameters['scope'] = self::MICROSOFT.' offline_access';
        }
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(7)
                ->post($url, $parameters + Arr::only(config("services.agent_ads.$tool"), ['client_id', 'client_secret']));
        } catch (\Illuminate\Http\Client\ConnectionException) {
            throw $this->unavailable();
        }
        $token = $response->json();
        // Require the requested advertising scope and reject combined grants.
        $scopes = explode(' ', is_string($token['scope'] ?? null) ? trim($token['scope']) : '');
        $scope = self::scope($tool);
        if (! $response->ok() || ! in_array($scope, $scopes, true)
            || array_diff($scopes, $tool === 'google_ads' ? [$scope] : [$scope, 'offline_access'])
            || ! is_string($token['access_token'] ?? null) || blank($token['access_token'])
            || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || blank($token['refresh_token'])))) {
            throw $this->unavailable();
        }

        return $token;
    }

    public function export(Customer $business, AgentHire $hire, AgentToolGrant $grant, string $period): string
    {
        $this->requireCurrent($business, $hire, $grant);
        $binding = hash('sha256', $grant->resource_id.':'.$business->currency_code.':'.$business->timezone);
        $csv = $this->shared->read($grant, 'direct:'.$period.':'.$binding, function () use ($business, $hire, $grant) {
            $token = $this->token($business, $hire, $grant);
            $reader = $this->reader($grant->tool);
            if ($reader instanceof MicrosoftReports) {
                // Reporting is asynchronous. Recheck consent before each poll and download.
                return $reader->export($business, $grant, $token, fn () => $this->requireCurrent($business, $hire, $grant));
            }

            return $reader->export($this->requireCurrent($business, $hire, $grant), $grant, $token);
        });
        // Permission may have changed during polling or while waiting for another worker.
        $this->requireCurrent($business, $hire, $grant);

        return $csv;
    }

    public static function canReviewCampaigns(AgentHire $hire, AgentToolGrant $grant): bool
    {
        return $grant->tool === 'google_ads' && ($grant->credentials['direct'] ?? null) === true
            && $hire->role === 'paid_media_manager' && $hire->customer_id === $grant->customer_id
            && filled($hire->uuid) && ($grant->credentials['campaign_review_for'] ?? null) === $hire->uuid
            && in_array($hire->id, $grant->hire_ids, true);
    }

    /** This read belongs to one hire only. Never put it into SharedToolRead. */
    public function campaignReview(Customer $business, AgentHire $hire, AgentToolGrant $grant): array
    {
        if (! self::canReviewCampaigns($hire, $grant)) {
            throw $this->unavailable();
        }
        $this->requireCurrent($business, $hire, $grant);
        $token = $this->token($business, $hire, $grant);
        $findings = app(GoogleReports::class)->campaignReview($this->requireCurrent($business, $hire, $grant), $grant, $token);
        $this->requireCurrent($business, $hire, $grant);

        return $findings;
    }

    private function token(Customer $business, AgentHire $hire, AgentToolGrant $grant): string
    {
        return $grant->google_authorization_id !== null
            ? GoogleReportingAccess::refresh($grant)
            : $this->refresh($business, $hire, $grant);
    }

    private function requireCurrent(Customer $business, AgentHire $hire, AgentToolGrant $grant): Customer
    {
        $workspace = $business->fresh();
        $agent = $workspace?->agentHires()->whereKey($hire->id)->where('status', 'active')->first();
        if (! $workspace || ! $agent || ! $grant->exists || $grant->isDirty()
            || ! config('agent_work.enabled') || $grant->customer_id !== $workspace->id
            || ! self::matches($workspace, $grant->tool, $grant->resource_id, $grant->credentials, $grant->user_id, $grant->google_authorization_id)
            || ($agent->settings['tool_ids'][$grant->tool] ?? null) !== $grant->id
            || ! ($this->tools->forHire($agent, $workspace)[$grant->tool] ?? null)?->is($grant)) {
            throw $this->unavailable();
        }

        return $workspace;
    }

    private function refresh(Customer $business, AgentHire $hire, AgentToolGrant $grant): string
    {
        // The same saved account can serve multiple agents. Always read the latest
        // refresh token under lock and keep a rotated replacement on this grant only.
        return DB::transaction(function () use ($business, $hire, $grant) {
            $current = AgentToolGrant::forCustomer($business)->whereKey($grant->id)
                ->where('user_id', $grant->user_id)->where('resource_id', $grant->resource_id)
                ->where('tool', $grant->tool)->lockForUpdate()->first();
            if (! $current) {
                throw $this->unavailable();
            }
            $this->requireCurrent($business, $hire, $current);
            $credentials = $current->credentials;
            $token = $this->exchange($current->tool, [
                'grant_type' => 'refresh_token', 'refresh_token' => $credentials['refresh_token'],
            ]);
            if (isset($token['refresh_token']) && $credentials['refresh_token'] !== $token['refresh_token']) {
                $credentials['refresh_token'] = $token['refresh_token'];
                $current->credentials = $credentials;
                $current->save();
            }

            return $token['access_token'];
        });
    }

    private function unavailable(): WorkUnavailable
    {
        return new WorkUnavailable('ads_access', 'Advertising access changed or expired. Review the selected account and reconnect if needed.');
    }
}
