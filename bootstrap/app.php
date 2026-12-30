<?php

use App\Services\AgentWork\Knowledge\Cloud\CloudPrivacy;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Laravel\Nightwatch\Facades\Nightwatch;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectUsersTo(fn () => route('dashboard'));

        if (app()->bound('config') && config('agent_work.legacy')) {
            (require __DIR__.'/../tests/Fixtures/Legacy/middleware.php')($middleware);
        } else {
            // A preference read by the browser, never an authorisation credential.
            $middleware->encryptCookies(except: ['sts_analytics']);
            $middleware->web(prepend: [
                \App\Http\Middleware\DetectTenant::class,
                \App\Http\Middleware\SecurityHeaders::class,
            ], append: [
                \App\Http\Middleware\ForceHttpsUrls::class,
                \App\Http\Middleware\CheckForBannedUser::class,
                \App\Http\Middleware\HandleInertiaRequests::class,
                \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            ]);

            $middleware->group('admin', [
                'throttle:120,1',
                \App\Http\Middleware\AdminMiddleware::class,
                \App\Http\Middleware\LogAdminActions::class,
            ]);
        }

        // X_FORWARDED_HOST is deliberately absent from this bitmask. Forge runs
        // nginx → php-fpm on one box, so REMOTE_ADDR is the caller itself and
        // at: '*' trusts every caller as its own proxy. With the header trusted,
        // `POST /forgot-password` carrying `X-Forwarded-Host: evil.com` made
        // $request->root() — and therefore the reset link in the mail the victim
        // receives — attacker-controlled. Nothing in front of this app sets the
        // header (nginx passes the real Host straight through), so dropping it
        // costs nothing. trustHosts below is the second half of the same fix.
        $middleware->trustProxies(
            at: '*',
            headers: \Illuminate\Http\Request::HEADER_X_FORWARDED_FOR | \Illuminate\Http\Request::HEADER_X_FORWARDED_PORT | \Illuminate\Http\Request::HEADER_X_FORWARDED_PROTO | \Illuminate\Http\Request::HEADER_X_FORWARDED_AWS_ELB
        );

        // The hosts this application answers to: every tenant skin's domain
        // (with or without www., which DetectTenant strips before matching),
        // the Forge site's own hostname, and localhost for on-box health
        // checks. Symfony answers any other Host with a 400, so a forged Host
        // header cannot become the root of a password-reset or verification
        // link either — the header itself is the whole attack, whichever way
        // it arrives.
        //
        // Derived from config/tenants.php rather than listed twice: a skin
        // added there must keep working, and a domain that is not a skin has
        // no business reaching this app. Passed as a closure because this
        // callback runs when the HTTP kernel is resolved, which is before
        // config is loaded — an array built here would be empty.
        $middleware->trustHosts(at: fn () => collect(config('tenants'))
            ->filter(fn ($tenant) => is_array($tenant) && isset($tenant['key']))
            ->keys()
            ->push(config('tenants.forge_domain'))
            ->push(parse_url((string) config('app.url'), PHP_URL_HOST))
            ->push('localhost')
            ->filter()
            ->unique()
            ->map(fn (string $host) => '^(www\.)?'.preg_quote($host).'$')
            ->values()
            ->all(), subdomains: false);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['tool_token', 'events_csv', 'performance_csv', 'brief', 'draft', 'code', 'code_verifier', 'refresh_token', 'client_secret']);
        $exceptions->render(function (\Illuminate\Http\Exceptions\ThrottleRequestsException $error, \Illuminate\Http\Request $request) {
            if ($request->routeIs('consultations.store') && $request->hasHeader('X-Inertia')) {
                return to_route('commercial.consultation')->withErrors(['request' => 'Too many requests. Please wait a minute before trying again.']);
            }
        });
        $exceptions->render(function (\Illuminate\Validation\ValidationException $error, \Illuminate\Http\Request $request) {
            if ($request->routeIs('admin.learn.*') && ! $request->expectsJson()) {
                $article = $request->route('article');

                return ($article ? to_route('admin.learn.edit', $article) : to_route('admin.learn.index'))->withErrors($error->errors());
            }
            if ($request->routeIs('agents.studio.*', 'agents.knowledge.*') && ! $request->expectsJson()) {
                // Private pages suppress referrers. Return to the editor without flashing private inputs.
                $index = $request->routeIs('agents.knowledge.*') ? 'agents.knowledge.index' : 'agents.studio.index';

                return redirect()->route($index, $request->route('customer'))->withErrors($error->errors());
            }
        });
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/agent-sources/*', 'mcp', 'mcp/register', 'mcp/token') || $request->expectsJson());

        // Log all runtime exceptions to the database for the admin portal.
        //
        // The model is ExceptionLog, not RuntimeException — a class named
        // RuntimeException in App\Models would shadow SPL's for any unqualified
        // `throw new RuntimeException` in that namespace. This referenced the
        // non-existent name for months: the Error was swallowed by the catch
        // below, so every report() in the codebase wrote nothing here and the
        // dashboard only ever showed whole-job failures via Queue::failing.
        // bootstrap/ was outside the PHPStan paths, which is why nothing caught it.
        $exceptions->report(function (\Throwable $e) {
            try {
                $request = request();
                $source = 'http';
                $jobClass = null;

                // Detect if this is a queue job failure
                if (app()->runningInConsole()) {
                    $source = 'console';
                }

                // Check if the exception context indicates a queue job
                if ($e instanceof \Illuminate\Queue\MaxAttemptsExceededException ||
                    $e->getPrevious() instanceof \Illuminate\Queue\MaxAttemptsExceededException) {
                    $source = 'queue';
                }

                // Try to detect job class from the trace
                foreach ($e->getTrace() as $frame) {
                    if (isset($frame['class']) && str_starts_with($frame['class'], 'App\\Jobs\\')) {
                        $source = 'queue';
                        $jobClass = $frame['class'];
                        break;
                    }
                }

                $redactedUrl = match (true) {
                    $request->is('admin/agents/learn*') => '/admin/agents/learn',
                    $request->is('learn', 'learn/*') => '/learn',
                    $request->is('mcp', 'mcp/*', 'businesses/*/agents/connections*', 'businesses/*/agents/investigations/*/review', 'businesses/*/agents/execution*', 'businesses/*/agents/content*', 'auth/publishing/*', 'agent-post-image.jpg') => '/mcp/[redacted]',
                    $request->is('agent-invitations/*') => '/agent-invitations/[redacted]',
                    $request->is('businesses/*/agents/studio', 'businesses/*/agents/studio/*') => '/businesses/[redacted]/agents/studio',
                    $request->is('auth/google/callback') => '/auth/google/callback',
                    $request->is('auth/hubspot/callback') => '/auth/hubspot/callback',
                    default => CloudPrivacy::redactedPath($request->getPathInfo()),
                };
                $referer = (string) $request->header('referer');
                $sensitiveReferer = str_contains($referer, '/learn') || str_contains($referer, '/mcp') || str_contains($referer, '/agents/connections') || str_contains($referer, '/agents/investigations/') || str_contains($referer, '/agents/execution') || str_contains($referer, '/agents/content') || str_contains($referer, '/auth/publishing/') || str_contains($referer, '/agent-post-image.jpg') || str_contains($referer, '/agent-invitations/') || str_contains($referer, '/auth/google/callback') || str_contains($referer, '/auth/hubspot/callback') || CloudPrivacy::redactedPath($referer) !== null;

                \App\Models\ExceptionLog::create([
                    'type' => get_class($e),
                    'source' => $source,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'message' => mb_substr($e->getMessage(), 0, 65535),
                    'trace' => mb_substr($e->getTraceAsString(), 0, 65535),
                    'url' => $source === 'http' ? ($redactedUrl ?? $request->fullUrl()) : null,
                    'method' => $source === 'http' ? $request->method() : null,
                    'job_class' => $jobClass,
                    'user_id' => $request->user()?->id,
                    // Queue workers and scheduled commands have no session, and
                    // that is where most reports come from. Context is set by the
                    // batch jobs that iterate tenants; the session is the
                    // fallback for genuine HTTP requests.
                    'customer_id' => \Illuminate\Support\Facades\Context::get('customer_id')
                        ?? session('active_customer_id'),
                    'context' => [
                        'input' => $source === 'http' && $redactedUrl === null && ! $request->is('partner-review/independent', 'api/agent-sources/*') ? $request->except(['password', 'password_confirmation', 'token', 'tool_token', 'performance_csv', 'events_csv', 'brief']) : null,
                        'headers' => $source === 'http' ? collect($request->headers->all())->only(
                            $sensitiveReferer ? ['user-agent', 'accept'] : ['user-agent', 'referer', 'accept']
                        )->toArray() : null,
                    ],
                ]);
            } catch (\Throwable $logException) {
                // Never let exception logging break the app — but never let it
                // fail silently either. Swallowing this is what hid the broken
                // class name. Log directly rather than via report(), which
                // would re-enter this handler.
                \Illuminate\Support\Facades\Log::warning(
                    'Failed to write to runtime_exceptions: '.$logException->getMessage()
                );
            }

            // Return false to allow Laravel's default logging to continue
            return false;
        });
    })->create();

$app->singleton(\Illuminate\Contracts\Console\Kernel::class, \App\Console\Kernel::class);

$app->booted(static function (): void {
    Nightwatch::redactRequests(CloudPrivacy::redactRequest(...));
});

return $app;
