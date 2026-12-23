<?php

namespace Tests\Fixtures\Legacy;

use App\Support\Tenant;
use Illuminate\Http\Request;
use Inertia\Middleware;

class LegacyInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'legacy::app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $memberships = $user?->customers()->get() ?? collect();

        if ($user && ! $request->session()->has('active_customer_id') && $memberships->isNotEmpty()) {
            $request->session()->put('active_customer_id', $memberships->first()->id);
        }

        $activeCustomerId = $request->session()->get('active_customer_id');
        $activeCustomer = $user ? $user->customers()->find($activeCustomerId) : null;

        $request->attributes->set('activeBusiness', $activeCustomer);
        $agentOnly = $activeCustomer && ! $activeCustomer->hasAdvertising();
        $tenant = $request->attributes->get('tenant', config('tenants.'.config('tenants.default')));
        $singlePlan = Tenant::singlePlan(Tenant::salesKey($user?->tenant_key, $activeCustomer?->tenant_key, $tenant['key'] ?? null));
        $stripeKey = config('services.stripe.key');

        return [
            ...parent::share($request),
            'stripePublishableKey' => $user && is_string($stripeKey) && preg_match('/^pk_(?:live|test)_/', $stripeKey) ? $stripeKey : null,
            'inviteOnly' => \App\Support\AgentSignIn::inviteOnly($request),
            'agentOperations' => config('agent_work.enabled') && $user?->isFullAdmin(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'subscription_plan' => $user->subscription_plan,
                    'subscription_status' => $user->subscription_status,
                    'isAdmin' => $user->hasRole('admin'),
                    'single_plan' => $singlePlan,
                    'can_view_competitors' => ! $singlePlan || $user->hasFeature('competitor_analysis'),
                    'can_view_war_room' => ! $singlePlan || $user->hasFeature('war_room'),
                    'can_view_proposals' => $user->resolveCurrentPlan()?->slug === 'agency'
                        || $activeCustomer?->resolvePlan()->slug === 'agency',
                    'has_inbox' => $user->emailInbox()->exists(),
                    'customers' => $memberships->map(function ($customer) {
                        return [
                            'id' => $customer->id,
                            'uuid' => $customer->uuid,
                            'name' => $customer->name,
                            'role' => $customer->pivot->role,
                        ];
                    }),
                    'active_customer' => $activeCustomer,
                    'agent_workspace' => $activeCustomer && app(\App\Services\AgentWork\AgentCatalogue::class)->enabledFor($activeCustomer->id),
                ] : null,
            ],
            'flash' => [
                'type' => $request->session()->get('flash.type'),
                'message' => $request->session()->get('flash.message'),
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'impersonation' => \App\Http\Controllers\Admin\ImpersonationController::getImpersonationInfo(),
            // Only when BOTH keys are present. The site key alone used to be
            // enough to render the widget, while the rules in
            // RegisteredUserController and LoginRequest keyed off the SECRET —
            // so a half-configured install could either show a challenge
            // nothing enforced, or (worse) demand a token no widget was there
            // to produce, which locks everyone out of signup with a validation
            // error they cannot act on. One condition, both ends.
            'turnstileSiteKey' => \App\Rules\CloudflareTurnstile::enabled()
                ? config('services.cloudflare.turnstile_site_key')
                : null,
            'tenant' => $tenant,
            // Client-side (gtag) conversion targets served to the frontend.
            // Ships the complete "AW-XXXX/label" send_to rather than the bare
            // label: the frontend used to pair these labels with a hardcoded
            // account id that did not own them, so every conversion was
            // silently discarded by Google.
            'conversionTargets' => fn () => \App\Support\ConversionTargets::forClient(),
            'purchaseTracking' => fn () => $user && ! $agentOnly && ! $request->routeIs('agents.*', 'admin.agents.*')
                ? app(\App\Services\OwnSitePurchaseTracking::class)->forBrowser($user, $request) : null,
        ];
    }
}
