<?php

namespace App\Http\Controllers;

use App\Services\AgentWork\Execution\PostImages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

final class AgentPostImageController extends Controller
{
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __invoke(Request $request, PostImages $images): Response
    {
        try {
            $jpeg = $images->forProvider($request);
        } catch (Throwable) {
            // Never disclose the asset, its status, the claim or the private storage path.
            return response('', 404, self::HEADERS);
        }

        return response($jpeg, 200, self::HEADERS + [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($jpeg),
        ]);
    }
}
