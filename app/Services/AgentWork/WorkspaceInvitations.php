<?php

namespace App\Services\AgentWork;

use App\Mail\AgentWorkspaceInvitation;
use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WorkspaceInvitations
{
    public const ROLES = ['agent_owner', 'agent_member'];

    public function __construct(private readonly AgentCatalogue $catalogue) {}

    /** @param  list<string>  $roles */
    public function create(string $email, array $roles): Customer
    {
        return DB::transaction(function () use ($email, $roles) {
            // Neither a website nor an existing workspace can be inferred from an email.
            $business = new Customer(['name' => $email, 'timezone' => 'UTC', 'tenant_key' => 'sitetospend']);
            $business->advertising_enabled = false;
            $business->agent_invite_only = true;
            $business->save();

            foreach ($roles as $role) {
                $this->pending($business, $role);
            }
            $this->issue($business, $email);

            return $business;
        });
    }

    /** Add a role without issuing another invitation or extending any existing grants. */
    public function addAgent(Customer $customer, string $role): void
    {
        $this->catalogue->role($role);
        DB::transaction(function () use ($customer, $role) {
            // Serialise with owner setup, tool consent and other assignments.
            $business = Customer::agentBusinesses()->lockForUpdate()->findOrFail($customer->id);
            $this->catalogue->requireEnabled($business->id);
            if ($business->agentHires()->where('role', $role)->where('status', '!=', 'cancelled')->exists()) {
                throw ValidationException::withMessages(['role' => 'This agent is already assigned. Reload the workspace.']);
            }

            if (! $business->agent_invite_only) {
                // An unused private workspace can start the current invitation flow.
                // Never change sign-in for an existing member or outstanding invitation.
                if ($business->users()->exists() || $business->agentHires()->exists() || Invitation::where('customer_id', $business->id)->exists()) {
                    throw ValidationException::withMessages(['role' => 'This older workspace does not support owner connections.']);
                }
                $business->agent_invite_only = true;
                $business->save();
            }
            $this->pending($business, $role);
        });
    }

    private function pending(Customer $business, string $role): void
    {
        $hire = new AgentHire;
        $hire->role = $role;
        $hire->operator_managed = true;
        $hire->timezone = $business->timezone ?: 'UTC';
        $hire->recurrence = 'manual';
        $hire->settings = $business->website
            ? ['invited' => true, 'url' => $business->website, 'tool_ids' => []]
            : [];
        $business->agentHires()->save($hire);
    }

    public function send(Customer $customer, string $email, string $role = 'owner'): void
    {
        DB::transaction(function () use ($customer, $email, $role) {
            $business = Customer::where('advertising_enabled', false)->where('is_sandbox', false)
                ->lockForUpdate()->findOrFail($customer->id);
            if ($business->users()->whereRaw('lower(users.email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already has access.']);
            }
            if ($role === 'member' && (! $business->agent_invite_only || ! $business->users()->wherePivot('role', 'owner')->exists())) {
                throw ValidationException::withMessages(['role' => 'An owner must join this invite-only business before team members can join.']);
            }
            $this->issue($business, $email, $role);
        });
    }

    /** The caller owns the workspace row until commit. */
    private function issue(Customer $business, string $email, string $role = 'owner'): void
    {
        $this->catalogue->requireEnabled($business->id);
        // A resend replaces only this recipient's old invitation to this workspace.
        Invitation::where('customer_id', $business->id)->whereIn('role', self::ROLES)->where('email', $email)->delete();
        $token = Str::random(48);
        $invite = Invitation::create([
            'email' => $email, 'customer_id' => $business->id, 'role' => match ($role) {
                'owner' => 'agent_owner', 'member' => 'agent_member',
                default => throw ValidationException::withMessages(['role' => 'Choose a workspace role.']),
            },
            'token' => self::digest($token),
        ]);
        $agents = $business->agent_invite_only ? $business->agentHires()
            ->where('status', '!=', 'cancelled')->orderBy('id')->pluck('role')
            ->map(fn ($role) => $this->catalogue->name($role))->all() : null;

        // Keep the raw link out of the database and the queue. Send after all drafts are committed.
        DB::afterCommit(function () use ($business, $email, $token, $invite, $agents) {
            try {
                $mail = new AgentWorkspaceInvitation($business->name, route('agents.invitation', $token), $agents, $invite->role === 'agent_member');
                Mail::to($email)->send($mail->withTenant($business->tenant_key));
            } catch (\Throwable $e) {
                report($e);
                $invite->delete();
                throw ValidationException::withMessages([
                    'email' => 'The invitation could not be sent. Open this workspace and retry from Business access.',
                ]);
            }
        });
    }

    public static function digest(string $token): string
    {
        // The existing invitations.token column is 32 characters wide.
        return substr(hash('sha256', $token), 0, 32);
    }
}
