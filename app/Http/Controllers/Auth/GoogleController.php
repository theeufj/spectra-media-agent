<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\AgentGoogleAccessController;
use App\Http\Controllers\AgentInvitationController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AgentWork\AgentGoogleClient;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Customers\SetupGoogleIdentity;
use App\Support\AgentSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as GoogleUser;
use Symfony\Component\HttpFoundation\Response;

final class GoogleController extends Controller
{
    public function redirect(Request $request): Response
    {
        AgentSignIn::clearGoogleAttempt($request);

        if (! AgentSignIn::inviteOnly($request)) {
            return app(LegacyGoogleController::class)->redirect($request);
        }

        // Sign-in requests identity only. Each business grants its tools separately.
        abort_if($request->isMethod('post'), 404);
        try {
            $redirect = AgentGoogleClient::identity()->redirect();
            $request->session()->put('agent_google_login', ['portal_id' => AgentGoogleClient::portalId(login: true)]);
        } catch (WorkUnavailable $error) {
            return redirect()->route('login')->withErrors(['email' => $error->getMessage()]);
        }

        return $request->header('X-Inertia') ? Inertia::location($redirect->getTargetUrl()) : $redirect;
    }

    public function callback(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        if (is_string($state) && str_starts_with($state, 'agent-tool-')) {
            return app(AgentGoogleAccessController::class)->callback($request);
        }
        if ($request->session()->has(AgentInvitationController::GOOGLE_INTENT)) {
            return app(AgentInvitationController::class)->googleCallback($request);
        }

        if (config('agent_work.legacy') === true && $request->session()->has(SetupGoogleIdentity::SESSION_KEY)) {
            return app(SetupGoogleIdentity::class)->complete($request);
        }

        $portal = AgentSignIn::inviteOnly($request);
        $login = $request->session()->pull('agent_google_login');
        if (! $portal && ! $login) {
            return app(LegacyGoogleController::class)->callback($request);
        }

        // Old handover and public registration sessions cannot become sign-ins.
        if (! $portal || ! is_array($login) || ! array_key_exists('portal_id', $login)
            || ! AgentGoogleClient::matches($login['portal_id'], login: true) || $request->has('error')) {
            AgentSignIn::clearGoogleAttempt($request);

            return redirect()->route('login')->withErrors(['email' => 'Google sign-in was cancelled or expired. Please try again.']);
        }

        try {
            $googleUser = AgentGoogleClient::identity()->user();
        } catch (WorkUnavailable $error) {
            return redirect()->route('login')->withErrors(['email' => $error->getMessage()]);
        } catch (InvalidStateException) {
            return redirect()->route('login')->withErrors(['email' => 'Login session expired. Please try again.']);
        } finally {
            AgentSignIn::clearGoogleAttempt($request);
        }

        if (! $googleUser instanceof GoogleUser || ! in_array($googleUser->getRaw()['email_verified'] ?? null, [true, 'true'], true)
            || ! filter_var($googleUser->getEmail(), FILTER_VALIDATE_EMAIL)) {
            return redirect()->route('login')->withErrors(['email' => 'Google must verify your email before you can sign in with it.']);
        }

        // Only accepting an invitation can create an account.
        $existing = User::whereRaw('lower(email) = ?', [strtolower((string) $googleUser->getEmail())])->first();
        if (! $existing || ! $existing->hasVerifiedEmail() || $existing->banned_at
            || ($existing->google_id !== null && $existing->google_id !== $googleUser->getId())) {
            return redirect()->route('login')->withErrors(['email' => 'Open your invitation to set up access first.']);
        }

        $request->session()->forget('two_factor_passed_at');
        Auth::login($existing, true);
        $request->session()->regenerate();

        return redirect()->intended(route($existing->isFullAdmin() ? 'admin.agents.index' : 'dashboard'));
    }
}
