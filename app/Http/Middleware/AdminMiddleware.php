<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        // All operator pages contain business details, including read-only views.
        abort_unless($request->user()?->isFullAdmin(), 403);

        return $next($request);
    }
}
