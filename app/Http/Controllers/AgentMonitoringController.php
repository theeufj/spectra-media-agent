<?php

namespace App\Http\Controllers;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\AgentWork;
use App\Services\AgentWork\Pages\MonitorSettings;
use App\Services\AgentWork\Pages\TagReceipt;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AgentMonitoringController extends Controller
{
    public function scope(Request $request, Customer $customer, AgentHire $hire, AgentHires $hires, AgentTools $tools): RedirectResponse
    {
        abort_unless($customer->id === $hire->customer_id && in_array($hire->role, ['seo_auditor', 'tag_manager'], true), 404);
        $tools->requireOwner($request->user(), $customer);
        $request->validate(['version' => 'required|integer|min:1', 'monitor' => 'required|boolean']);
        // URL validation may need DNS. Recheck the website after taking the lock.
        $options = $request->boolean('monitor') ? MonitorSettings::validate(
            ['monitor' => true, 'url' => $customer->website]
            + $request->only('paths', 'page_limit', 'event_name', 'destination', 'required_fields', 'value_cents'), $hire->role
        ) : [];
        DB::transaction(function () use ($customer, $hire, $request, $hires, $tools, $options) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            $owner = $request->user();
            $tools->requireOwner($owner, $business);
            $locked = $hires->lockForOwner($owner, $business, $hire->id);
            abort_unless($locked->usesOwnerSetup() && $locked->status === 'active', 404);
            if ($locked->scope_version !== $request->integer('version') || $customer->website !== $business->website
                || ! $tools->current($locked, $business)
                || ! $locked->rules()->where('target', $business->website)->where('mode', 'automatic')
                    ->where('action', $locked->role === 'tag_manager' ? 'inspect' : 'audit')->exists()) {
                throw ValidationException::withMessages(['version' => 'This assignment changed. Reload before changing its checks.']);
            }
            // Keep the current website and tool grants. Never enable managed GTM or a new Google read.
            $settings = array_diff_key($locked->settings, MonitorSettings::ownerOptions($locked)) + $options;
            if ($settings != $locked->settings) {
                $hires->prepareInvitation($owner, $business, $locked, $settings, true, $locked->recurrence === 'weekly');
            } elseif ($locked->monitored() && ! app(AgentWork::class)->refreshInvitation($locked, $owner)) {
                throw ValidationException::withMessages(['monitor' => 'A check is already running or access changed. Reload and try again.']);
            }
        });

        return redirect()->route('agents.workspace', $customer);
    }

    public function receipt(Request $request, Customer $customer, AgentWorkItem $item, AgentHires $hires, AgentCatalogue $catalogue): RedirectResponse
    {
        $owner = $request->user();
        abort_if($request->session()->has('impersonate_user_id') || $owner->banned_at, 403);
        abort_unless($customer->id === $item->customer_id && $owner->hasVerifiedEmail() && $owner->isOwnerOf($customer), 404);
        $input = $request->validate(['receipt_suffix' => ['required', 'string', 'regex:/^[A-Za-z0-9]{4}$/D'], 'confirmed' => 'accepted', 'retest' => 'sometimes|boolean']);
        DB::transaction(function () use ($customer, $owner, $item, $hires, $catalogue, $input) {
            $business = Customer::lockForUpdate()->findOrFail($customer->id);
            abort_unless($owner->isOwnerOf($business) && ! $business->is_sandbox && ! $business->hasAdvertising(), 404);
            $catalogue->requireEnabled($business->id);
            $hire = $hires->lockForOwner($owner, $business, $item->agent_hire_id);
            TagReceipt::record($hire, $item, $owner, $input['receipt_suffix']);
            if (($input['retest'] ?? false) && ! app(AgentWork::class)->refreshInvitation($hire, $owner)) {
                throw ValidationException::withMessages(['receipt_suffix' => 'Access changed or a check is already running. Reload and try again.']);
            }
        });

        return redirect()->route('agents.workspace', $customer);
    }
}
