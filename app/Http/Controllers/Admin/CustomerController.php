<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdSpendTransaction;
use App\Models\AgentActivity;
use App\Models\Customer;
use App\Models\FacebookAdsPerformanceData;
use App\Models\GoogleAdsPerformanceData;
use App\Services\ActivityLogger;
use App\Services\Customers\DeactivateCustomerService;
use App\Services\Customers\HandOverAccount;
use App\Services\KnowledgeBase\KnowledgeHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;

/**
 * Admin views of customer accounts and their per-platform ad account identifiers.
 *
 * Extracted from the former 1,000-line AdminController.
 */
class CustomerController extends Controller
{
    public function customersIndex()
    {
        // withCount, not with: the table shows `campaigns_count` and nothing
        // else off the relation, and eager-loading it here pulled every
        // campaign row in the system into memory and then into the page props.
        $customers = Customer::with(['users.assignedPlan'])->withCount('campaigns')->get();
        $plans = \App\Models\Plan::active()->ordered()->get();

        // Row-level coverage lights, same rules as the workspace page.
        // Grouped aggregates rather than per-customer queries — this table
        // lists every customer.
        $guidelines = \App\Models\BrandGuideline::query()
            ->selectRaw('customer_id, max(extraction_quality_score) as quality, bool_or(user_verified) as verified')
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id')
            ->map(fn ($row) => [
                'quality' => (int) $row->getAttribute('quality'),
                'verified' => (bool) $row->getAttribute('verified'),
            ]);
        $kbCoverage = \App\Models\KnowledgeBase::query()
            ->whereNull('excluded_at')
            ->selectRaw("customer_id, count(*) as selected, count(case when processing_status = 'ready' then 1 end) as ready, count(case when length(trim(coalesce(content, ''))) > 0 then 1 end) as readable")
            ->groupBy('customer_id')->get()->keyBy('customer_id');
        $keywordCounts = \App\Models\Keyword::selectRaw('customer_id, count(*) as c')->groupBy('customer_id')->pluck('c', 'customer_id');
        $signedOffCampaigns = \App\Models\Campaign::whereHas('strategies', fn ($q) => $q->whereNotNull('signed_off_at'))
            ->selectRaw('customer_id, count(*) as c')->groupBy('customer_id')->pluck('c', 'customer_id');
        $adCopyCounts = \App\Models\AdCopy::join('strategies', 'strategies.id', '=', 'ad_copies.strategy_id')
            ->join('campaigns', 'campaigns.id', '=', 'strategies.campaign_id')
            ->selectRaw('campaigns.customer_id, count(*) as c')->groupBy('campaigns.customer_id')->pluck('c', 'customer_id');
        $imageCounts = \App\Models\ImageCollateral::where('image_collaterals.is_active', true)
            ->join('campaigns', 'campaigns.id', '=', 'image_collaterals.campaign_id')
            ->selectRaw('campaigns.customer_id, count(*) as c')->groupBy('campaigns.customer_id')->pluck('c', 'customer_id');

        $customers->each(function ($customer) use ($guidelines, $kbCoverage, $keywordCounts, $signedOffCampaigns, $adCopyCounts, $imageCounts) {
            $guideline = $guidelines->get($customer->id);
            $kb = $kbCoverage->get($customer->id);
            $selectedKnowledge = (int) ($kb?->getAttribute('selected') ?? 0);
            $readyKnowledge = (int) ($kb?->getAttribute('ready') ?? 0);
            $readableKnowledge = (int) ($kb?->getAttribute('readable') ?? 0);
            $keywords = (int) ($keywordCounts[$customer->id] ?? 0);
            $campaignTotal = $customer->campaigns_count;
            $campaignsSigned = (int) ($signedOffCampaigns[$customer->id] ?? 0);
            $copies = (int) ($adCopyCounts[$customer->id] ?? 0);
            $images = (int) ($imageCounts[$customer->id] ?? 0);

            $customer->setAttribute('coverage', [
                'brand' => ! $guideline ? 'red' : (($guideline['verified'] && $guideline['quality'] >= 7) ? 'green' : 'orange'),
                'knowledge' => $selectedKnowledge === 0 || $readableKnowledge === 0 ? 'red' : ($readyKnowledge === $selectedKnowledge ? 'green' : 'orange'),
                'campaigns' => $campaignTotal === 0 ? 'red' : ($campaignsSigned >= $campaignTotal ? 'green' : 'orange'),
                'creative' => ($copies > 0 && $images > 0) ? 'green' : (($copies > 0 || $images > 0) ? 'orange' : 'red'),
                'keywords' => $keywords >= 5 ? 'green' : ($keywords > 0 ? 'orange' : 'red'),
            ]);
        });

        return Inertia::render('Admin/Customers', [
            'customers' => $customers,
            'plans' => $plans,
        ]);
    }

