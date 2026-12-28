<?php

namespace App\Http\Middleware;

use App\Rules\CloudflareTurnstile;
use App\Services\PortalAnalytics;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();
        $businesses = $user?->customers()->agentBusinesses()->orderBy('customers.id')
            ->get(['customers.id', 'customers.uuid', 'customers.name']) ?? collect();
        $session = $request->session();
        $active = $businesses->firstWhere('id', $session->get('active_customer_id')) ?? $businesses->first();
        if ($active) {
            $session->put('active_customer_id', $active->id);
        } else {
            $session->forget('active_customer_id');
        }
        $request->attributes->set('activeBusiness', $active);

        return [
            ...parent::share($request),
            'inviteOnly' => true,
            'portalMilestone' => fn () => PortalAnalytics::pending($request),
            'auth' => [
                'user' => $user ? [
                    ...$user->only(['id', 'name', 'email']),
                    'isAdmin' => $user->isFullAdmin(),
                    'customers' => $businesses->map->only(['id', 'uuid', 'name']),
                    'active_customer' => $active?->only(['id', 'uuid', 'name']),
                ] : null,
            ],
            'flash' => [
                'type' => $session->get('flash.type'),
                'message' => $session->get('flash.message'),
                'success' => fn () => $session->get('success'),
                'error' => fn () => $session->get('error'),
            ],
            'turnstileSiteKey' => CloudflareTurnstile::enabled() ? config('services.cloudflare.turnstile_site_key') : null,
            'tenant' => $request->attributes->get('tenant'),
        ];
    }
}
