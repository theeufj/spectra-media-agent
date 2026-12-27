<?php

namespace App\Services\AgentWork\Mcp;

use App\Models\AgentConnection;
use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentTools;
use App\Services\Creative\StudioWorkspace;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Client;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final readonly class Connections
{
    public const SCOPE = 'agents:read';

    public const INVESTIGATE_SCOPE = 'agents:investigate';

    public const CREATIVE_SCOPE = 'agents:creative';

    public const SCOPES = [self::SCOPE, self::INVESTIGATE_SCOPE, self::CREATIVE_SCOPE];

    public function __construct(
        private AgentCatalogue $catalogue,
        private AgentTools $tools,
        private StudioWorkspace $studio,
    ) {}

    /** @return list<string> Canonical order for consent, issuance and signed token checks. */
    public static function scopes(bool $canInvestigate, bool $canCreate): array
    {
        return [
            self::SCOPE,
            ...($canInvestigate ? [self::INVESTIGATE_SCOPE] : []),
            ...($canCreate ? [self::CREATIVE_SCOPE] : []),
        ];
    }

    /** A paused or replaced producer loses Studio access while reports remain readable. */
    public function creativeHire(AgentConnection $grant): ?AgentHire
    {
        if (! $grant->can_create || ! $grant->customer || ! $grant->owner || ! $this->canConnect($grant->owner, $grant->customer)) {
            return null;
        }
        $hire = $this->studio->hire($grant->customer);

        return $hire && $grant->allowsCreative($hire) ? $hire : null;
    }

    public function businesses(User $user): array
    {
        return $user->customers()->wherePivot('role', 'owner')->where('agent_invite_only', true)
            ->where('advertising_enabled', false)->where('is_sandbox', false)->orderBy('name')->get()
            ->filter(fn (Customer $business) => $this->canConnect($user, $business))
            ->map(fn (Customer $business) => [
                ...$business->only(['uuid', 'name']),
                'agents' => $this->options($business, $this->hires($business)),
            ])->filter(fn ($row) => $row['agents'])->values()->all();
    }

    /** @param Collection<string, AgentHire> $hires */
    public function options(Customer $business, Collection $hires): array
    {
        $producer = $hires->contains('role', 'ad_creative_producer') ? $this->studio->hire($business) : null;

        return $hires->map(fn (AgentHire $hire) => [
            ...$hire->only(['uuid', 'status']), 'name' => $this->catalogue->name($hire->role),
            'studio' => $hire->id === $producer?->id,
        ])->values()->all();
    }

    private function canConnect(User $user, Customer $business): bool
    {
        try {
            $this->tools->requireOwner($user, $business);

            return true;
        } catch (AuthorizationException|HttpExceptionInterface) {
            return false;
        }
    }

    /**
     * Pausing a schedule keeps past reports readable. A replacement hire needs new consent.
     * For delegation, verify the exact assignment and role under the same lock used to start work.
     *
     * @return Collection<string, AgentHire>
     */
    public function hires(Customer $business, ?AgentConnection $grant = null, ?array $lockRoles = null): Collection
    {
        $query = $business->agentHires()->where('operator_managed', true)
            ->whereIn('status', ['pending', 'active', 'paused'])
            ->whereIn('role', array_keys(config('agent_work.roles')))->orderBy('id');
        if ($grant) {
            $query->whereIn('uuid', array_keys($grant->assignments));
        }
        if ($lockRoles !== null) {
            $query->whereIn('role', $lockRoles)->lockForUpdate();
        } else {
            $query->select(['id', 'customer_id', 'uuid', 'role', 'status']);
        }
        $hires = $query->get()->toBase()->keyBy('uuid');

        return $grant ? $hires->filter(fn (AgentHire $hire) => ($grant->assignments[$hire->uuid] ?? null) === $hire->role) : $hires;
    }

    public function grant(User $user, Customer $business, string $clientId, array $selection, bool $canInvestigate = false, bool $canCreate = false): AgentConnection
    {
        $connection = $this->newConnection($user, $business, $selection, 90, $canInvestigate, $canCreate);
        $connection->forceFill(['client_id' => $clientId])->save();

        return $connection;
    }

    /** @return array{connection: AgentConnection, token: string} */
    public function issueToken(User $user, Customer $business, array $selection, string $name, int $days, bool $canInvestigate = false, bool $canCreate = false): array
    {
        $connection = $this->newConnection($user, $business, $selection, $days, $canInvestigate, $canCreate);
        $token = 'sts_mcp_'.Str::random(64);
        $connection->forceFill(['token_name' => $name, 'token_hash' => hash('sha256', $token)])->save();
        Log::info('Personal agent connection approved', ['connection' => $connection->uuid, 'count' => count($selection), 'can_investigate' => $canInvestigate, 'can_create' => $canCreate]);

        return ['connection' => $connection, 'token' => $token];
    }

    private function newConnection(User $user, Customer $business, array $selection, int $days, bool $canInvestigate, bool $canCreate): AgentConnection
    {
        $this->tools->requireOwner($user, $business);
        $selected = $this->hires($business)->only($selection);
        abort_if(! $selection || count($selection) !== $selected->count(), 404);

        $connection = (new AgentConnection)->forceFill([
            'customer_id' => $business->id, 'user_id' => $user->id,
            'can_investigate' => $canInvestigate, 'can_create' => $canCreate,
            'assignments' => $selected->pluck('role', 'uuid')->all(), 'expires_at' => now()->addDays($days),
        ]);
        if ($canCreate) {
            $hire = $this->studio->hire($business);
            if (! $hire || ! $connection->allowsCreative($hire)) {
                throw ValidationException::withMessages(['can_create' => 'Select the current Ad Creative Producer with access to Creative Studio.']);
            }
        }

        return $connection;
    }

    public function authenticate(ServerRequestInterface $request): ?AgentConnection
    {
        // Only dedicated MCP bearer credentials work here. No session or
        // general API guard, even if the caller also sends a portal cookie.
        $query = AgentConnection::active()->with(['customer', 'owner']);
        if (preg_match('/^Bearer (sts_mcp_[a-z0-9]{64})$/iD', $request->getHeaderLine('Authorization'), $match)) {
            $grant = $query->whereNull('client_id')->where('token_hash', hash('sha256', $match[1]))->first();
        } else {
            try {
                $verified = app(ResourceServer::class)->validateAuthenticatedRequest($request);
            } catch (OAuthServerException) {
                return null;
            }
            $grant = $query->whereNotNull('client_id')->where('uuid', $verified->getAttribute('oauth_user_id'))
                ->where('client_id', $verified->getAttribute('oauth_client_id'))->first();
            // Both the signed token and the owner's grant must allow the same operations.
            if (! $grant || $verified->getAttribute('oauth_scopes') !== self::scopes($grant->can_investigate, $grant->can_create)) {
                return null;
            }
        }

        if (! $grant || ! $grant->customer || ! $grant->owner || ! $this->canConnect($grant->owner, $grant->customer)) {
            return null;
        }

        return $grant;
    }

    public function revoke(AgentConnection $connection): void
    {
        DB::transaction(function () use ($connection) {
            if ($connection->client_id === null) {
                $connection->forceFill(['token_hash' => null, 'revoked_at' => now()])->save();

                return;
            }
            // Use the same lock order as token exchange, including refresh.
            Client::whereKey($connection->client_id)->lockForUpdate()->firstOrFail();
            $connection->forceFill(['revoked_at' => now()])->save();
            DB::table('oauth_auth_codes')->where('user_id', $connection->uuid)->update(['revoked' => true]);
            $tokens = DB::table('oauth_access_tokens')->where('user_id', $connection->uuid);
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
            $tokens->update(['revoked' => true]);
        });
        Log::info('Agent connection revoked', ['connection' => $connection->uuid]);
    }
}
