<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        // Invitation links and OAuth callbacks contain single-use credentials.
        $sensitive = $request->routeIs('admin.agents.*', 'admin.learn.*', 'agents.invitation', 'agents.accept', 'google.callback', 'agents.workspace', 'agents.google.*', 'agents.ads.*', 'agents.hubspot.*', 'agents.import.*', 'agents.tools.*', 'agents.studio.*', 'agents.knowledge.*', 'agents.connections.*', 'agents.mcp.*', 'agents.follow-ups.*', 'agents.execution.*', 'agents.content.*', 'agents.publishing.*', 'agents.post-image');
        $response->headers->set('Referrer-Policy', $sensitive ? 'no-referrer' : 'strict-origin-when-cross-origin');
        if ($sensitive) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('X-XSS-Protection', '1; mode=block');

        return $response;
    }
}
