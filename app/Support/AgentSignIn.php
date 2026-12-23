<?php

namespace App\Support;

use App\Http\Controllers\AgentInvitationController;
use App\Services\Customers\SetupGoogleIdentity;
use Illuminate\Http\Request;

final class AgentSignIn
{
    /** Invitation acceptance is separate from advertising registration. */
    public static function inviteOnly(Request $request): bool
    {
        // Pausing agent work must never re-enable public registration.
        return config('agent_work.legacy') !== true
            || (config('agent_work.enabled') === true && ($request->attributes->get('tenant')['key'] ?? null) === 'sitetospend');
    }

    /** Never carry an old signup or handover into a new identity check. */
    public static function clearGoogleAttempt(Request $request): void
    {
        $request->session()->forget([
            'agent_google_login', AgentInvitationController::GOOGLE_INTENT, 'state', 'code_verifier',
            SetupGoogleIdentity::SESSION_KEY, 'oauth_signup_measurement', 'oauth_signup_ad_preview', 'oauth_demo_url',
        ]);
    }
}
