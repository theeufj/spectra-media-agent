<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/** OAuth metadata, login and token validation must all use the same issuer. */
final class RequireAgentMcp
{
    public static function available(Request $request): bool
    {
        return config('agent_work.enabled') === true
            && $request->getSchemeAndHttpHost() === rtrim((string) config('app.url'), '/')
            && ($request->isSecure() || app()->environment('testing', 'local'))
            && (filled(config('passport.private_key')) || is_readable(Passport::keyPath('oauth-private.key')))
            && (filled(config('passport.public_key')) || is_readable(Passport::keyPath('oauth-public.key')));
    }

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(self::available($request), 404);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
