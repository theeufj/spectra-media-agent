<?php

namespace App\Services\Billing;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\User;
use App\Services\GoogleAds\BillingSetupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An explicit operator registration for the in-house advertiser's existing Google payer. */
final class HouseGoogleDirectPayer
{
    private const SETTING = 'billing.house_google_direct_payer_v1';

    public function register(Customer $workspace, User $owner, string $workspaceUuid, string $account, string $currency, string $sourceEnding): void
    {
        if (! app()->runningInConsole() || auth()->id() !== $owner->id || ! preg_match('/^\d{4}$/D', $sourceEnding)) {
            throw new \DomainException('An authenticated workspace owner must confirm the Google payments account in the operator console.');
        }

        $current = $workspace->fresh();
        $this->assertRegistrationScope($current, $owner, $workspaceUuid, $account, $currency);
        $proof = app(BillingSetupService::class, ['customer' => $current])->payerEvidence($account);
        if (($proof['currency'] ?? null) !== $currency || ! $this->validSource($proof['source'] ?? null)
            || substr($proof['source'], -4) !== $sourceEnding) {
            throw new \DomainException('Google did not verify the authorized payments account and currency.');
        }
        if (in_array($proof['source'], config('billing.agency_funding_sources.google', []), true)) {
            throw new \DomainException('This Google payments account is registered for agency funding.');
        }

        DB::transaction(function () use ($workspace, $owner, $workspaceUuid, $account, $currency, $proof, $sourceEnding): void {
            $current = Customer::query()->lockForUpdate()->find($workspace->id);
            $this->assertRegistrationScope($current, $owner, $workspaceUuid, $account, $currency);
            $digest = $this->digest($current, $account, $currency, $proof['source']);
            // A second registration may confirm the same owner-authorized binding but cannot replace it.
            $setting = Setting::query()->firstOrCreate(['key' => self::SETTING], [
                'value' => $digest, 'type' => 'string', 'description' => 'Verified in-house Google direct payer binding.',
            ]);
            if (! hash_equals((string) $setting->value, $digest)) {
                throw new \DomainException('A different in-house Google payer is already registered.');
            }
            if ($setting->wasRecentlyCreated) {
                ActivityLog::log('house_google_direct_payer_registered', 'Confirmed direct Google billing for the in-house advertising workspace.', $current,
                    ['google_account' => $account, 'payments_account_ending' => $sourceEnding, 'currency' => $currency]);
            }
        });
    }

    /** Match a fresh provider result. No plaintext payments account ID is stored or returned. */
    public function recognizes(Customer $workspace, string $account, array $proof): bool
    {
        if (! $workspace->exists || $workspace->tenant_key !== 'sitetospend' || ! $this->validSource($proof['source'] ?? null)) {
            return false;
        }
        // Bypass the generic settings cache so revocation is visible to long-running workers.
        $registered = Setting::query()->where('key', self::SETTING)->value('value');

        if (! is_string($registered)) {
            return false;
        }
        $current = $workspace->fresh();

        return $current && $current->uuid === $workspace->uuid && $this->eligible($current, $account, $proof['currency'] ?? '')
            && hash_equals($registered, $this->digest($current, $account, $proof['currency'], $proof['source']));
    }

    /** @phpstan-assert Customer $workspace */
    private function assertRegistrationScope(?Customer $workspace, User $owner, string $workspaceUuid, string $account, string $currency): void
    {
        if (! $workspace || ! Str::isUuid($workspaceUuid) || $workspace->uuid !== $workspaceUuid || ! $this->eligible($workspace, $account, $currency)
            || ! $owner->hasRole('admin') || ! $workspace->users()->whereKey($owner->id)->wherePivot('role', 'owner')->exists()
            || Customer::query()->whereKeyNot($workspace->id)->whereRaw("replace(google_ads_customer_id, '-', '') = ?", [$account])->exists()) {
            throw new \DomainException('The in-house workspace, its owner, Google account or currency does not match the authorization.');
        }
    }

    private function eligible(Customer $workspace, string $account, string $currency): bool
    {
        return $workspace->exists && ! $workspace->is_sandbox && ! $workspace->trashed() && $workspace->tenant_key === 'sitetospend'
            && $workspace->service_type === 'managed' && $workspace->google_ads_link_status === 'active'
            && preg_match('/^\d{10}$/D', $account) === 1 && $workspace->cleanGoogleCustomerId() === $account
            && preg_match('/^[A-Z]{3}$/D', $currency) === 1 && $workspace->currency_code === $currency
            && $workspace->plan()->where('slug', 'sitetospend_internal')->exists();
    }

    private function validSource(mixed $source): bool
    {
        return is_string($source) && preg_match('/^\d{16}$/D', $source) === 1;
    }

    private function digest(Customer $workspace, string $account, string $currency, string $source): string
    {
        return hash_hmac('sha256', json_encode([self::SETTING, $workspace->id, $workspace->uuid, $workspace->tenant_key, $account, $currency, $source], JSON_THROW_ON_ERROR),
            app('encrypter')->getKey());
    }
}
