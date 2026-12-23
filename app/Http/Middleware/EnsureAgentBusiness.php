<?php

namespace App\Http\Middleware;

use App\Models\Customer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAgentBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $business = $request->route('customer');
        if ($business instanceof Customer && ! config('agent_work.legacy')) {
            abort_if($business->hasAdvertising() || $business->is_sandbox, 404);
        }

        return $next($request);
    }
}
