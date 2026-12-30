<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** SiteToSpend product usage. Never take an ID or an event payload from a customer's tools. */
final class PortalAnalytics
{
    private const MILESTONES = ['invitation_accepted', 'business_setup_complete', 'source_connected'];

    private const MILESTONE_OPT_INS = ['v1.yes', 'v2.yes'];

    private const GUEST_PAGES = [
        'landing' => ['/', 'Agents/Discover'],
        'privacy' => ['/privacy-policy', 'Legal/Privacy'],
        'terms' => ['/terms-of-service', 'Legal/Terms'],
    ];

    /** Only a clean, signed-out document can offer session replay. Consent is checked separately in the browser. */
    public static function clarityProjectId(Request $request, array $page): ?string
    {
        $id = config('services.portal_analytics.clarity_project_id');
        if (! is_string($id) || ! preg_match('/^[a-z0-9]{6,32}$/D', $id)
            || ! app()->environment('production') || config('agent_work.legacy')
            || $request->getSchemeAndHttpHost() !== 'https://sitetospend.com'
            || $request->getRealMethod() !== 'GET' || $request->hasHeader('X-Inertia') || $request->ajax()
            || $request->user() !== null) {
            return null;
        }

        // Match the raw URI too, so a query string (even a token on a legal page)
        // and any unexpected component or user-specific message fail closed.
        $expected = self::GUEST_PAGES[$request->route()?->getName()] ?? null;
        $props = $page['props'] ?? [];
        if ($expected !== [$request->getRequestUri(), $page['component'] ?? null]
            || isset($props['auth']['user']) || ! empty((array) ($props['errors'] ?? []))
            || array_filter($props['flash'] ?? [], static fn ($value) => $value !== null)) {
            return null;
        }

        return $id;
    }

    public static function measurementId(Request $request): ?string
    {
        $id = config('services.portal_analytics.measurement_id');

        return ! config('agent_work.legacy') && $request->getSchemeAndHttpHost() === 'https://sitetospend.com'
            && is_string($id) && preg_match('/^G-[A-Z0-9]{6,16}$/D', $id) ? $id : null;
    }

    public static function milestone(string $name): void
    {
        $request = request();
        if (! $request->hasSession() || ! in_array($request->cookie('sts_analytics'), self::MILESTONE_OPT_INS, true)
            || ! self::measurementId($request) || ! in_array($name, self::MILESTONES, true)) {
            return;
        }

        // One signal per successful action, even if a grouped selection added several sources.
        $request->session()->flash('portal_milestone', $name);
    }

    public static function pending(Request $request): ?array
    {
        $name = $request->session()->get('portal_milestone');
        if (! $request->routeIs('agents.workspace') || ! in_array($name, self::MILESTONES, true)
            || ! in_array($request->cookie('sts_analytics'), self::MILESTONE_OPT_INS, true) || ! self::measurementId($request)) {
            return null;
        }

        // This replay guard stays in the browser and is never included in a Google event.
        return ['name' => $name, 'nonce' => (string) Str::uuid()];
    }
}
