<?php

namespace App\Http\Controllers;

use App\Mail\AgentWorkspaceInvitation;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\LandingLead;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AgentInvitationController extends Controller
{
    public function __construct(private readonly AgentCatalogue $catalogue) {}

    public function send(Request $request, Customer $customer): RedirectResponse
    {
        $this->catalogue->requireEnabled($customer->id);
        abort_if($customer->hasAdvertising() || $customer->is_sandbox, 404);
        $email = strtolower($request->validate(['email' => ['required', 'email', 'max:255']])['email']);
        $token = Str::random(48);
        DB::transaction(function () use ($customer, $email, $token) {
            $business = Customer::where('advertising_enabled', false)->lockForUpdate()->findOrFail($customer->id);
            if ($business->users()->whereRaw('lower(users.email) = ?', [$email])->exists()) {
                throw ValidationException::withMessages(['email' => 'This person already has access.']);
            }
            // Resending invalidates the old link, even if the previous message was delayed.
            Invitation::where('customer_id', $business->id)->where('role', 'agent_owner')->where('email', $email)->delete();
            Invitation::create([
                'email' => $email, 'customer_id' => $business->id, 'role' => 'agent_owner',
                'token' => self::digest($token),
            ]);
        });

        Mail::to($email)->send((new AgentWorkspaceInvitation($customer->name, route('agents.invitation', $token)))->withTenant($customer->tenant_key));

        return back()->with('success', 'Invitation sent to '.$email.'.');
    }

    public function revoke(Customer $customer, int $id): RedirectResponse
    {
        Invitation::where('customer_id', $customer->id)->where('role', 'agent_owner')->findOrFail($id)->delete();

        return back()->with('success', 'Invitation revoked.');
    }

    public function show(Request $request, string $token): RedirectResponse|Response
    {
        $invitation = $this->lookup($token);
        $existing = User::whereRaw('lower(email) = ?', [$invitation->email])->exists();
        if ($existing && ! $request->user()) {
            return redirect()->guest(route('login'));
        }
        if ($request->user() && strtolower($request->user()->email) === $invitation->email && ! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }
        $this->checkIdentity($request, $invitation);

        return Inertia::render('Agents/Invitation', [
            'businessName' => $invitation->customer?->name, 'email' => $invitation->email,
            'existing' => $existing, 'token' => $token,
        ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        $this->checkIdentity($request, $this->lookup($token));
        $profile = $request->user() ? [] : $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        [$user, $business] = DB::transaction(function () use ($request, $profile, $token) {
            $invite = $this->lookup($token, true);
            $business = $invite->customer ?? abort(404);
            $user = $request->user();
            if (! $user) {
                // The one-use emailed token proves control of this exact address.
                // It must never authenticate or reset an existing account.
                abort_if(User::whereRaw('lower(email) = ?', [$invite->email])->exists(), 403);
                $user = new User([
                    'name' => $profile['name'], 'email' => $invite->email,
                    'password' => Hash::make($profile['password']), 'tenant_key' => $business->tenant_key,
                ]);
                $user->forceFill(['signup_agent_role' => 'invited', 'email_verified_at' => now()])->save();
            }
            abort_unless(strtolower($user->email) === $invite->email, 403);
            $user->customers()->syncWithoutDetaching([$business->id => ['role' => 'owner']]);
            LandingLead::where('email', $invite->email)->whereNull('converted_at')
                ->update(['converted_user_id' => $user->id, 'converted_at' => now()]);
            $invite->delete();

            return [$user, $business];
        });

        if (! $request->user()) {
            Auth::login($user);
            $request->session()->regenerate();
        }
        CustomerScope::flush();
        $request->session()->forget(['agent_hire_intent', 'url.intended']);
        $request->session()->put('active_customer_id', $business->id);

        return redirect()->route('agents.workspace', $business);
    }

    private function checkIdentity(Request $request, Invitation $invite): void
    {
        $user = $request->user();
        abort_if($user && (strtolower($user->email) !== $invite->email || ! $user->hasVerifiedEmail()), 403, 'Sign in with the verified email address that received this invitation.');
    }

    private function lookup(string $token, bool $lock = false): Invitation
    {
        $invite = Invitation::where('role', 'agent_owner')->where('token', self::digest($token))
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_if(InvitationController::hasExpired($invite), 410);
        $this->catalogue->requireEnabled($invite->customer_id);
        abort_if(! $invite->customer || $invite->customer->hasAdvertising() || $invite->customer->is_sandbox, 404);

        return $invite;
    }

    private static function digest(string $token): string
    {
        // The existing invitations.token is 32 characters wide.
        return substr(hash('sha256', $token), 0, 32);
    }
}
