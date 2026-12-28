<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AgentSource;
use App\Models\Customer;
use App\Services\AgentWork\AgentCatalogue;
use App\Services\AgentWork\ConnectedInputs;
use App\Services\AgentWork\MetaAdsImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AgentSourceController extends Controller
{
    public function __construct(private readonly AgentCatalogue $catalogue) {}

    public function store(Request $request, Customer $customer): RedirectResponse
    {
        $this->authorize('create', AgentSource::class);
        $this->catalogue->requireEnabled($customer->id);
        abort_if($customer->is_sandbox, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80', 'not_regex:/[[:cntrl:]]/'],
            'kind' => ['required', Rule::in(['provider', 'website', 'performance'])],
            'currency' => ['required', Rule::in(AgentSource::CURRENCIES)],
        ]);

        return DB::transaction(function () use ($customer, $data) {
            $business = Customer::where('is_sandbox', false)->lockForUpdate()->findOrFail($customer->id);
            $this->catalogue->requireEnabled($business->id);
            if (AgentSource::forCustomer($business)->whereNull('revoked_at')->where('name', $data['name'])->exists()) {
                throw ValidationException::withMessages(['name' => 'Choose a distinct name for each active source.']);
            }
            $source = new AgentSource($data);
            $source->customer_id = $business->id;

            return $this->issue($business, $source);
        });
    }

    public function meta(Request $request, Customer $customer, MetaAdsImport $reader): RedirectResponse
    {
        $this->authorize('create', AgentSource::class);
        $data = $request->validate([
            'meta_account' => ['required', 'string', 'regex:/^(?:act_)?[1-9][0-9]{0,24}$/D'],
            'meta_goal' => ['required', Rule::in(['lead', 'signup', 'purchase'])],
            'meta_confirmed' => ['accepted'],
        ]);
        $reader->connect($customer, $data['meta_account'], $data['meta_goal']);

        return redirect()->route('admin.agents.show', $customer)
            ->with('success', 'Meta Ads verified. Imported 28 complete days. The owner chooses which agents can read them in Business feeds.');
    }

    public function rotate(Customer $customer, AgentSource $source): RedirectResponse
    {
        return DB::transaction(fn () => $this->issue($customer, $this->lockSource($customer, $source)));
    }

    public function stopSchedule(Customer $customer, AgentSource $source): RedirectResponse
    {
        DB::transaction(function () use ($customer, $source) {
            $current = $this->lockSource($customer, $source);
            // Keep the campaign list to guard against double-counting on manual imports.
            $current->import_failed_since = $current->import_issue = $current->next_import_at = null;
            $current->save();
        });

        return redirect()->route('admin.agents.show', $customer)->with('success', 'Scheduled imports stopped.');
    }

    public function revoke(Customer $customer, AgentSource $source): RedirectResponse
    {
        DB::transaction(function () use ($customer, $source) {
            $current = $this->lockSource($customer, $source);
            $current->revoked_at = now()->toImmutable();
            $current->token_hash = null;
            $current->import_failed_since = $current->import_settings = $current->import_issue = $current->next_import_at = null;
            // Keep published figures for history and flag affected feed reports for review.
            $current->save();
            app(ConnectedInputs::class)->invalidateWindow($current);
        });

        return redirect()->route('admin.agents.show', $customer)->with('success', 'Source revoked.');
    }

    private function lockSource(Customer $customer, AgentSource $source): AgentSource
    {
        $this->authorize('update', $source);
        $this->catalogue->requireEnabled($customer->id);
        abort_if($customer->is_sandbox, 404);

        return AgentSource::forCustomer($customer)->whereNull('revoked_at')->lockForUpdate()->findOrFail($source->id);
    }

    private function issue(Customer $customer, AgentSource $source): RedirectResponse
    {
        if ($source->native_binding !== null) {
            throw ValidationException::withMessages(['source' => 'This source receives internal imports. Create a separate source to use an API token.']);
        }

        $token = Str::random(64);
        $source->token_hash = hash('sha256', $token);
        $source->save();

        return redirect()->route('admin.agents.show', $customer)
            ->with('agent_source_token', ['uuid' => $source->uuid, 'token' => $token]);
    }
}
