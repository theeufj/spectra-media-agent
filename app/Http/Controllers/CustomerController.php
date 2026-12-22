<?php

namespace App\Http\Controllers;

use App\Jobs\CrawlSitemap;
use App\Models\Customer;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class CustomerController extends Controller
{
    public function create()
    {
        return Inertia::render('Customers/Create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'business_type' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'country' => 'required|string|size:2', // ISO 3166-1 alpha-2 country code
            'timezone' => 'required|string|max:255|timezone', // Valid IANA timezone
            'currency_code' => 'nullable|string|size:3|uppercase', // ISO 4217 currency code
            'website' => ['nullable', 'url', 'max:255', new \App\Rules\SafePublicUrl],
            'phone' => 'nullable|string|max:20',
            'facebook_page_url' => 'nullable|string|max:500',

            // Optional: customers who already advertise on Google. Supplying it
            // triggers a manager-link invitation instead of waiting for the
            // account-creation gate to clear. Google displays ids as
            // 123-456-7890, so dashes and spaces are accepted and stripped.
            'google_ads_customer_id' => ['nullable', 'string', 'max:20', 'regex:/^[\s\d-]+$/'],
        ]);

        $this->normaliseGoogleAdsCustomerId($validated);

        $facebookPageUrl = $validated['facebook_page_url'] ?? null;
        unset($validated['facebook_page_url']);

        if ($facebookPageUrl) {
            $parsed = Customer::parseFacebookPageUrl($facebookPageUrl);
            if ($parsed) {
                $validated['facebook_page_id'] = $parsed['page_id'];
                if ($parsed['page_name']) {
                    $validated['facebook_page_name'] = $parsed['page_name'];
                }
            }
        }

        $user = $request->user();

        $tenantKey = $this->salesTenantKey($request, $this->getActiveCustomer($request));
        $tenant = \App\Support\Tenant::config($tenantKey);
        if ($tenant && ($tenant['locked_vertical'] ?? false) && ! empty($tenant['vertical'])) {
            $validated['industry'] = $tenant['vertical'];
        }

        $validated['tenant_key'] = $tenantKey;
        $savedPreview = $user->saved_ad_preview;
        if (\App\Support\Tenant::singlePlan($tenantKey) && isset($savedPreview['url']) && $savedPreview['url'] === ($validated['website'] ?? null)) {
            $validated['saved_ad_preview'] = $savedPreview;
        }

        $customer = app(\App\Services\Customers\CreateBusinessWorkspace::class)->create($user, $validated);

        session(['active_customer_id' => $customer->id]);

        ActivityLogger::customer('created', $customer);

        // The manual form used to create the customer and stop, so anyone who
        // arrived here rather than through the quick start began with an empty
        // knowledge base and got a first campaign written with no knowledge of
        // their business. Same scan either way now.
        $scanning = CrawlSitemap::forCustomer($customer, $user);

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Customer created successfully', 'customer' => $customer]);
        }

        return redirect()->route('dashboard')->with('success', $scanning
            ? "Created \"{$customer->name}\" — we're scanning your website now. This usually takes a few minutes."
            : 'New customer account created successfully.');
    }

    public function switch(Customer $customer)
    {
        $user = Auth::user();

        if ($user->can('switchTo', $customer)) {
            session(['active_customer_id' => $customer->id]);

            return redirect()->route('dashboard')->with('success', 'Switched to customer '.$customer->name);
        }

        return redirect()->back()->with('error', 'You do not have permission to access this customer.');
    }

    /**
     * Show the form for editing the customer profile.
     */
    public function edit(Customer $customer)
    {
        // Was a hand-rolled can() that redirected back with a flash. CLAUDE.md
        // asks for $this->authorize() so the refusal is structural and uniform;
        // redirecting "back" also sent an unauthorised request to whatever page
        // happened to be in the Referer, which is not a defined destination.
        $this->authorize('update', $customer);

        if (! $customer->hasAdvertising()) {
            return redirect()->route('agents.workspace', $customer);
        }

        return Inertia::render('Customers/Edit', [
            'customer' => $customer,
        ]);
    }

    /**
     * Update the customer profile.
     */
    /**
     * Reduce a supplied Google Ads account id to its ten digits, in place.
     *
     * Google displays ids as 123-456-7890 and that is how customers copy them,
     * so dashes and spaces have to be accepted and stripped. An empty value is
     * removed entirely rather than written as null: blanking the field should
     * not clear an id that is already set.
     *
     * @param  array<string, mixed>  $validated
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function normaliseGoogleAdsCustomerId(array &$validated): void
    {
        if (! array_key_exists('google_ads_customer_id', $validated)) {
            return;
        }

        if (empty($validated['google_ads_customer_id'])) {
            unset($validated['google_ads_customer_id']);

            return;
        }

        $digits = preg_replace('/[^0-9]/', '', (string) $validated['google_ads_customer_id']);

        if (strlen($digits) !== 10) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'google_ads_customer_id' => 'A Google Ads account ID is 10 digits, like 123-456-7890.',
            ]);
        }

        $validated['google_ads_customer_id'] = $digits;
    }

    public function update(Request $request, Customer $customer)
    {
        $user = Auth::user();

        // Check if user has access to this customer
        if (! $user->can('update', $customer)) {
            return redirect()->back()->with('error', 'You do not have permission to update this customer.');
        }

        if (! $customer->hasAdvertising()) {
            $this->authorize('manage', [\App\Models\AgentHire::class, $customer]);
            $customer->update($request->validate([
                'name' => ['required', 'string', 'max:255'],
                'website' => ['sometimes', 'nullable', 'url:http,https', 'max:255', new \App\Rules\SafePublicUrl],
                'timezone' => ['sometimes', 'timezone'],
                'google_ads_customer_id' => 'prohibited',
            ]));

            // The separately approved audit target stays pinned to the hire.
            return redirect()->route('agents.workspace', $customer);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'business_type' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'country' => 'nullable|string|size:2', // ISO 3166-1 alpha-2 country code
            'timezone' => 'nullable|string|max:255|timezone', // Valid IANA timezone
            'currency_code' => 'nullable|string|size:3|uppercase', // ISO 4217 currency code
            'website' => ['nullable', 'url', 'max:255', new \App\Rules\SafePublicUrl],
            'phone' => 'nullable|string|max:20',

            // Most customers do not have this to hand at sign-up, so it has to
            // be addable later. CustomerObserver sends the link invitation the
            // moment it lands, whichever path set it.
            'google_ads_customer_id' => ['nullable', 'string', 'max:20', 'regex:/^[\s\d-]+$/'],
        ]);

        $this->normaliseGoogleAdsCustomerId($validated);

        // Repointing a customer at a different account while a link is live
        // would leave campaigns referring to an account we no longer manage.
        // Unlinking is a deliberate act and should not happen as a side effect
        // of editing a profile.
        if (
            $customer->google_ads_link_status === 'active'
            && isset($validated['google_ads_customer_id'])
            && $validated['google_ads_customer_id'] !== $customer->google_ads_customer_id
        ) {
            return redirect()->back()->withErrors([
                'google_ads_customer_id' => 'This customer is already linked to Google Ads account '
                    .$customer->google_ads_customer_id.'. Contact support to move to a different account.',
            ])->withInput();
        }

        if ($customer->google_ads_customer_id) {
            foreach (['currency_code', 'timezone', 'country'] as $field) {
                if (isset($validated[$field]) && $validated[$field] !== $customer->{$field}) {
                    throw ValidationException::withMessages([$field => 'These Google Ads account settings are permanent. Contact support before changing the account.']);
                }
            }
        }
        DB::transaction(fn () => $customer->update($validated));

        Log::info('Customer profile updated', [
            'customer_id' => $customer->id,
            'updated_by' => $user->id,
        ]);

        if ($customer->wasChanged('website') && $customer->website) {
            session(['active_customer_id' => $customer->id]);

            return redirect()->route('quick-start.scanning', ['after' => $customer->brandGuideline?->refresh()->updated_at?->toIso8601String()])
                ->with('success', 'Website updated. We are scanning it and preparing a profile draft for your review. Previous website pages are excluded; your supplied documents are kept.');
        }

        return redirect()->back()->with('success', 'Customer profile updated successfully.');
    }
}
