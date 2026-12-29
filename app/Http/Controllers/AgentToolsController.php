<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\Customer;
use App\Rules\SafePublicUrl;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\ClarityExport;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\ToolInsights;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\PortalAnalytics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AgentToolsController extends Controller
{
    public function __construct(private AgentTools $tools) {}

    public function setup(Request $request, Customer $customer): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $website = $request->input('website');
        if (is_string($website) && filled($website) && ! str_contains($website, '://')) {
            $request->merge(['website' => 'https://'.$website]);
        }
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'website' => ['bail', 'required', 'string', 'max:255', 'url:http,https', new SafePublicUrl],
            'timezone' => ['required', 'timezone'],
        ]);
        DB::transaction(function () use ($request, $customer, $data) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->tools->requireOwner($request->user(), $business);
            if ($business->website) {
                throw ValidationException::withMessages(['website' => 'This website is already confirmed. Reload your workspace.']);
            }
            $business->name = $data['name'] ?? (string) parse_url($data['website'], PHP_URL_HOST);
            $business->website = $data['website'];
            $business->timezone = $data['timezone'];
            $business->save();
            $this->tools->refresh($request->user(), $business);
        });
        app(WebsiteCheck::class)->onboarding($customer->refresh());
        PortalAnalytics::milestone('business_setup_complete');

        return redirect()->route('agents.workspace', $customer)->with('success', 'Website confirmed. Your agents can start as their inputs become available.');
    }

    /** A later website-based assignment needs owner confirmation before its first check. */
    public function website(Request $request, Customer $customer, AgentHire $hire, AgentHires $hires): RedirectResponse
    {
        DB::transaction(function () use ($request, $customer, $hire, $hires) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $this->tools->requireOwner($request->user(), $business);
            $agent = $business->agentHires()->whereKey($hire->id)->where('status', 'pending')
                ->whereIn('role', ['seo_auditor', 'tag_manager', 'social_media_manager', 'content_marketing_manager'])->lockForUpdate()->firstOrFail();
            abort_unless($business->website && $agent->usesOwnerSetup() && $this->tools->current($agent, $business), 404);
            $request->validate(['consent' => 'required|accepted', 'write' => 'prohibited']);
            if ($request->input('website') !== $business->website) {
                throw ValidationException::withMessages(['website' => 'The website changed. Reload to confirm it.']);
            }
            $hires->prepareInvitation($request->user(), $business, $agent, $agent->settings, true, true);
        });

        return redirect()->route('agents.workspace', $customer)->with('success', 'Website connected. The first check is queued.');
    }

    public function share(Request $request, Customer $customer, string $tool, AgentCatalogue $catalogue, ToolInsights $insights): RedirectResponse
    {
        $user = $request->user();
        $sharing = $this->tools->sharing($request, $customer, $tool);
        abort_unless(filled($customer->website), 404);
        abort_if(in_array($tool, ['ga4', 'gtm', 'search_console'], true), 404);
        $request->validate(['consent' => 'required|accepted', 'write' => 'prohibited']);
        $sharing = $sharing ?: $this->tools->confirmRecipients($request, $customer, $tool);
        $credentials = [];
        $id = $tool;
        $base = ['url' => $customer->website];
        switch ($tool) {
            case 'clarity':
            case 'hubspot':
                $token = $request->validate(['tool_token' => ['required', 'string', 'max:8192', 'regex:/^[a-zA-Z0-9._-]+$/D']])['tool_token'];
                try {
                    if ($tool === 'clarity') {
                        app(ClarityExport::class)->validate($token, $customer->id, $user->id, $sharing['insights'] ?? false);
                        $name = 'Clarity project';
                    } else {
                        $insights->hubspot($token, $customer->timezone);
                        $name = 'HubSpot deals';
                    }
                } catch (WorkUnavailable $error) {
                    throw ValidationException::withMessages(['tool_token' => $error->getMessage()]);
                }
                $credentials = ['token' => $token];
                break;
            case 'microsoft_ads':
                $account = AgentTools::managedMicrosoftAccount($customer);
                abort_unless($account && $request->input('account') === $account, 404);
                $id = $account;
                $name = 'Microsoft Advertising '.$customer->microsoft_ads_account_id;
                break;
            case 'google_ads':
                $account = AgentTools::managedAccount($customer);
                abort_unless($account && $request->input('account') === $account, 404);
                $id = $account;
                $name = 'Google Ads '.$account;
                break;
            case 'brief':
                $credentials = ['brief' => $request->validate(['brief' => 'required|string|min:5|max:3000'])['brief']];
                $name = 'Approved copy brief';
                break;
            case 'competitor':
                $settings = $catalogue->role('competitor_analyst')->settings($base + $request->only('competitor_url'));
                $id = $name = $settings['competitor_url'];
                break;
            case 'budget':
                $settings = $catalogue->role('paid_media_manager')->settings($base + $request->only('daily_budget'));
                $credentials = ['daily_budget' => (string) $settings['daily_budget']];
                $name = $settings['daily_budget'].' per day';
                break;
            case 'performance':
            case 'events':
                $field = $tool.'_csv';
                $request->validate([$field => 'required|string']);
                $role = $tool === 'events' ? 'conversion_manager' : 'reporting_analyst';
                $settings = $catalogue->role($role)->settings($base + $request->only($field));
                $credentials = [$field => $settings[$field]];
                $name = $tool === 'events' ? 'Booking references' : 'Daily performance';
                break;
            default:
                // Google grants must go through verified resource discovery.
                abort(404);
        }
        $grant = $this->tools->grant($user, $customer, $tool, $id, $name, $credentials + $sharing);

        return redirect()->route('agents.workspace', $customer)->with('success', $grant->hire_ids
            ? 'Access saved for the listed agents.' : 'Connected to this business. No agents have access yet.');
    }

    public function feeds(Request $request, Customer $customer, \App\Services\AgentWork\Connectors\BusinessFeeds $feeds): RedirectResponse
    {
        $this->tools->requireOwner($request->user(), $customer);
        $data = $request->validate([
            'version' => 'required|string|max:64',
            'consent' => 'required|accepted',
            'feeds' => 'present|array|list|max:22|required_with:agents',
            'feeds.*' => 'required|uuid|distinct:ignore_case',
            'agents' => 'present|array|list|max:4',
            'agents.*' => 'required|uuid|distinct:ignore_case',
        ]);
        $feeds->save($customer, $request->user(), $data);

        return back()->with('success', $data['agents'] ? 'Business feeds shared. Active assignments can read these totals.' : 'No agents have access to these feeds.');
    }

    public function authorizeConnection(Request $request, Customer $customer, string $tool): RedirectResponse
    {
        $this->tools->authorizeConnection($request, $customer, $tool);
        if ($tool === 'ga4') {
            app(WebsiteCheck::class)->onboarding($customer);
        }

        return redirect()->route('agents.workspace', $customer)->with('success', 'Read-only access saved for the listed agents.');
    }

    public function refresh(Request $request, Customer $customer, string $tool, AgentWork $work): RedirectResponse
    {
        abort_unless(\App\Services\AgentWork\Connectors\ConnectorRegistry::refreshable($tool), 404);
        $user = $request->user();
        $count = DB::transaction(function () use ($customer, $tool, $user, $work) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            if ($tool === 'business_feeds') {
                $this->tools->requireOwner($user, $business);
            } else {
                $this->tools->requireTool($user, $business, $tool, true);
            }
            $started = 0;
            foreach ($this->tools->invitedHires($business)->where('status', 'active')->orderBy('id')->lockForUpdate()->get() as $hire) {
                $grants = $this->tools->forHire($hire, $business);
                if (! isset($grants[$tool]) || ! $this->tools->current($hire, $business) || ! GoogleToolReader::currentClient($grants[$tool])) {
                    continue;
                }
                if ($work->refreshInvitation($hire, $user)) {
                    $started++;
                }
            }

            return $started;
        });
        if (! $count) {
            throw ValidationException::withMessages(['refresh' => 'No import started. Check access, active assignments and any runs already in progress.']);
        }

        return back()->with('success', $count === 1 ? 'One agent report was queued.' : "$count agent reports were queued.");
    }

    public function disconnect(Request $request, Customer $customer, string $tool): RedirectResponse
    {
        $this->tools->disconnect($request->user(), $customer, $tool);

        return redirect()->route('agents.workspace', $customer)->with('success', 'Access removed from SiteToSpend. Completed reports are still available.');
    }
}
