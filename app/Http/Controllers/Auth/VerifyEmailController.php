<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Support\AgentSignIn;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;

class VerifyEmailController extends Controller
{
    /**
     * Mark the authenticated user's email address as verified.
     */
    public function __invoke(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();

        $agent = AgentSignIn::inviteOnly($request) || $request->user()->getAttribute('signup_agent_role');

        return redirect()->intended(route($agent ? 'dashboard' : 'quick-start'))
            ->with('status', 'Your email has been verified!');
    }
}
