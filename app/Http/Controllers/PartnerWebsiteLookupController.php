<?php

namespace App\Http\Controllers;

use App\Services\Profitability\WebsiteDiscovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PartnerWebsiteLookupController extends Controller
{
    public function __invoke(Request $request, WebsiteDiscovery $discovery): JsonResponse
    {
        // The origin is part of the server-signed URL, never taken on trust
        // from the browser. Only this response needs cross-origin access.
        $origin = $request->query('origin');
        abort_unless($request->query('expires') && is_string($origin)
            && preg_match('~^https://[a-z0-9.-]+$~D', $origin)
            && $request->header('Origin') === $origin, 403);

        $data = $discovery->lookup($request->input('website'));

        return response()->json($data ?? ['message' => 'We couldn’t read that site. Check the address or enter details manually.'], $data ? 200 : 422, [
            'Access-Control-Allow-Origin' => $origin,
            'Vary' => 'Origin',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
