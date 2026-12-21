<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

final class LandingPageV2Controller extends Controller
{
    /** A public, unlisted page. The read-only requests use expiring signatures. */
    public function __invoke(Request $request): Response
    {
        $expires = now()->addDay();
        $params = ['origin' => $request->getSchemeAndHttpHost()];

        return response()->view('landingpage-v2', [
            'reviewUrl' => URL::temporarySignedRoute('partner-review.independent', $expires, $params),
            'websiteUrl' => URL::temporarySignedRoute('partner-review.website', $expires, $params),
            'competitorsUrl' => URL::temporarySignedRoute('partner-review.competitors', $expires, $params),
            'keywordsUrl' => URL::temporarySignedRoute('partner-review.keywords', $expires, $params),
        ], 200, [
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'same-origin',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; frame-src 'self' about:; form-action 'none'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }
}
