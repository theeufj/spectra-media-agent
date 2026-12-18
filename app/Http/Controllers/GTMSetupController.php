<?php

namespace App\Http\Controllers;

use App\Mail\TrackingSnippetHandoff;
use App\Models\Customer;
use App\Models\Strategy;
use App\Services\GTM\CustomerTrackingOwnership;
use App\Services\GTM\GTMContainerService;
use App\Services\GTM\GTMDetectionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;

class GTMSetupController extends Controller
{
    /** Ensure the acting user is scoped to the route-bound customer (matches app-wide pattern). */
    /**
     * Show the GTM setup page.
     * Passes the container ID (if provisioned) and snippet data to the view.
     */
    public function show(Request $request, Customer $customer, GTMContainerService $gtmService)
    {
        $this->authorize('update', $customer);
        $snippet = null;
        if ($customer->gtm_container_id) {
            $snippet = $gtmService->getSnippetHtml($customer->gtm_container_id);
        }

        // Build existing tags info from stored detection data
        $existingTags = null;
        if ($customer->gtm_detected && $customer->gtm_config) {
            $config = is_array($customer->gtm_config) ? $customer->gtm_config : json_decode($customer->gtm_config, true);
            $existingTags = [
                'detected_container_id' => $config['detected_container_id'] ?? null,
                'detected_at' => $customer->gtm_detected_at,
            ];
        }

        $strategy = Strategy::whereHas('campaign', fn ($query) => $query->where('customer_id', $customer->id))
            ->where('platform', 'ilike', '%google%')->where('campaign_type', 'search')->latest('id')->first();

        return Inertia::render('Customers/GTM/Setup', [
            'customer' => $customer,
            'snippet' => $snippet,
            'existingTags' => $existingTags,
            'handoverRevision' => $this->handoverRevision($customer),
            'trackingOwnership' => app(CustomerTrackingOwnership::class)->status($customer),
            'goalSetupUrl' => $strategy ? route('campaigns.conversion-goal.edit', ['campaign' => $strategy->campaign, 'strategy' => $strategy->uuid]) : null,
        ]);
    }

    public function connect(Request $request, Customer $customer, CustomerTrackingOwnership $ownership)
    {
        $this->authorize('update', $customer);
        $validated = $request->validate([
            'account_id' => ['required', 'string', 'regex:/^\d{1,20}$/D'],
            'container_id' => ['required', 'string', 'regex:/^\d{1,20}$/D'],
        ]);
        $ownership->connect($customer, $validated['account_id'], $validated['container_id']);

        return back()->with('success', 'Your customer-controlled tracking container is connected. Keep its existing snippet if it is already installed; a real event test is still required.');
    }

    /**
     * Provision a platform-managed GTM container for this customer.
     * Creates the container under our platform GTM account, stores the ID,
     * and returns the snippet for installation.
     */
    public function provision(Request $request, Customer $customer, GTMContainerService $gtmService)
    {
        $this->authorize('update', $customer);
        $result = $gtmService->provisionContainerForCustomer($customer);

        if (! $result['success']) {
            return back()->with('error', 'Failed to provision GTM container: '.$result['error']);
        }

        $snippet = $gtmService->getSnippetHtml($result['container_id']);

        return back()->with([
            'success' => ($result['reused'] ?? false) ? 'Your existing tracking container is ready. Its snippet has not changed.' : 'Tracking container created. Install its snippet once on your website.',
            'snippet' => $snippet,
            'customer' => $customer->fresh(),
        ]);
    }

    /**
     * Verify the GTM snippet is installed on the customer's website by scanning it.
     */
    public function verifyInstalled(Request $request, Customer $customer, GTMContainerService $gtmService)
    {
        $this->authorize('update', $customer);
        if (! $customer->gtm_container_id) {
            return back()->with('error', 'No GTM container has been provisioned yet.');
        }

        if (! $customer->website) {
            return back()->with('error', 'No website URL is configured for this customer.');
        }

        $result = $gtmService->verifySnippetInstalled($customer);

        if (! $result['success']) {
            return back()->with('error', 'Could not verify installation: '.$result['error']);
        }

        if ($result['installed']) {
            return back()->with([
                'success' => 'Website snippet detected. Test a real successful event and confirm it in Google Ads before launching; snippet detection alone does not verify conversions.',
                'customer' => $customer->fresh(),
            ]);
        }

        if (! empty($result['detected']) || ! empty($result['signals'])) {
            return back()->with('error', 'Other tracking was detected, but the assigned container was missing. Check the container owner and conversion destination before installing another tag to avoid duplicate events.');
        }

        return back()->with([
            'error' => 'Snippet not detected yet. Make sure you\'ve added both the <head> and <body> snippets, then try again.',
            'customer' => $customer->fresh(),
        ]);
    }

