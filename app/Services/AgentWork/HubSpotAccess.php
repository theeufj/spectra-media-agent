<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class HubSpotAccess
{
    private const SCOPES = ['oauth', 'crm.objects.deals.read'];

    private const ENDPOINT = 'https://api.hubapi.com/oauth/2026-03/token';

    public static function configured(): bool
    {
        foreach (['client_id', 'client_secret'] as $field) {
            $value = config('services.agent_hubspot.'.$field);
            if (! is_string($value) || blank($value) || trim($value) !== $value) {
                return false;
            }
        }

        return true;
    }

    public static function currentClient(AgentToolGrant $grant): bool
    {
        if ($grant->tool !== 'hubspot') {
            return true;
        }
        $credentials = $grant->credentials;

        // Existing private-app tokens do not depend on the portal OAuth client.
        return isset($credentials['token']) || (self::configured()
            && ($credentials['client_id'] ?? null) === config('services.agent_hubspot.client_id'));
    }

    public function consentUrl(string $state): string
    {
        return 'https://app.hubspot.com/oauth/authorize?'.http_build_query([
            'client_id' => config('services.agent_hubspot.client_id'),
            'scope' => implode(' ', self::SCOPES),
            'redirect_uri' => route('agents.hubspot.callback'),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function connect(#[\SensitiveParameter] string $code): array
    {
        return $this->exchange(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => route('agents.hubspot.callback')]);
    }

    /** Check the original assignment and grant at each outbound read, including after waiting on the shared cache. */
    public function agentToken(AgentHire $hire, AgentToolGrant $grant): string
    {
        $active = AgentHire::forCustomer($grant->customer_id)->where('status', 'active')
            ->where('scope_version', $hire->scope_version)->with('customer')->find($hire->id);
        if (! $active || ! $active->customer instanceof Customer || ($active->settings['tool_ids']['hubspot'] ?? null) !== $grant->id) {
            throw $this->unavailable();
        }
        $current = app(AgentTools::class)->forHire($active, $active->customer, 'hubspot')['hubspot'] ?? null;
        if (! $current || ! $current->is($grant)) {
            throw $this->unavailable();
        }

        return $this->token($current);
    }

    public function token(AgentToolGrant $grant): string
    {
        if ($grant->tool !== 'hubspot' || ! self::currentClient($grant)) {
            throw $this->unavailable();
        }
        $credentials = $grant->credentials;
        if (isset($credentials['token'])) {
            return $credentials['token'];
        }
        if (($credentials['expires_at'] ?? 0) > now()->addMinute()->timestamp) {
            return $credentials['access_token'];
        }

        // Several agents can run at once. Check again under the grant lock
        // so only the first worker refreshes, including when the token rotates.
        return DB::transaction(function () use ($grant) {
            $current = AgentToolGrant::forCustomer($grant->customer_id)->whereKey($grant->id)
                ->where('tool', 'hubspot')->where('user_id', $grant->user_id)->where('resource_id', $grant->resource_id)
                ->lockForUpdate()->first();
            if (! $current || ! self::currentClient($current)) {
                throw $this->unavailable();
            }
            $stored = $current->credentials;
            if ($stored['expires_at'] <= now()->addMinute()->timestamp) {
                $fresh = $this->exchange(['grant_type' => 'refresh_token', 'refresh_token' => $stored['refresh_token']]);
                if ($fresh['hub_id'] !== $current->resource_id) {
                    throw $this->unavailable();
                }
                $current->credentials = $fresh + array_intersect_key($stored, ['insights' => true]);
                $current->save();
            }

            return $current->credentials['access_token'];
        });
    }

    private function exchange(#[\SensitiveParameter] array $form): array
    {
        if (! self::configured()) {
            throw $this->unavailable();
        }
        $client = config('services.agent_hubspot.client_id');
        $start = now()->timestamp;
        try {
            $response = Http::asForm()->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(7)
                ->post(self::ENDPOINT, $form + [
                    'client_id' => $client, 'client_secret' => config('services.agent_hubspot.client_secret'),
                ]);
        } catch (ConnectionException) {
            throw new WorkUnavailable('hubspot_access', 'HubSpot could not be reached. Please try again later.');
        }

        $data = $response->json();
        $scopes = $data['scopes'] ?? null;
        $hub = $data['hub_id'] ?? null;
        $refresh = $data['refresh_token'] ?? $form['refresh_token'] ?? null;
        if (! $response->ok() || ! is_string($data['token_type'] ?? null) || strtolower($data['token_type']) !== 'bearer'
            || ! is_array($scopes) || ! array_is_list($scopes) || ! in_array('crm.objects.deals.read', $scopes, true)
            || array_filter($scopes, fn ($scope) => ! in_array($scope, self::SCOPES, true))
            || (! is_int($hub) && ! is_string($hub)) || ! preg_match('/^[1-9][0-9]*$/D', (string) $hub)
            || ! is_int($data['expires_in'] ?? null) || $data['expires_in'] <= 60
            || ! is_string($data['access_token'] ?? null) || ! preg_match('/^[!-~]+$/D', $data['access_token'])
            || ! is_string($refresh) || ! preg_match('/^[!-~]+$/D', $refresh)) {
            throw $this->unavailable();
        }

        return [
            'client_id' => $client, 'hub_id' => (string) $hub,
            'access_token' => $data['access_token'], 'refresh_token' => $refresh,
            'expires_at' => $start + min($data['expires_in'], 1800),
        ];
    }

    private function unavailable(): WorkUnavailable
    {
        return new WorkUnavailable('hubspot_access', 'HubSpot could not confirm read-only access to deals. Please reconnect HubSpot.');
    }
}