    /**
     * Show detailed view of a customer including campaigns, strategies, and collateral.
     */
    /**
     * Close a one-time setup engagement: stamp the handover and email the
     * customer the keys (account id + the two steps to go live).
     */
    /**
     * The manual handover, for the cases the automatic one could not close.
     *
     * A fully successful setup-only deployment hands itself over — see
     * HandOverAccount and the job that calls it. This button exists for the
     * remainder: a partial deploy, a failed invite that has since been fixed,
     * an account created outside the normal flow.
     */
    public function markHandedOver(Customer $customer, HandOverAccount $handover)
    {
        try {
            $result = $handover->handOver($customer);
        } catch (\Throwable $e) {
            report($e);

            return back()->with('flash', ['type' => 'error',
                'message' => 'Google account access could not be verified. The handover is still pending; retry the check.']);
        }

        if ($result['handed_over']) {
            return redirect()->back()->with('flash', [
                'type' => 'success',
                'message' => $result['invited']
                    ? 'Account access verified for '.implode(', ', $result['invited']).'. Website event testing and billing remain separate.'
                    : "Handover recorded — {$customer->name} has the keys.",
            ]);
        }

        return redirect()->back()->with('flash', match ($result['reason'] ?? '') {
            'not_setup_only' => [
                'type' => 'error',
                'message' => 'Handover only applies to one-time setup customers.',
            ],
            'already_handed_over' => [
                'type' => 'success',
                'message' => "{$customer->name} was already handed over.",
            ],
            'pause_unconfirmed' => [
                'type' => 'error',
                'message' => 'Resolve the spending hold and confirm the pause in Google Ads before handing over this account.',
            ],
            'no_account' => [
                'type' => 'error',
                'message' => "{$customer->name} has no Google Ads account yet, so there is nothing to hand over.",
            ],
            'approval_pending' => [
                'type' => 'info',
                'message' => 'Google requires a second account administrator to approve access for '
                    .implode(', ', $result['awaiting_approval']).'. No invitation email has been sent yet.',
            ],
            'identity_required' => ['type' => 'info', 'message' => 'The customer must confirm their Google login before we can send access.'],
            'invitation_pending' => ['type' => 'info', 'message' => 'The Google invitation is awaiting customer acceptance. Handover is not complete.'],
            'tracking_pending' => ['type' => 'info', 'message' => 'The customer must select and verify a Tag Manager account they control.'],
            'campaign_pending' => ['type' => 'info', 'message' => 'Campaign verification is still pending.'],
            default => [
                'type' => 'error',
                'message' => 'Could not invite '.implode(', ', array_keys($result['failed']))
                    .' to the Google Ads account, so the handover was not recorded. '
                    .reset($result['failed']),
            ],
        });
    }

