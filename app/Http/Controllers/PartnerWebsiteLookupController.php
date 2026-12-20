<?php

namespace App\Http\Controllers;

use App\Rules\SafePublicUrl;
use App\Services\Profitability\PartnerKeywordPlan;
use App\Services\Profitability\WebsiteDiscovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class PartnerWebsiteLookupController extends Controller
{
    public function __invoke(Request $request, WebsiteDiscovery $discovery): JsonResponse
    {
        $origin = $this->origin($request);
        $url = WebsiteDiscovery::address($request->input('website'));
        $data = $url ? $discovery->lookup($url) : null;
        if ($data) {
            // Reuse only public catalogue labels from our scan. No visitor
            // edits or financial inputs are needed to expand a product.
            Cache::put('partner-catalogue:'.hash('sha256', $url), [
                'products' => $data['products'], 'services' => $data['services'],
            ], now()->addMinutes(30));
        }

        return $this->reply($origin, $data ?? ['message' => 'We couldn’t read that site. Check the address or enter details manually.'], $data ? 200 : 422);
    }

    public function keywords(Request $request, PartnerKeywordPlan $planner): JsonResponse
    {
        $origin = $this->origin($request);
        $url = WebsiteDiscovery::address($request->input('website'));
        $offer = $request->input('service');
        $market = $request->input('market');
        foreach ([$offer, $market] as $field) {
            if (! is_string($field) || mb_strlen(trim($field)) < 2 || mb_strlen($field) > 150
                || preg_match('~[<>@\x00-\x1f]|://~u', $field)) {
                return $this->reply($origin, ['reason' => 'details'], 422);
            }
        }
        if (! $url || ! SafePublicUrl::isSafe($url)) {
            return $this->reply($origin, ['reason' => 'website'], 422);
        }

        try {
            $catalogue = Cache::get('partner-catalogue:'.hash('sha256', $url), []);
            $plan = $planner->estimate($url, trim($offer), trim($market), $catalogue);
        } catch (\Throwable $e) {
            report($e);
            $plan = ['reason' => 'unavailable'];
        }

        return $this->reply($origin, $plan);
    }

    private function origin(Request $request): string
    {
        // Verify the exact signed HTTPS origin before making any requests.
        $origin = $request->query('origin');
        abort_unless($request->query('expires') && is_string($origin)
            && preg_match('~^https://[a-z0-9.-]+$~D', $origin)
            && $request->header('Origin') === $origin, 403);

        return $origin;
    }

    private function reply(string $origin, array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Access-Control-Allow-Origin' => $origin,
            'Vary' => 'Origin',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
