<?php

namespace App\Services\MicrosoftAds;

use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Owner-authorised reads only. Never authenticate through the campaign manager. */
final class DirectAdReporting
{
    private const DISCOVERY = 'https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/';

    private const PAGE_SIZE = 1000;

    public static function allowsSetupReports(?Customer $business): bool
    {
        $uuid = config('services.agent_ads.microsoft_ads.setup_workspace_uuid');

        return is_string($uuid) && Str::isUuid($uuid) && $business?->uuid === $uuid;
    }

    /** @return list<array{id: string, name: string, setup_status?: string}> */
    public function discover(#[\SensitiveParameter] string $accessToken, ?Customer $business = null): array
    {
        try {
            $developerToken = $this->developerToken($accessToken);
            $client = Http::acceptJson()->withToken($accessToken)->withHeaders(['DeveloperToken' => $developerToken])
                ->withoutRedirecting()->connectTimeout(2)->timeout(5);
            // Null asks Microsoft for the signed-in user, never a user supplied by the browser.
            $user = $client->post(self::DISCOVERY.'User/Query', ['UserId' => null]);
            $userId = $this->id($user->json('User.Id'));
            if (! $user->ok() || ! $userId) {
                throw new \UnexpectedValueException;
            }

            $choices = [];
            $allowSetup = self::allowsSetupReports($business);
            for ($page = 0; $page < 5; $page++) {
                $response = $client->post(self::DISCOVERY.'Accounts/Search', [
                    'Predicates' => [['Field' => 'UserId', 'Operator' => 'Equals', 'Value' => $userId]],
                    'Ordering' => [['Field' => 'Id', 'Order' => 'Ascending']],
                    'PageInfo' => ['Index' => $page, 'Size' => self::PAGE_SIZE],
                ]);
                $accounts = $response->json('Accounts');
                if (! $response->ok() || ! is_array($accounts) || ! array_is_list($accounts)) {
                    throw new \UnexpectedValueException;
                }

                foreach ($accounts as $account) {
                    $customerId = $this->id($account['ParentCustomerId'] ?? null);
                    $accountId = $this->id($account['Id'] ?? null);
                    $status = $account['AccountLifeCycleStatus'] ?? null;
                    $setup = $allowSetup && in_array($status, ['Draft', 'Pending'], true);
                    if (! $customerId || ! $accountId || (! $setup && ! in_array($status, ['Active', 'Pause'], true))) {
                        continue;
                    }
                    $id = $customerId.':'.$accountId;
                    $name = is_string($account['Name'] ?? null) ? Str::squish($account['Name']) : '';
                    $choices[$id] = ['id' => $id, 'name' => Str::limit($name ?: 'Microsoft Advertising', 150).' · '.$accountId];
                    if ($setup) {
                        $choices[$id]['name'] .= ' · '.$status.' (test)';
                        $choices[$id]['setup_status'] = $status;
                    }
                }
                if (count($accounts) < self::PAGE_SIZE) {
                    return array_values($choices);
                }
            }
        } catch (\Throwable) {
            // Do not surface raw account data, HTTP headers or credentials on failure.
            throw new WorkUnavailable('microsoft_ads_access', 'Microsoft Advertising could not list your accounts. Check your access and try again.');
        }

        throw new WorkUnavailable('microsoft_ads_accounts', 'Too many Microsoft Advertising accounts. Sign in with an account that has access to fewer advertisers.');
    }

    /** @param  \Closure(): Customer  $currentBusiness */
    public function export(Customer $business, AgentToolGrant $grant, #[\SensitiveParameter] string $accessToken, \Closure $currentBusiness): string
    {
        $ids = explode(':', (string) $grant->resource_id);
        if (! $business->id || $grant->customer_id !== $business->id || $grant->tool !== 'microsoft_ads'
            || (isset($grant->credentials['setup_status']) && ! self::allowsSetupReports($business))
            || ($grant->credentials['direct'] ?? false) !== true || count($ids) !== 2 || ! $this->id($ids[0]) || ! $this->id($ids[1])) {
            throw new WorkUnavailable('microsoft_ads_access', 'Review the Microsoft Advertising account connected to this business.');
        }

        return (new AccountPerformanceReport)->export(
            $grant, $accessToken, $this->developerToken($accessToken), $currentBusiness,
        );
    }

    private function developerToken(#[\SensitiveParameter] string $accessToken): string
    {
        $token = config('microsoftads.developer_token');
        if (! is_string($token) || ! preg_match('/^[!-~]+$/D', $token) || ! preg_match('/^[!-~]+$/D', $accessToken)) {
            throw new WorkUnavailable('microsoft_ads_access', 'Check your Microsoft Advertising connection.');
        }

        return $token;
    }

    private function id(mixed $value): ?string
    {
        if ((! is_int($value) && ! is_string($value)) || ! preg_match('/^[1-9][0-9]{0,18}$/D', (string) $value)) {
            return null;
        }

        return (string) (int) $value === (string) $value ? (string) $value : null;
    }
}