    public function customerShow(Customer $customer)
    {
        $customer->load([
            'users',
            'campaigns' => function ($query) {
                $query->with(['strategies' => function ($q) {
                    $q->withCount(['adCopies', 'imageCollaterals', 'videoCollaterals']);
                }]);
            },
        ]);

        $credit = $customer->adSpendCredit;
        $campaignIds = $customer->campaigns()->pluck('id');

        $googleSpend = GoogleAdsPerformanceData::whereIn('campaign_id', $campaignIds)->sum('cost');
        $facebookSpend = FacebookAdsPerformanceData::whereIn('campaign_id', $campaignIds)->sum('cost');
        $totalActualSpend = round($googleSpend + $facebookSpend, 2);
        // Positive, and inclusive of the legacy 'debit' rows. Summing the raw
        // amounts mixed negative deductions with positive adjustments and
        // dropped 'debit' entirely, so this rendered as a negative "total
        // debited" and an "unreconciled" figure inflated by twice the amount
        // already billed — the number the Reconcile button then acted on.
        $totalDebited = $credit ? AdSpendTransaction::totalDebited($credit->getKey()) : 0.0;

        // Everything we've emailed this customer: rows stamped with their id
        // at send time, plus unstamped framework mail (password resets,
        // invitations) matched by recipient address. The address branch is
        // restricted to unstamped rows — a user can belong to several
        // customers, and mail stamped for one must not appear in another's
        // history.
        $emailLogs = \App\Models\EmailLog::query()
            ->where(function ($query) use ($customer) {
                $query->where('customer_id', $customer->id)
                    ->orWhere(fn ($q) => $q->whereNull('customer_id')
                        ->whereIn('to_email', $customer->users->pluck('email')->filter()->all()));
            })
            ->latest()
            ->limit(100)
            ->get(['id', 'to_email', 'subject', 'mailable', 'created_at'])
            ->map(fn ($log) => [
                'id' => $log->id,
                'to_email' => $log->to_email,
                'subject' => $log->subject,
                'type' => $log->mailable ? class_basename($log->mailable) : null,
                'sent_at' => $log->created_at,
            ]);

        /*
           A setup-only build that finished but did not hand itself over.

           The handover is automatic on a clean deploy, so the only customers
           left holding this button are the ones where something failed —
           a platform that errored mid-deploy, or an invite Google rejected.
           Without a flag they are indistinguishable from a build still in
           progress, which is how one would sit here unnoticed.
        */
        $handoverPending = $customer->service_type === 'setup_only'
            && ! $customer->handover_at
            && $customer->campaigns
                ->flatMap->strategies
                ->contains(fn ($strategy) => $strategy->deployed_at !== null);
        $latestAccessActivity = $customer->google_ads_customer_id ? AgentActivity::where('customer_id', $customer->id)
            ->whereIn('action', ['google_ads_admin_invitation_sent', 'google_ads_admin_approval_pending'])
            ->where('details->google_ads_customer_id', $customer->cleanGoogleCustomerId())
            ->latest('id')->first() : null;

        return Inertia::render('Admin/CustomerDetail', [
            'customer' => $customer,
            'handoverPending' => $handoverPending,
            'googleApprovalPending' => ! $customer->handover_at && $latestAccessActivity?->action === 'google_ads_admin_approval_pending',
            'emailLogs' => $emailLogs,
            'bm_configured' => app(\App\Services\FacebookAds\BusinessManagerService::class)->isConfigured(),
            'adSpendCredit' => $credit ? [
                'current_balance' => (float) $credit->current_balance,
                'initial_credit_amount' => (float) $credit->initial_credit_amount,
                'status' => $credit->status,
                'payment_status' => $credit->payment_status,
                'total_actual_spend' => $totalActualSpend,
                'total_debited' => $totalDebited,
                'unreconciled' => round($totalActualSpend - $totalDebited, 2),
            ] : null,
        ]);
    }

