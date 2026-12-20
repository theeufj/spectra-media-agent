<?php

namespace App\Http\Controllers;

use App\Rules\SafePublicUrl;
use App\Services\Profitability\PartnerCompetitorAgent;
use App\Services\Profitability\PartnerKeywordPlan;
use App\Services\Profitability\RivalDiscovery;
use App\Services\Profitability\WebsiteDiscovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PartnerWebsiteLookupController extends Controller
{
    public function __invoke(Request $request, WebsiteDiscovery $discovery): JsonResponse
    {
        $origin = $this->origin($request);
        $url = WebsiteDiscovery::address($request->input('website'));
        $data = $url ? $discovery->lookup($url) : null;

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
            $plan = $planner->estimate(trim($offer), trim($market));
        } catch (\Throwable $e) {
            report($e);
            $plan = ['reason' => 'unavailable'];
        }

        return $this->reply($origin, $plan);
    }

    public function competitors(Request $request, PartnerCompetitorAgent $agent): JsonResponse
    {
        $origin = $this->origin($request);
        $domain = RivalDiscovery::domain($request->input('website'));
        $offer = $request->input('service');
        $market = $request->input('market');
        if (! $domain || ! SafePublicUrl::isSafe('https://'.$domain)) {
            return $this->reply($origin, ['reason' => 'website'], 422);
        }
        foreach ([$offer, $market] as $field) {
            if (! is_string($field) || mb_strlen(trim($field)) < 2 || mb_strlen($field) > 150
                || ! preg_match("~^[\pL\pM\pN ,.&()/'’+–-]+$~uD", $field)) {
                return $this->reply($origin, ['reason' => 'details'], 422);
            }
        }
        try {
            $result = $agent->research($domain, trim($offer), trim($market));
        } catch (\Throwable $e) {
            report($e);
            $result = ['reason' => 'unavailable'];
        }

        return $this->reply($origin, $result);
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
