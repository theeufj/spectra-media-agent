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
                // Pending only. No targets, permissions, schedules or billing records.
                $hire = new AgentHire;
                $hire->role = $role;
                $hire->operator_managed = true;
                $hire->timezone = $business->timezone;
                $hire->recurrence = 'manual';
                $hire->settings = [];
                $business->agentHires()->save($hire);
            }
            $this->issue($business, $email);

            return $business;
        });
    }

    public function send(Customer $customer, string $email): void
    {
        DB::transaction(function () use ($customer, $email) {
            $business = Customer::where('advertising_enabled', false)->where('is_sandbox', false)
                ->lockForUpdate()->findOrFail($customer->id);
            if ($business->users()->whereRaw('lower(users.email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already has access.']);
            }
            $this->issue($business, $email);
        });
    }

    /** The caller owns the workspace row until commit. */
    private function issue(Customer $business, string $email): void
    {
        $this->catalogue->requireEnabled($business->id);
        // A resend replaces only this recipient's old invitation to this workspace.
        Invitation::where('customer_id', $business->id)->where('role', 'agent_owner')->where('email', $email)->delete();
        $token = Str::random(48);
        $invite = Invitation::create([
            'email' => $email, 'customer_id' => $business->id, 'role' => 'agent_owner',
            'token' => self::digest($token),
        ]);
        $agents = $business->agent_invite_only ? $business->agentHires()
            ->where('status', '!=', 'cancelled')->orderBy('id')->pluck('role')
            ->map(fn ($role) => $this->catalogue->name($role))->all() : null;

        // Keep the raw link out of the database and the queue. Send after all drafts are committed.
        DB::afterCommit(function () use ($business, $email, $token, $invite, $agents) {
            try {
                $mail = new AgentWorkspaceInvitation($business->name, route('agents.invitation', $token), $agents);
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
