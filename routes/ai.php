<?php

use App\Http\Controllers\AgentMcpOAuthController;
use App\Http\Middleware\AuthenticateAgentConnection;
use App\Http\Middleware\RequireAgentMcp;
use App\Mcp\AgentServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

// Loaded by Laravel MCP, outside the web/session/CSRF stack. Only the
// browser consent and owner management endpoints use a signed-in session.
Route::middleware(RequireAgentMcp::class)->group(function () {
    Route::controller(AgentMcpOAuthController::class)->group(function () {
        Route::get('/.well-known/oauth-protected-resource', 'resource');
        Route::get('/.well-known/oauth-protected-resource/{path}', 'resource')
            ->where('path', 'mcp')->name('mcp.oauth.protected-resource.nested');
        Route::get('/.well-known/oauth-authorization-server', 'metadata');
        Route::post('/mcp/register', 'register')->middleware('throttle:10,1,mcp-register')->name('mcp.register');
        Route::post('/mcp/token', 'token')->middleware('throttle:60,1,mcp-token')->name('mcp.token');
    });

    Mcp::web('/mcp', AgentServer::class)
        ->middleware(['throttle:240,1,mcp', AuthenticateAgentConnection::class])->name('mcp.agents');
});
