<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\CreativeReview;
use App\Models\Customer;
use App\Models\Invitation;
use App\Models\LandingLead;
use App\Models\Scopes\CustomerScope;
use App\Models\User;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentGoogleClient;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\PortalAnalytics;
use App\Support\AgentSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as GoogleUser;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class AgentInvitationController extends Controller
{
    public const GOOGLE_INTENT = 'agent_invitation_google';

    public function __construct(private readonly AgentCatalogue $catalogue) {}

    public function send(Request $request, Customer $customer, WorkspaceInvitations $invitations): RedirectResponse
    {
        $this->catalogue->requireEnabled($customer->id);
        abort_if($customer->hasAdvertising() || $customer->is_sandbox, 404);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'role' => 'sometimes|in:owner,member']);
        $email = strtolower($data['email']);
        $invitations->send($customer, $email, $data['role'] ?? 'owner');

        return back()->with('success', 'Invitation sent to '.$email.'.');
    }

    public function revoke(Customer $customer, int $id): RedirectResponse
    {
        Invitation::where('customer_id', $customer->id)->whereIn('role', WorkspaceInvitations::ROLES)->findOrFail($id)->delete();

        return back()->with('success', 'Invitation revoked.');
    }

    public function removeMember(Customer $customer, string $member): RedirectResponse
    {
        DB::transaction(function () use ($customer, $member) {
            $business = Customer::agentBusinesses()->where('agent_invite_only', true)->lockForUpdate()->findOrFail($customer->id);
            $user = $business->users()->wherePivot('role', 'member')->where('users.uuid', $member)->firstOrFail();
            $business->users()->wherePivot('role', 'member')->detach($user->id);
            CreativeReview::forCustomer($business)->where('reviewer_id', $user->id)
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        });

        return back()->with('success', 'Team member removed from this business.');
    }

    public function show(Request $request, string $token): RedirectResponse|Response
    {
        $invitation = $this->lookup($token);
        $googleOnly = $invitation->customer->agent_invite_only;
        $existing = ! $googleOnly && User::whereRaw('lower(email) = ?', [$invitation->email])->exists();
        if ($existing && ! $request->user()) {
            return redirect()->guest(route('login'));
        }
        if ($request->user() && strtolower($request->user()->email) === $invitation->email && ! $request->user()->hasVerifiedEmail()) {
            return redirect()->guest(route('verification.notice'));
        }
        $this->checkIdentity($request, $invitation);

        return Inertia::render('Agents/Invitation', [
            'businessName' => $invitation->customer->name, 'email' => $invitation->email,
            'member' => $invitation->role === 'agent_member', 'existing' => $existing, 'token' => $token, 'googleOnly' => $googleOnly,
            // A verified invitation may disclose role names before membership,
            // never the assignments' settings, source data, or work history.
            'agents' => AgentHire::withoutCustomerScope()->where('customer_id', $invitation->customer_id)
                ->where('operator_managed', true)->where('status', '!=', 'cancelled')->orderBy('id')
                ->pluck('role')->unique()->map(fn ($role) => $this->catalogue->name($role))->values(),
        ]);
    }

    public function accept(Request $request, string $token): HttpResponse
    {
        $invitation = $this->lookup($token);
        $this->checkIdentity($request, $invitation);
        if ($invitation->customer->agent_invite_only) {
            return $this->startGoogle($request, $token);
        }

        $profile = $request->user() ? [] : $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        return $this->redeem($request, $token, $profile);
    }

    private function startGoogle(Request $request, string $token): HttpResponse
    {
        $session = $request->session();
        AgentSignIn::clearGoogleAttempt($request);
        try {
            $provider = AgentGoogleClient::identity();
        } catch (WorkUnavailable $error) {
            return redirect()->route('agents.invitation', $token)->withErrors(['google' => $error->getMessage()]);
        }
        abort_unless($provider instanceof GoogleProvider, 503);
        $redirect = $provider->enablePKCE()->setScopes(['openid', 'email', 'profile'])
            ->with(['prompt' => 'select_account', 'access_type' => 'online'])->redirect();
        $state = $session->get('state');
        abort_unless(is_string($state) && $state !== '', 503);
        // Only Socialite's random state goes to Google. Keep the invitation
        // private and bind it to this exact attempt and SiteToSpend session.
        $session->put(self::GOOGLE_INTENT, [
            'portal_id' => AgentGoogleClient::portalId(login: true),
            'invitation' => Crypt::encryptString($token), 'user_id' => $request->user()?->id,
            'state_hash' => hash('sha256', $state), 'expires_at' => now()->addMinutes(10)->timestamp,
        ]);

        return Inertia::location($redirect->getTargetUrl());
    }

    public function googleCallback(Request $request): RedirectResponse
    {
        $intent = $request->session()->pull(self::GOOGLE_INTENT);
        $state = $request->query('state');
        if (! AgentGoogleClient::matches($intent['portal_id'] ?? null, login: true)
            || ! is_string($state) || ! hash_equals($intent['state_hash'], hash('sha256', $state))
            || $intent['expires_at'] <= now()->timestamp || $intent['user_id'] !== $request->user()?->id) {
            $request->session()->forget(['state', 'code_verifier']);

            return redirect()->route('login')->withErrors(['email' => 'Sign-in expired. Reopen your invitation to try again.']);
        }

        $token = Crypt::decryptString($intent['invitation']);
        $retry = redirect()->route('agents.invitation', $token);
        if ($request->has('error') || ! is_string($request->query('code')) || ! $request->filled('code')) {
            $request->session()->forget(['state', 'code_verifier']);

            return $retry->withErrors(['google' => 'Sign-in was cancelled. Your invitation is still available.']);
        }
        try {
            // Socialite also validates and consumes the session state. No
            // Google access or refresh tokens are saved during sign-in.
            $provider = AgentGoogleClient::identity();
            if (! $provider instanceof GoogleProvider) {
                return $retry->withErrors(['google' => 'Google sign-in is unavailable. Please try again.']);
            }
            $identity = $provider->enablePKCE()->user();
        } catch (\Throwable $error) {
            // Provider errors can contain OAuth codes and tokens.
            logger()->warning('Google invitation sign-in failed.', ['type' => $error::class]);

            return $retry->withErrors(['google' => 'Google could not confirm your identity. Please try again.']);
        } finally {
            $request->session()->forget(['state', 'code_verifier']);
        }

        $invite = $this->lookup($token);
        $claims = $identity instanceof GoogleUser ? $identity->getRaw() : [];
        $subject = $claims['sub'] ?? null;
        if (! in_array($claims['email_verified'] ?? null, [true, 'true'], true)
            || ! is_string($claims['email'] ?? null) || strtolower($claims['email']) !== $invite->email
            || ! is_string($subject) || $subject === '' || strlen($subject) > 255) {
            return $retry->withErrors(['google' => 'Choose the verified Google account that received this invitation.']);
        }

        return $this->redeem($request, $token, [
            'name' => Str::limit(trim((string) $identity->getName()) ?: $invite->email, 255, ''),
            'password' => Str::random(64),
        ], $subject);
    }

    private function redeem(Request $request, string $token, array $profile, ?string $subject = null): RedirectResponse
    {
        [$user, $business] = DB::transaction(function () use ($request, $profile, $token, $subject) {
            $invite = $this->lookup($token, true);
            $business = $invite->customer ?? abort(404);
            abort_unless($business->agent_invite_only === ($subject !== null), 403);

            $user = User::whereRaw('lower(email) = ?', [$invite->email])->lockForUpdate()->first();
            if ($user) {
                // A link alone cannot sign in an existing account or reset it.
                abort_unless($user->hasVerifiedEmail() && ! $user->banned_at
                    && ($subject !== null || $request->user()?->is($user)), 403);
            } else {
                abort_if($request->user() || ! $profile, 403);
                $user = new User([
                    'name' => $profile['name'], 'email' => $invite->email,
                    'password' => Hash::make($profile['password']), 'tenant_key' => $business->tenant_key,
                ]);
                $user->forceFill(['signup_agent_role' => 'invited', 'email_verified_at' => now()]);
            }
            abort_if($request->user() && ! $request->user()->is($user), 403);
            if ($subject !== null) {
                abort_if($user->google_id !== null && $user->google_id !== $subject, 403);
                abort_if(User::where('google_id', $subject)->where('email', '!=', $user->email)->exists(), 403);
                $user->google_id = $subject;
            }
            $user->save();
            // Only the stored invitation determines access. Never change an existing membership here.
            $role = $invite->role === 'agent_member' ? 'member' : 'owner';
            abort_if($role === 'member' && $subject === null, 403);
            if (! $user->customers()->whereKey($business->id)->exists()) {
                $user->customers()->attach($business->id, ['role' => $role]);
            }
            if (config('agent_work.legacy') === true) {
                LandingLead::where('email', $invite->email)->whereNull('converted_at')
                    ->update(['converted_user_id' => $user->id, 'converted_at' => now()]);
            }
            $invite->delete();

            return [$user, $business];
        });

        if (! $request->user()) {
            $request->session()->forget('two_factor_passed_at');
            Auth::login($user);
            $request->session()->regenerate();
        }
        CustomerScope::flush();
        $request->session()->forget(['agent_hire_intent', 'url.intended']);
        $request->session()->put('active_customer_id', $business->id);
        PortalAnalytics::milestone('invitation_accepted');

        return redirect()->route('agents.workspace', $business);
    }

    private function checkIdentity(Request $request, Invitation $invite): void
    {
        $user = $request->user();
        abort_if($user && (strtolower($user->email) !== $invite->email || ! $user->hasVerifiedEmail()), 403, 'Sign in with the verified email address that received this invitation.');
    }

    private function lookup(string $token, bool $lock = false): Invitation
    {
        $invite = Invitation::whereIn('role', WorkspaceInvitations::ROLES)->where('token', WorkspaceInvitations::digest($token))
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_if(InvitationController::hasExpired($invite), 410);
        $this->catalogue->requireEnabled($invite->customer_id);
        abort_if(! $invite->customer || $invite->customer->hasAdvertising() || $invite->customer->is_sandbox, 404);

        return $invite;
    }
}
