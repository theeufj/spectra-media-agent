<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** SiteToSpend product usage. Never take an ID or an event payload from a customer's tools. */
final class PortalAnalytics
{
    private const MILESTONES = ['invitation_accepted', 'business_setup_complete', 'source_connected'];

    public static function measurementId(Request $request): ?string
    {
        $id = config('services.portal_analytics.measurement_id');

        return ! config('agent_work.legacy') && $request->getSchemeAndHttpHost() === 'https://sitetospend.com'
            && is_string($id) && preg_match('/^G-[A-Z0-9]{6,16}$/D', $id) ? $id : null;
    }

    public static function milestone(string $name): void
    {
        $request = request();
        if (! $request->hasSession() || $request->cookie('sts_analytics') !== 'v1.yes'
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
            || $request->cookie('sts_analytics') !== 'v1.yes' || ! self::measurementId($request)) {
            return null;
        }

        // This replay guard stays in the browser and is never included in a Google event.
        return ['name' => $name, 'nonce' => (string) Str::uuid()];
    }
}
