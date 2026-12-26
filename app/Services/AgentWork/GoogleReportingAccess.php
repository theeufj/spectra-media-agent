<?php

namespace App\Services\AgentWork;

use App\Models\AgentGoogleAuthorization;
use App\Models\AgentToolGrant;
use App\Services\GoogleAds\DirectAdReporting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** OAuth for owner-selected Google reports. Never use login or manager credentials for a group. */
final class GoogleReportingAccess
{
    public const SCOPES = [
        'ga4' => 'https://www.googleapis.com/auth/analytics.readonly',
        'gtm' => 'https://www.googleapis.com/auth/tagmanager.readonly',
        'search_console' => 'https://www.googleapis.com/auth/webmasters.readonly',
        'google_ads' => 'https://www.googleapis.com/auth/adwords',
    ];

    public function __construct(private GoogleToolReader $google, private DirectAdReporting $ads) {}

    private static function client(bool $ads, int $ownerId): array
    {
        if ($ads && DirectAdAccess::availableTo('google_ads', $ownerId)) {
            return Arr::only(config('services.agent_ads.google_ads'), ['client_id', 'client_secret']);
        }
        if (! $ads && AgentGoogleClient::portalId() !== null) {
            return AgentGoogleClient::tools();
        }

        throw new WorkUnavailable('google_access', 'Google reporting access is unavailable for this selection.');
    }

    public static function matches(bool $ads, int $ownerId, ?string $clientId): bool
    {
        try {
            return self::client($ads, $ownerId)['client_id'] === $clientId;
        } catch (WorkUnavailable) {
            return false;
        }
    }

    public static function enabled(): bool
    {
        try {
            return AgentGoogleClient::portalId() !== null;
        } catch (WorkUnavailable) {
            return false;
        }
    }

