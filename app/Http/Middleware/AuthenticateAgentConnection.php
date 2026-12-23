<?php

namespace App\Http\Middleware;

use App\Models\AgentConnection;
use App\Services\AgentWork\Mcp\Connections;
use Closure;
use Illuminate\Http\Request;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthenticateAgentConnection
{
    public function __construct(private Connections $connections) {}

    public function handle(Request $request, Closure $next): Response
    {
        $grant = $request->bearerToken() ? $this->connections->authenticate(app(ServerRequestInterface::class)) : null;
        if (! $grant) {
            // Laravel MCP appends the protected resource discovery challenge.
            return response()->json(['error' => 'invalid_token'], 401);
        }

        $request->attributes->set(AgentConnection::class, $grant);
        if (! $grant->last_used_at || $grant->last_used_at->lt(now()->subMinute())) {
            $grant->forceFill(['last_used_at' => now()])->save();
        }

        return $next($request);
    }
}
