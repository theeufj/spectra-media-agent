<?php

namespace App\Services\AgentWork;

use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

/** Two distinct clients in the agent project. Never change the platform driver. */
final class AgentGoogleClient
{
    /** @return array{client_id:string,client_secret:string}|null */
    private static function dedicated(bool $login): ?array
    {
        $toolId = config('services.agent_google.client_id');
        $toolSecret = config('services.agent_google.client_secret');
        $loginId = config('services.agent_google_login.client_id');
        $loginSecret = config('services.agent_google_login.client_secret');
        if (blank($toolId) && blank($toolSecret) && blank($loginId) && blank($loginSecret)) {
            return null;
        }

        foreach ([$toolId, $toolSecret, $loginId, $loginSecret] as $value) {
            if (! is_string($value) || blank($value) || trim($value) !== $value) {
                throw new WorkUnavailable('google_access', 'Google access is unavailable. Please contact SiteToSpend.');
            }
        }
        if ($toolId === $loginId || $toolSecret === $loginSecret) {
            throw new WorkUnavailable('google_access', 'Google access is unavailable. Please contact SiteToSpend.');
        }

        return $login
            ? ['client_id' => $loginId, 'client_secret' => $loginSecret]
            : ['client_id' => $toolId, 'client_secret' => $toolSecret];
    }

    public static function identity(): Provider
    {
        $client = self::dedicated(login: true);

        return $client
            ? Socialite::buildProvider(GoogleProvider::class, $client + ['redirect' => route('google.callback')])
            : Socialite::driver('google');
    }

    /** @return array{client_id:string,client_secret:string} */
    public static function tools(): array
    {
        $client = self::dedicated(login: false);
        if ($client) {
            return $client;
        }

        $id = config('services.google.client_id');
        $secret = config('services.google.client_secret');
        if (! $id || ! $secret) {
            throw new WorkUnavailable('google_access', 'Google tool access is unavailable. Please contact SiteToSpend.');
        }

        return ['client_id' => $id, 'client_secret' => $secret];
    }

    /** Invitations and grants issued with the original client have no portal ID. */
    public static function portalId(bool $login = false): ?string
    {
        return self::dedicated($login)['client_id'] ?? null;
    }

    public static function matches(?string $portalId, bool $login = false): bool
    {
        try {
            return self::portalId($login) === $portalId;
        } catch (WorkUnavailable) {
            return false;
        }
    }
}
