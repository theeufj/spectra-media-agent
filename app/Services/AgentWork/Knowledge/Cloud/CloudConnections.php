<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use App\Models\AgentKnowledgeConnection as Connection;
use App\Models\AgentKnowledgeSource;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class CloudConnections
{
    public const NAMES = ['google' => 'Google Drive', 'onedrive' => 'OneDrive', 'notion' => 'Notion'];

    public function __construct(private AgentTools $tools) {}

    public function provider(string $key): CloudProvider
    {
        return match ($key) {
            'google' => app(GoogleDrive::class),
            'onedrive' => app(OneDrive::class),
            'notion' => app(Notion::class),
            default => abort(404),
        };
    }

    public function options(Customer $business, User $user): array
    {
        $connections = Connection::forCustomer($business)->get()->keyBy('provider');
        $options = [];
        foreach (self::NAMES as $key => $name) {
            $provider = $this->provider($key);
            $viewer = $key === 'google' ? app(GoogleDrive::class)->viewer($business->uuid) : null;
            $configured = $provider->configured() && ($key !== 'google' || $viewer);
            $connection = $connections->get($key);
            $usable = $connection && $connection->user_id === $user->id && $configured;
            $options[] = [
                'key' => $key, 'name' => $name, 'configured' => $configured, 'viewer' => $viewer,
                'connection' => $connection?->uuid,
                'connectUrl' => route('agents.knowledge.cloud.connect', [$business, $key]),
                'browseUrl' => $usable ? route('agents.knowledge.cloud.browse', [$business, $connection]) : null,
                'importUrl' => $usable ? route('agents.knowledge.cloud.import', [$business, $connection]) : null,
                'disconnectUrl' => $connection ? route('agents.knowledge.cloud.disconnect', [$business, $connection]) : null,
            ];
        }

        return $options;
    }

    public function connect(User $owner, Customer $business, string $key, #[\SensitiveParameter] array $credentials): void
    {
        DB::transaction(function () use ($owner, $business, $key, $credentials) {
            $locked = Customer::lockForUpdate()->findOrFail($business->id);
            $this->tools->requireOwner($owner, $locked);
            if (Connection::forCustomer($locked)->where('provider', $key)->exists()) {
                throw ValidationException::withMessages(['cloud' => 'This service is already linked. Refresh the page to see it.']);
            }
            (new Connection)->forceFill([
                'provider' => $key, 'credentials' => $credentials, 'customer_id' => $locked->id, 'user_id' => $owner->id,
            ])->save();
        });
    }

    /** Serialize refresh-token rotation across all jobs for one connected account. */
    public function credentials(Connection $connection): array
    {
        return Cache::lock('knowledge-renew:'.$connection->uuid, 90)->block(10, function () use ($connection) {
            $fresh = Connection::forCustomer($connection->customer_id)->find($connection->id);
            if (! $fresh || $fresh->user_id !== $connection->user_id) {
                throw new CloudFailure('This connection no longer exists.', true);
            }
            $provider = $this->provider($fresh->provider);
            $credentials = $fresh->credentials;
            try {
                $business = $this->ownerBusiness($fresh);
                if (! $provider->configured() || ($fresh->provider === 'google' && (($credentials['viewer'] ?? '') !== app(GoogleDrive::class)->viewer($business->uuid)))) {
                    throw new CloudFailure('This service is unavailable. Check the connection with SiteToSpend.', true);
                }
                $next = $provider->renew($credentials);
                $this->ownerBusiness($fresh);
            } catch (CloudFailure $e) {
                if ($e->revoked) {
                    $this->suspend($fresh, $e->getMessage());
                }
                throw $e;
            }
            if ($next !== $credentials) {
                $fresh->forceFill(['credentials' => $next])->save();
            }

            return $next;
        });
    }

    private function ownerBusiness(Connection $connection): Customer
    {
        $business = Customer::find($connection->customer_id);
        if (! $business || ! Connection::forCustomer($business)->whereKey($connection->id)->where('user_id', $connection->user_id)->exists()
            || ! $business->users()->whereKey($connection->user_id)->wherePivot('role', 'owner')
                ->whereNotNull('email_verified_at')->whereNull('banned_at')->exists()) {
            throw new CloudFailure('The account or owner changed. Reconnect this service.', true);
        }

        return $business;
    }

    /** A denied token renewal applies to the whole account. File errors affect only one document. */
    private function suspend(Connection $connection, string $message): void
    {
        DB::transaction(function () use ($connection, $message) {
            $sources = AgentKnowledgeSource::forCustomer($connection->customer_id)->where('cloud_connection_id', $connection->id)
                ->whereNotNull('sync_after')->orderBy('id')->lockForUpdate()->get();
            foreach ($sources as $source) {
                $source->chunks()->delete();
                $source->forceFill(['version' => $source->version + 1, 'status' => 'failed', 'error' => $message, 'sync_error' => $message, 'sync_after' => null])->save();
            }
        });
    }

    /** Never accept a remote ID, arbitrary URL or provider continuation supplied by the browser. */
    public function browse(Connection $connection, array $data): array
    {
        $query = $data['query'] ?? '';
        $folder = $this->open($connection, $data['folder'] ?? null, 'folder');
        $cursor = $this->open($connection, $data['cursor'] ?? null, 'cursor');
        $results = $this->provider($connection->provider)->browse($this->credentials($connection), $query, $folder, $cursor);
        $this->ownerBusiness($connection);
        $items = [];
        foreach ($results['items'] as $item) {
            $items[] = ['id' => $this->seal($connection, $item['id'], $item['folder'] ? 'folder' : 'file'),
                'title' => $item['title'], 'folder' => $item['folder']];
        }

        return ['items' => $items, 'cursor' => $results['cursor'] ? $this->seal($connection, $results['cursor'], 'cursor') : null];
    }

    private function seal(Connection $connection, string $value, string $kind): string
    {
        return Crypt::encryptString(json_encode([$connection->uuid, $kind, $value, now()->addMinutes(20)->timestamp], JSON_THROW_ON_ERROR));
    }

    public function open(Connection $connection, ?string $token, string $kind): ?string
    {
        if ($token === null) {
            return null;
        }
        try {
            [$uuid,$type,$value,$until] = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
            if ($uuid === $connection->uuid && $type === $kind && is_string($value) && filled($value) && is_int($until) && $until > now()->timestamp) {
                return $value;
            }
        } catch (Throwable) {
            // Invalid and expired selections have the same recovery path.
        }
        throw ValidationException::withMessages(['cloud' => 'This selection expired or changed. Open the document list again.']);
    }
}
