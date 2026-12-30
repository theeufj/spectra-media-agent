<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\Commercial\Website;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class AgentPortalController extends Controller
{
    public function home(Request $request): Response
    {
        if (! $request->user() && Website::available($request)) {
            return Inertia::render('Agents/Discover', Website::page(
                'AI agents for marketing teams', 'AI agents for your marketing team.',
                'Connect the tools you already use. Our agents check ad spend, investigate lost leads and prepare marketing work for your team to approve.',
                '/', 'WebSite'
            ));
        }

        return Inertia::render('Agents/Discover', [
            'meta' => [
                'title' => 'SiteToSpend | Agent workspace',
                'description' => 'SiteToSpend agents help invited businesses find SEO issues, check conversion tracking and review ad spend. Google tool access is optional and read-only.',
            ],
        ]);
    }

    public function dashboard(Request $request): RedirectResponse
    {
        if ($request->user()->isFullAdmin()) {
            return $this->admin($request);
        }

        $business = $request->attributes->get('activeBusiness');

        return $business ? redirect()->route('agents.workspace', $business) : redirect()->route('landing');
    }

    public function admin(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isFullAdmin(), 403);

        return redirect()->route('admin.agents.index');
    }

    public function switchBusiness(Request $request, Customer $customer): RedirectResponse
    {
        // The admin policy permits cross-tenant operations. The business view
        // still requires personal membership, even for a full administrator.
        abort_unless($request->user()->customers()->agentBusinesses()->whereKey($customer->id)->exists(), 404);
        $this->authorize('switchTo', $customer);
        $request->session()->put('active_customer_id', $customer->id);

        return redirect()->route('agents.workspace', $customer);
    }
}