    public static function url(string $clientId, string $callback, array $scopes, string $state, #[\SensitiveParameter] string $verifier): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $callback,
            'response_type' => 'code',
            'scope' => implode(' ', $scopes),
            'access_type' => 'offline',
            'prompt' => 'consent select_account',
            // Google merges previous grants across clients in a project. Accumulate
            // connections in this workspace instead, leaving other grants intact.
            'include_granted_scopes' => 'false',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function callback(bool $ads): string
    {
        return $ads ? route('agents.ads.callback', 'google_ads') : route('google.callback');
    }

    /** The Ads client and its review gate apply to every request that includes Ads. */
    public function begin(array $tools, int $ownerId, string $state, #[\SensitiveParameter] string $verifier): array
    {
        $ads = isset($tools['google_ads']);
        $client = self::client($ads, $ownerId);
        $scopes = array_intersect_key(self::SCOPES, $tools);

        return [$client['client_id'], self::url($client['client_id'], self::callback($ads), $scopes, $state, $verifier)];
    }

    public function discover(array $intent, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        $ads = $intent['ad'];
        $client = self::client($ads, $intent['user_id']);
        $requested = array_intersect_key(self::SCOPES, $intent['tools']);
        $token = self::exchange($client, $requested, [
            'grant_type' => 'authorization_code', 'redirect_uri' => self::callback($ads),
            'code' => $code, 'code_verifier' => $verifier,
        ]);
        if (! isset($token['refresh_token'])) {
            throw new WorkUnavailable('google_access', 'Google did not grant ongoing reporting access. Please try again.');
        }

        $sources = [];
        foreach ($intent['tools'] as $tool => $snapshot) {
            $resources = [];
            $error = null;
            if (! isset($token['granted'][$tool])) {
                $error = 'Permission was not granted for this source.';
            } else {
                try {
                    $resources = $tool === 'google_ads'
                        ? $this->ads->discover($token['access_token'])
                        : $this->google->resources($tool, $token['access_token']);
                    if (! $resources) {
                        $error = $tool === 'google_ads' ? 'No directly accessible advertiser accounts found.' : 'No accessible resources found.';
                    }
                } catch (WorkUnavailable $e) {
                    $error = $e->getMessage();
                }
            }
            $sources[$tool] = [
                'tool' => $tool, 'resources' => $resources, 'error' => $error,
                'insights' => $snapshot['sharing']['insights'] ?? false, 'funnel' => $snapshot['sharing']['funnel'] ?? null,
            ];
        }

        return ['sources' => $sources, 'credentials' => [
            'client_id' => $client['client_id'], 'ads_client' => $ads,
            'granted' => $token['granted'], 'refresh_token' => $token['refresh_token'],
        ]];
    }

    /** The token response, not the redirect query, determines what was actually approved. */
    public static function exchange(#[\SensitiveParameter] array $client, array $allowed, #[\SensitiveParameter] array $parameters, int $seconds = 7): array
    {
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout($seconds)
                ->post('https://oauth2.googleapis.com/token', $client + $parameters);
        } catch (ConnectionException) {
            throw new WorkUnavailable('google_access', 'Google could not be reached. Try again later.');
        }
        $token = $response->json();
        $scopes = is_string($token['scope'] ?? null) ? explode(' ', $token['scope']) : [];
        $granted = array_intersect($allowed, $scopes);
        // Allow granular consent, never surplus scopes or malformed scope lists.
        if (! $response->ok() || ! $granted || count($scopes) !== count($granted)
            || ! is_string($token['access_token'] ?? null) || ! preg_match('/^[!-~]+$/D', $token['access_token'])
            || (isset($token['refresh_token']) && (! is_string($token['refresh_token']) || blank($token['refresh_token'])))) {
            throw new WorkUnavailable('google_access', 'Google could not confirm the requested permissions. Please reconnect.');
        }

        return ['granted' => $granted] + Arr::only($token, ['access_token', 'refresh_token']);
    }

    /** Only the fixed reporting readers call this after checking the active resource and owner. */
    public static function refresh(AgentToolGrant $grant, int $seconds = 7): string
    {
        $access = DB::transaction(function () use ($grant, $seconds) {
            $auth = AgentGoogleAuthorization::forCustomer($grant->customer_id)->where('user_id', $grant->user_id)
                ->whereKey($grant->google_authorization_id)->lockForUpdate()->first();
            $stored = $auth?->credentials;
            $credentials = $grant->credentials;
            if (! $auth || ($stored['granted'][$grant->tool] ?? null) !== (self::SCOPES[$grant->tool] ?? false)
                || $stored['client_id'] !== $credentials['client_id'] || $stored['ads_client'] !== $credentials['ads_client']
                || ! AgentToolGrant::forCustomer($grant->customer_id)->whereKey($grant->id)
                    ->where('google_authorization_id', $auth->id)->where('user_id', $grant->user_id)
                    ->where('tool', $grant->tool)->where('resource_id', $grant->resource_id)->exists()) {
                throw new WorkUnavailable('google_access', 'This Google connection changed. Check your access.');
            }

            $client = self::client($stored['ads_client'], $grant->user_id);
            if ($client['client_id'] !== $stored['client_id']) {
                throw new WorkUnavailable('google_access', 'Google reporting access changed. Please reconnect.');
            }
            $token = self::exchange($client, $stored['granted'], [
                'grant_type' => 'refresh_token', 'refresh_token' => $stored['refresh_token'],
            ], $seconds);
            // Rotate once for the entire group. Never replace a sibling's grant or recipients.
            if (isset($token['refresh_token']) && $token['refresh_token'] !== $stored['refresh_token']) {
                $stored['refresh_token'] = $token['refresh_token'];
                $auth->credentials = $stored;
                $auth->save();
            }

            return isset($token['granted'][$grant->tool]) ? $token['access_token'] : null;
        });

        // A narrowed token can still be valid for a sibling. Commit any rotation
        // before reporting the missing permission to this reader.
        return $access ?? throw new WorkUnavailable('google_access', 'Google no longer allows access to this source.');
    }
}
