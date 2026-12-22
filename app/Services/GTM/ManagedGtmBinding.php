<?php

namespace App\Services\GTM;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Support\Facades\DB;

/** Website detection alone can never establish permission to read or edit a container. */
final readonly class ManagedGtmBinding
{
    public function __construct(private GTMContainerService $gtm, private AgentCatalogue $catalogue) {}

    /** Attach an existing platform container without calling the campaign provisioner. */
    public function bind(Customer $business, string $number, string $publicId): void
    {
        $path = 'accounts/'.$this->account().'/containers/'.$number;
        if (! preg_match('/^[1-9]\d{0,29}$/D', $number) || ! preg_match('/^GTM-[A-Z0-9]{1,36}$/D', $publicId)
            || ! $this->catalogue->enabledFor($business->id) || ! $this->host($business) || $business->is_sandbox) {
            throw $this->unavailable();
        }
        $this->gtm->reviewSession($path, 20)->verifyContainer($publicId, $this->host($business));
        DB::transaction(function () use ($business, $path, $publicId) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['agent-gtm:'.$path]);
            $current = Customer::where('is_sandbox', false)->lockForUpdate()->findOrFail($business->id);
            $config = $current->gtm_config ?? [];
            if (! $this->catalogue->enabledFor($current->id) || $this->host($current) !== $this->host($business)
                || ($current->gtm_container_id && $current->gtm_container_id !== $publicId)
                || ($current->gtm_account_id && (string) $current->gtm_account_id !== $this->account())
                || ($config['container_id'] ?? $publicId) !== $publicId
                || ($config['container_path'] ?? $path) !== $path
                || ($config['customer_uuid'] ?? $current->uuid) !== $current->uuid
                || (string) ($config['account_id'] ?? $this->account()) !== $this->account()
                || ($current->hasAdvertising() && ($config['container_path'] ?? null) !== $path)
                || $this->shared($current, $publicId, $path)) {
                throw $this->unavailable();
            }
            $current->gtm_container_id = $publicId;
            $current->gtm_account_id = $this->account();
            $current->gtm_config = array_merge($config, [
                'account_id' => $this->account(), 'container_path' => $path,
                'container_id' => $publicId, 'customer_uuid' => $current->uuid,
                'agent_host' => $this->host($current),
            ]);
            $current->save();
        });
    }

    /** Recheck the persistent binding, including deleted businesses, on each operation. */
    public function path(AgentHire $hire, bool $write = false): string
    {
        $business = Customer::where('is_sandbox', false)->find($hire->customer_id);
        $publicId = $hire->settings['container_id'] ?? '';
        $account = $this->account();
        if (! $business || ! $this->catalogue->enabledFor($business->id)
            || $hire->role !== 'tag_manager' || ! $hire->operator_managed || $hire->status !== 'active'
            || empty($hire->settings['managed_gtm']) || empty($hire->settings['monitor'])
            || ! MonitorSettings::matches($business, $hire->settings['url'])
            || ! preg_match('/^GTM-[A-Z0-9]{1,36}$/D', $publicId)
            || $business->gtm_container_id !== $publicId || (string) $business->gtm_account_id !== $account
            || ($write && $business->hasAdvertising())) {
            throw $this->unavailable();
        }
        $config = $business->gtm_config ?? [];
        $path = $config['container_path'] ?? '';
        if (($config['customer_uuid'] ?? null) !== $business->uuid
            || ($config['container_id'] ?? null) !== $publicId
            || (string) ($config['account_id'] ?? '') !== $account
            || ($config['agent_host'] ?? null) !== $this->host($business)
            || ! preg_match('#^accounts/'.$account.'/containers/[1-9]\d{0,29}$#D', $path)
            || $this->shared($business, $publicId, $path)) {
            throw $this->unavailable();
        }

        return $path;
    }

    private function shared(Customer $business, string $publicId, string $path): bool
    {
        return Customer::withTrashed()->whereKeyNot($business->id)
            ->where(fn ($q) => $q->where('gtm_container_id', $publicId)
                ->orWhere('gtm_config->container_id', $publicId)->orWhere('gtm_config->container_path', $path))
            ->exists();
    }

    private function host(Customer $business): string
    {
        return strtolower((string) parse_url($business->website ?? '', PHP_URL_HOST));
    }

    private function account(): string
    {
        $account = (string) config('services.gtm.platform_account_id');
        if (! preg_match('/^[1-9]\d{0,29}$/D', $account)) {
            throw $this->unavailable();
        }

        return $account;
    }

    private function unavailable(): WorkUnavailable
    {
        return new WorkUnavailable('gtm_access', 'Check the business website and its exclusive managed container binding before continuing.');
    }
}
