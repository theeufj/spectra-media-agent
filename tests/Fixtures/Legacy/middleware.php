<?php

use Illuminate\Foundation\Configuration\Middleware;

return static function (Middleware $middleware): void {
    $middleware->web(replace: [
        \Illuminate\Session\Middleware\StartSession::class => \App\Http\Middleware\FunnelAwareSession::class,
    ]);
    $middleware->web(prepend: [
        \App\Http\Middleware\DetectTenant::class,
        \App\Http\Middleware\SecurityHeaders::class,
        \App\Http\Middleware\CanonicalRedirect::class,
        \App\Http\Middleware\PublicIndexing::class,
    ]);

    $middleware->web(append: [
        // MUST run after StartSession: it persists ad click IDs (gclid/fbclid/…)
        // into the session for capture at registration. Prepended (pre-session) the
        // writes were silently discarded, so no user ever got a gclid.
        \App\Http\Middleware\CaptureClickIds::class,
        \App\Http\Middleware\ObserveSignupFunnel::class,
        \Tests\Fixtures\Legacy\LegacyInertiaRequests::class,
        \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
    ]);

    $middleware->validateCsrfTokens(except: [
        'email/verify/*',
        // Server-to-server callback from Resend; authenticity comes from
        // the Svix signature, which the controller verifies.
        'webhooks/resend/*',
    ]);

    $middleware->web(append: [
        \App\Http\Middleware\ForceHttpsUrls::class,
        \App\Http\Middleware\ImpersonationMiddleware::class,
        \App\Http\Middleware\CheckForBannedUser::class,
        \App\Http\Middleware\EnsureAdvertisingWorkspace::class,
    ]);

    $middleware->group('admin', [
        // Generous enough that no honest admin will notice, tight enough
        // that a stolen session cannot enumerate or mass-delete at machine
        // speed. Nothing under /admin was rate limited at all, while the
        // public endpoints were held to 5 and 3 a minute.
        'throttle:120,1',
        \Tests\Fixtures\Legacy\AdminMiddleware::class,
        \Tests\Fixtures\Legacy\RequireTwoFactor::class,
        \App\Http\Middleware\ConfirmDestructiveAction::class,
        \App\Http\Middleware\LogAdminActions::class,
    ]);

    $middleware->alias([
        'ensureUserHasCustomer' => \App\Http\Middleware\EnsureUserHasCustomer::class,
        'subscribed' => \App\Http\Middleware\EnsureSubscribed::class,
    ]);
};