    /**
     * Email the snippet to whoever manages the customer's website.
     *
     * The install step is the one thing on the critical path an owner-operator
     * usually cannot do, and this page gave them nowhere to go. Without it
     * there are no conversions, so nothing downstream — cost per enquiry,
     * the forecast's accuracy, the optimisation agents — has anything to work
     * with.
     */
    public function handoff(Request $request, Customer $customer, GTMContainerService $gtmService)
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'email' => 'required|email|max:255',
        ]);

        if (! $customer->gtm_container_id) {
            return response()->json([
                'message' => 'There is no container to send yet — set up tracking first.',
            ], 422);
        }

        $snippet = $gtmService->getSnippetHtml($customer->gtm_container_id);

        Mail::to($validated['email'])->queue(new TrackingSnippetHandoff(
            $customer,
            $snippet,
            $request->user()->name ?: $customer->name,
        ));

        Log::info('GTM snippet handed off', [
            'customer_id' => $customer->id,
            'sent_to' => $validated['email'],
        ]);

        return response()->json(['sent' => true]);
    }

    /**
     * Re-scan customer website for any GTM container (including pre-existing ones).
     */
    public function rescan(Request $request, Customer $customer, GTMDetectionService $gtmDetectionService)
    {
        $this->authorize('update', $customer);
        if (! $customer->website) {
            return back()->with('error', 'Customer does not have a website URL configured');
        }

        try {
            // domcontentloaded is enough to see the GTM snippet; networkidle0 never
            // settles on pages with live analytics/ads and burns the whole timeout.
            $htmlContent = app(\App\Services\Crawling\WebsiteRenderer::class)->html($customer->website);
        } catch (\Throwable $e) {
            report($e);
            Log::warning('GTMSetupController: Browsershot failed, falling back to HTTP', ['error' => $e->getMessage()]);
            $htmlContent = app(\App\Services\Crawling\PublicWebsiteFetcher::class)->get($customer->website)->throw()->body();
        }

        if (! $htmlContent) {
            return back()->with('error', 'Could not fetch website content. Please check the website URL.');
        }

        $metadata = $gtmDetectionService->getDetectionMetadata($htmlContent);

        $customer->update([
            'gtm_detected' => $metadata['detected'],
            'gtm_detected_at' => $metadata['detected_at'],
        ]);

        // If they already have a provisioned container this is just a detection scan
        $message = $metadata['detected']
            ? 'GTM detected on your website (container: '.$metadata['container_id'].')'
            : 'No GTM container detected on your website.';

        return back()->with(['success' => $message, 'customer' => $customer->fresh()]);
    }

    /**
     * JSON endpoint: return current GTM status.
     */
    public function getStatus(Request $request, Customer $customer, GTMContainerService $gtmService)
    {
        $this->authorize('update', $customer);

        return response()->json([
            'success' => true,
            'handoverRevision' => $this->handoverRevision($customer),
            'trackingOwnership' => app(CustomerTrackingOwnership::class)->status($customer),
            'handover_revision' => $this->handoverRevision($customer),
            'status' => [
                'provisioned' => (bool) $customer->gtm_container_id,
                'container_id' => $customer->gtm_container_id,
                'gtm_installed' => $customer->gtm_installed,
                'last_verified' => $customer->gtm_last_verified,
                'gtm_detected' => $customer->gtm_detected,
            ],
        ]);
    }

    private function handoverRevision(Customer $customer): string
    {
        $strategy = Strategy::whereHas('campaign', fn ($query) => $query->where('customer_id', $customer->id))
            ->where('platform', 'ilike', '%google%')->where('campaign_type', 'search')->latest('id')->value('uuid');

        return hash('sha256', json_encode([$strategy, $customer->setup_handover, $customer->gtm_config,
            $customer->gtm_installed, $customer->gtm_last_verified, $customer->handover_at, $customer->google_ads_customer_id]));
    }
}