    /**
     * Everything the customer's AI workspace has produced, on one page:
     * brand guidelines, campaign strategies, ad copy, and creative. This is
     * the admin's monitoring view — spotting a bad extraction, an off-brand
     * image, or a strategy that misread the business before the customer
     * (or their audience) does.
     */
    public function customerWorkspace(Customer $customer)
    {
        $brandGuideline = \App\Models\BrandGuideline::where('customer_id', $customer->id)
            ->latest('extracted_at')
            ->first();

        // The heavy JSON columns (execution_plan/result) stay out of the
        // payload — this page is for reviewing content, not debugging runs.
        $campaigns = $customer->campaigns()
            ->latest()
            ->with([
                'strategies' => function ($q) {
                    $q->select([
                        'id', 'campaign_id', 'platform', 'campaign_type', 'daily_budget',
                        'status', 'signed_off_at', 'deployed_at', 'deployment_status',
                        'deployment_error', 'ad_copy_strategy', 'imagery_strategy',
                        'video_strategy', 'bidding_strategy', 'created_at',
                    ])->with([
                        'adCopies',
                        // Inactive rows included: superseded creative (a refined
                        // image deactivates its parent) is exactly what an admin
                        // reviewing history needs to see.
                        'imageCollaterals' => fn ($iq) => $iq->latest(),
                        'videoCollaterals' => fn ($vq) => $vq->latest(),
                    ]);
                },
                // Campaign-level media: wizard uploads, AI seeds, shared videos.
                'imageCollaterals' => fn ($iq) => $iq->whereNull('strategy_id')->latest(),
                'videoCollaterals' => fn ($vq) => $vq->whereNull('strategy_id')->latest(),
            ])
            ->get();

        $harvested = \App\Models\HarvestedAsset::where('customer_id', $customer->id)
            ->whereIn('status', ['classified', 'processed'])
            ->latest()
            ->limit(24)
            ->get(['id', 'cloudfront_url', 'classification', 'source_page_url', 'status', 'created_at']);

        // The knowledge base is what every campaign is written FROM — a bad
        // crawl surfaces here first. Excerpts only; full content by request.
        $knowledgePages = \App\Models\KnowledgeBase::where('customer_id', $customer->id)
            ->latest()
            ->limit(150)
            ->get(['id', 'title', 'url', 'source_type', 'original_filename', 'created_at', 'processing_status', 'processing_error', 'excluded_at', 'fetched_at', 'indexed_at', 'embedding_model', \Illuminate\Support\Facades\DB::raw('length(content) as content_length'), \Illuminate\Support\Facades\DB::raw('left(content, 300) as excerpt')]);

        $keywords = \App\Models\Keyword::where('customer_id', $customer->id)
            ->orderByDesc('created_at')
            ->limit(200)
            ->get(['id', 'campaign_id', 'keyword_text', 'match_type', 'status', 'source', 'intent', 'funnel_stage', 'quality_score']);

        return Inertia::render('Admin/CustomerWorkspace', [
            'customer' => $customer->only(['id', 'uuid', 'name', 'website', 'country', 'currency_code', 'created_at']),
            'brandGuideline' => $brandGuideline,
            'campaigns' => $campaigns,
            'harvestedAssets' => $harvested,
            'knowledgePages' => $knowledgePages,
            'creativeBriefs' => \App\Models\CreativeBrief::where('customer_id', $customer->id)->latest()->limit(50)->get(),
            'personas' => \App\Models\Persona::where('customer_id', $customer->id)->latest()->get(),
            'proposals' => \App\Models\Proposal::where('customer_id', $customer->id)->latest()
                ->get(['id', 'client_name', 'industry', 'budget', 'currency_code', 'goals', 'platforms', 'status', 'created_at']),
            'keywords' => $keywords,
            'negativeKeywordLists' => \App\Models\NegativeKeywordList::where('customer_id', $customer->id)->get(),
            'products' => \App\Models\Product::where('customer_id', $customer->id)->latest()->limit(12)
                ->get(['id', 'title', 'image_link', 'price', 'sale_price', 'currency_code', 'availability', 'brand']),
            'seoAudits' => \App\Models\SeoAudit::where('customer_id', $customer->id)->latest()->limit(5)
                ->get(['id', 'url', 'score', 'created_at']),
            'landingPageAudits' => \App\Models\LandingPageAudit::where('customer_id', $customer->id)->latest()->limit(5)
                ->get(['id', 'url', 'message_match_score', 'cta_count', 'primary_cta', 'created_at']),
            'knowledge' => [
                ...app(KnowledgeHealth::class)->forCustomer($customer->id),
                'pages' => \App\Models\KnowledgeBase::where('customer_id', $customer->id)->count(),
                'primary_model' => config('ai.models.embedding'),
                'harvested_total' => \App\Models\HarvestedAsset::where('customer_id', $customer->id)->count(),
                'keywords_total' => \App\Models\Keyword::where('customer_id', $customer->id)->count(),
                'products_total' => \App\Models\Product::where('customer_id', $customer->id)->count(),
            ],
        ]);
    }

