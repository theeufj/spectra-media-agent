<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use App\Support\AgentSignIn;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Old bookmarks and direct POSTs must respect the same boundary as onboarding. */
final class EnsureAdvertisingWorkspace
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->routeIs(
            'customers.create', 'customers.store', 'customers.update', 'customers.destroy', 'invitations.store',
            'quick-start', 'quick-start.*', 'brand-guidelines.*', 'customers.gtm.*', 'customers.facebook.*', 'customers.setup.*',
            'setup-fee.*', 'subscription.*', 'billing.*', 'campaigns.*', 'strategies.*', 'deployment.*',
            'creative-boost.*', 'budget.*', 'integrations.*', 'platforms.*', 'seo.*', 'api.setup-progress.*',
            'personas.*', 'knowledge-base.*', 'creative-briefs.*', 'products.*', 'keywords.*',
        ) || ! $request->user()) {
            return $next($request);
        }

        // A customer-bound URL (e.g. GTM) can target a different business than
        // the current session. Other routes use the same fallback as Controller.
        $business = $request->route('customer');
        if (! $business instanceof Customer) {
            $business = $request->attributes->get('activeBusiness')
                ?? $request->user()->customers()->where('is_sandbox', false)->first();
        }

        if (($business && ! $business->hasAdvertising()) || (! $business && (AgentSignIn::inviteOnly($request) || $request->user()->getAttribute('signup_agent_role')))) {
            if ($request->isMethod('get') && ! $request->expectsJson() && ! $request->route('customer')) {
                return redirect()->route($business ? 'dashboard' : 'landing');
            }

            abort(404);
        }

        return $next($request);
    }
}
