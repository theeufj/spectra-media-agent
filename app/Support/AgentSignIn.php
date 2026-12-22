<?php

namespace App\Support;

use Illuminate\Http\Request;

final class AgentSignIn
{
    /** Invitation acceptance is separate from advertising registration. */
    public static function inviteOnly(Request $request): bool
    {
        return config('agent_work.enabled') === true
            && ($request->attributes->get('tenant')['key'] ?? null) === 'sitetospend';
    }
}