    public function knowledgeStatus(Customer $customer, KnowledgeHealth $health)
    {
        return response()->json(['health' => $health->forCustomer($customer->id)]);
    }

    /**
     * Show performance dashboard for a customer (admin view).
     */
    public function customerDashboard(Customer $customer)
    {
        $customer->load('users');
        $campaigns = $customer->campaigns()->orderBy('created_at', 'desc')->get();

        return Inertia::render('Admin/CustomerDashboard', [
            'customer' => $customer,
            'campaigns' => $campaigns,
            'defaultCampaign' => $campaigns->first(),
        ]);
    }

    /**
     * Update the Facebook Ad Account ID for a customer (admin only).
     */
    public function updateCustomerFacebook(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'facebook_ads_account_id' => 'nullable|string|max:50',
            'facebook_page_url' => 'nullable|string|max:500',
        ]);

        $updates = [
            'facebook_ads_account_id' => $validated['facebook_ads_account_id'] ?: null,
            // Mark as BM-managed whenever an admin assigns an account ID — this is the
            // gate that allows FacebookAdsExecutionAgent to deploy campaigns.
            'facebook_bm_owned' => ! empty($validated['facebook_ads_account_id']),
        ];

        if (! empty($validated['facebook_page_url'])) {
            $parsed = Customer::parseFacebookPageUrl($validated['facebook_page_url']);
            if ($parsed) {
                $updates['facebook_page_id'] = $parsed['page_id'];
                if ($parsed['page_name']) {
                    $updates['facebook_page_name'] = $parsed['page_name'];
                }
            }
        }

        $customer->update($updates);

        Log::info('Admin updated Facebook settings', [
            'customer_id' => $customer->id,
            'facebook_ads_account_id' => $customer->facebook_ads_account_id,
            'facebook_page_id' => $customer->facebook_page_id,
        ]);

        return redirect()->back()->with('success', 'Facebook Ad Account ID updated.');
    }

    /**
     * Update the Microsoft Ads IDs for a customer (admin only).
     */
    public function updateCustomerMicrosoft(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'microsoft_ads_customer_id' => 'nullable|string|max:50',
            'microsoft_ads_account_id' => 'nullable|string|max:50',
        ]);

        $customer->update([
            'microsoft_ads_customer_id' => $validated['microsoft_ads_customer_id'] ?: null,
            'microsoft_ads_account_id' => $validated['microsoft_ads_account_id'] ?: null,
        ]);

        Log::info('Admin updated Microsoft Ads settings', [
            'customer_id' => $customer->id,
            'microsoft_ads_customer_id' => $customer->microsoft_ads_customer_id,
            'microsoft_ads_account_id' => $customer->microsoft_ads_account_id,
        ]);

        return redirect()->back()->with('success', 'Microsoft Ads account updated.');
    }

    /**
     * Update the Google Ads IDs for a customer (admin only).
     * Used when Standard Access is pending and sub-accounts are created manually in Google Ads UI.
     */
    public function updateCustomerGoogle(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'google_ads_customer_id' => 'nullable|string|max:50',
            'google_ads_manager_customer_id' => 'nullable|string|max:50',
        ]);

        // Strip dashes (Google Ads UI shows xxx-xxx-xxxx but API uses digits only)
        $customerId = $validated['google_ads_customer_id']
            ? preg_replace('/[^0-9]/', '', $validated['google_ads_customer_id'])
            : null;
        $managerId = $validated['google_ads_manager_customer_id']
            ? preg_replace('/[^0-9]/', '', $validated['google_ads_manager_customer_id'])
            : null;

        // Default manager to active MCC if not provided but customer ID is set
        if ($customerId && ! $managerId) {
            $managerId = config('googleads.mcc_customer_id');
        }

        $customer->update([
            'google_ads_customer_id' => $customerId,
            'google_ads_manager_customer_id' => $managerId,
        ]);

        // Trigger conversion tracking setup when a Google Ads account is connected for the first time
        if ($customerId && ! $customer->conversion_action_id) {
            \App\Jobs\SetupConversionTracking::dispatch($customer)->delay(now()->addSeconds(10));
        }

        Log::info('Admin updated Google Ads settings', [
            'customer_id' => $customer->id,
            'google_ads_customer_id' => $customer->google_ads_customer_id,
            'google_ads_manager_customer_id' => $customer->google_ads_manager_customer_id,
        ]);

        return redirect()->back()->with('success', 'Google Ads account updated.');
    }

    /**
     * Delete a customer, after stopping everything they are spending.
     *
     * The order matters more than the deletion does. This used to be a hard
     * delete with nothing behind it, so the campaigns on every platform kept
     * running and kept charging while the records identifying them were
     * destroyed — the action most likely to be taken *because* someone wanted
     * the spending to stop was the one that removed the means to stop it.
     *
     * A customer whose campaigns could not all be paused is not deleted. Being
     * told why is more useful than a tidy customer list and an unexplained bill.
     */
    public function deleteCustomer(Request $request, Customer $customer, DeactivateCustomerService $deactivator)
    {
        // Typing the name is the confirmation. A UI dialog is advice; this is
        // the part an accidental request cannot satisfy.
        if ($request->input('confirm_name') !== $customer->name) {
            return redirect()->back()->with('flash', [
                'type' => 'error',
                'message' => 'Type the customer name exactly to confirm deletion.',
            ]);
        }

        $result = $deactivator->pauseAllCampaigns($customer);

        if ($result['failed'] > 0) {
            return redirect()->back()->with('flash', [
                'type' => 'error',
                'message' => "Not deleted — {$result['failed']} campaign(s) could not be paused and would keep spending: "
                    .implode(' | ', array_slice($result['errors'], 0, 3)),
            ]);
        }

        ActivityLogger::customer('deleted', $customer);

        Log::warning('Admin deleted customer', [
            'customer_id' => $customer->id,
            'customer_name' => $customer->name,
            'admin_id' => $request->user()?->id,
            'campaigns_paused' => $result['paused'],
        ]);

        // Soft delete — the trail survives, and the customer can be restored.
        $customer->delete();

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => "Deleted \"{$customer->name}\" after pausing {$result['paused']} campaign(s).",
        ]);
    }

    /**
     * Bring back a soft-deleted customer.
     *
     * Their campaigns stay paused: restoring the record should not restart
     * spending on its own.
     */
    public function restoreCustomer(int $customerId)
    {
        $customer = Customer::withTrashed()->findOrFail($customerId);
        $customer->restore();

        ActivityLogger::customer('restored', $customer);

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => "Restored \"{$customer->name}\". Their campaigns remain paused.",
        ]);
    }
}
