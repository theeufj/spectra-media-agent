<?php

namespace App\Http\Middleware;

use App\Services\SignupFunnel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

class ObserveSignupFunnel
{
    public function handle(Request $request, Closure $next): Response
    {
        $funnel = app(SignupFunnel::class);
        if (! $funnel->ownHost($request)) {
            return $next($request);
        }
        if ($funnel->optedOut($request)) {
            $funnel->suppress($request);

            return $next($request);
        }
        if ($funnel->automated($request)) {
            return $next($request);
        }
        $toggle = $request->query(SignupFunnel::TEST_COOKIE);
        if ($request->routeIs('landing') && in_array($toggle, ['0', '1'], true)
            && $request->header('Sec-Fetch-Dest', 'document') === 'document' && $funnel->isPageNavigation($request)) {
            $funnel->syncTestMode($request, $toggle);
            $enabled = $toggle === '1';

            // Laravel encrypts the host-only flag. Strip it before rendering
            // the test page. Turning it off must not itself count as a visit.
            $response = $enabled
                ? redirect()->to($request->fullUrlWithoutQuery(SignupFunnel::TEST_COOKIE))
                : response('Site to Spend test mode is off. Future visits will count in the funnel.', 200,
                    ['Content-Type' => 'text/plain; charset=UTF-8', 'X-Robots-Tag' => 'noindex, nofollow']);

            return $response->header('Cache-Control', 'private, no-store')
                ->withCookie(new Cookie(SignupFunnel::TEST_COOKIE, $enabled ? '1' : '', $enabled ? now()->addDays(30) : 1,
                    '/', null, true, true, false, 'lax'));
        }
        $funnel->syncTestMode($request, null);
        // Authentication can change while the login handler is running.
        $wasGuest = auth()->guest();
        $response = $next($request);
        if ($wasGuest && $request->user()?->canAccessAdmin() && ! $request->session()->has('impersonate_user_id')) {
            $funnel->excludeGuestJourney($request);
        }
        if ($response->getStatusCode() !== 200 || ! $funnel->entrySurface($request) || ! $funnel->isPageNavigation($request)) {
            return $response;
        }
        $funnel->page($request, $request->routeIs('register') ? 'signup_viewed' : 'landing_view');

        return $response;
    }
}
