<?php

namespace App\Jobs;

use App\Models\Customer;
use App\Models\CustomerPage;
use App\Services\BrandGuidelineExtractorService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ExtractBrandGuidelines implements ShouldQueue
{
    /**
     * A soft-deleted customer/campaign mid-queue means the work is moot —
     * discard quietly instead of filling failed_jobs with ModelNotFound.
     */
    public $deleteWhenMissingModels = true;

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Fail after three genuine errors, not after three attempts.
     *
     * The WithoutOverlapping middleware below releases a losing copy back to
     * the queue, and a release counts as an attempt. With `tries = 3` a loser
     * burned all three on 120s deferrals and died at ~T+360 — past the winner's
     * own 300s timeout, so it failed *because* another copy was doing the work,
     * and failed() then mailed every user "site scan failed" minutes after (or
     * alongside) the winner's SiteScanCompleted. maxExceptions counts only
     * attempts that threw. CrawlPage carries the same pairing for the same
     * reason.
     */
    public int $maxExceptions = 3;

    /**
     * Paired with maxExceptions: bounds the deferrals without bounding retries.
     * A retryUntil() also suppresses the worker's maxTries check outright, which
     * is what stops a release from retiring the job.
     *
     * An hour comfortably covers the lock's 600s expireAfter plus the winner's
     * run, which is all a loser is ever waiting on.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHour();
    }

    /**
     * The number of seconds the job can run before timing out.
     */
    public $timeout = 300; // 5 minutes

    /**
     * Create a new job instance.
     */
    /**
     * $force bypasses the freshness skip below: it exists for the explicit
     * "Re-analyze Website" button, where the user asked for a fresh run and
     * a silent no-op reads as the feature being broken.
     */
    public function __construct(
        protected Customer $customer,
        protected bool $force = false,
        protected bool $sourceRefresh = false,
    ) {}

    /**
     * The onboarding chain dispatches this from every batch that finishes
     * (one per child sitemap, plus the navigation-gap batch), so several
     * copies race. Without this, each ran a full Gemini extraction — and the
     * late ones hit the extractor's rate-limit guard, got null back, and
     * emailed the customer a scan FAILURE minutes after the scan succeeded.
     */
    public function middleware(): array
    {
        return [
            (new \Illuminate\Queue\Middleware\WithoutOverlapping('extract-brand-'.$this->customer->id))
                ->releaseAfter(120)
                ->expireAfter(600),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(BrandGuidelineExtractorService $extractor): void
    {
        if (! Customer::advertisingEnabledFor($this->customer->id)) {
            return;
        }

        Log::info("ExtractBrandGuidelines job started for customer {$this->customer->id}");

        // A fresh guideline means another copy of this job already completed
        // the whole chain — emails, asset harvest, first campaign. Re-running
        // would duplicate all of it.
        $existing = $this->customer->brandGuideline()->first();
        $fingerprint = BrandGuidelineExtractorService::sourceFingerprint($this->customer);
        $lastExtraction = $existing?->getAttribute('extracted_at');
        $savedFingerprint = $existing?->getAttribute('source_fingerprint');
        $sameEvidence = is_string($savedFingerprint) && hash_equals($savedFingerprint, $fingerprint);
        $latestSource = \App\Models\KnowledgeBase::where('customer_id', $this->customer->id)->max('updated_at');
        $sourcesUnchanged = ! $latestSource || ($existing?->extracted_at && \Illuminate\Support\Carbon::parse($latestSource)->lte($existing->extracted_at));
        if ($existing && ($sameEvidence && (! $this->force || $this->sourceRefresh) || (! $this->force && ! $savedFingerprint && $lastExtraction instanceof \Carbon\CarbonInterface && $lastExtraction->gt(now()->subHour()) && $sourcesUnchanged))) {
            Log::info('ExtractBrandGuidelines: fresh guideline already exists, skipping duplicate run', [
                'customer_id' => $this->customer->id,
                'guideline_id' => $existing->id,
            ]);

            /*
             * Except the first campaign, which is cheap to ask for again.
             *
             * "Another copy already completed the whole chain" is true of the
             * emails and the asset harvest, and it was assumed of the campaign
             * — but the winning copy only dispatched that job if the customer
             * qualified at the instant it finished, which is before the crawl
             * has necessarily written the content qualification counts. The
             * job refuses when a campaign exists, so asking again costs
             * nothing and covers the case where the winner did not ask.
             */
            GenerateFirstCampaign::dispatch($this->customer);

            return;
        }

        try {
            $brandGuideline = $extractor->extractGuidelines($this->customer);

            // The extraction can outlive the workspace's advertising access.
            if (! Customer::advertisingEnabledFor($this->customer->id)) {
                return;
            }

            if ($brandGuideline) {
                Log::info('Brand guidelines extracted successfully', [
                    'customer_id' => $this->customer->id,
                    'guideline_id' => $brandGuideline->id,
                    'quality_score' => $brandGuideline->extraction_quality_score,
                ]);

                $totalPages = CustomerPage::where('customer_id', $this->customer->id)->count();

                // The crawl just filled customer_pages, so harvest the site's
                // own imagery now — classified product/lifestyle shots become
                // deployable collateral and the seed pool image generation
                // falls back to. This used to exist only behind a manual
                // button buried in the collateral page, so onboarding never
                // produced it. Idempotent: the job skips already-harvested
                // source URLs.
                HarvestWebsiteAssets::dispatch($this->customer);

                // Everything needed to write their first campaign is now known:
                // brand voice, audience, messaging, and every page they sell
                // from. Asking them to describe that business back to us in a
                // nine-step wizard is why sixteen accounts were crawled and
                // none of them built anything.
                //
                // The job decides for itself whether this account qualifies and
                // never throws — a failure costs the customer a bonus, not
                // their onboarding. It sends its own email when it succeeds, so
                // the crawl notice below is only for accounts that do not
                // qualify.
                /*
                 * Dispatched regardless, and dispatched twice.
                 *
                 * The job re-checks qualification at run time — it says so
                 * itself, because a queued job runs minutes after it was
                 * queued. Gating the dispatch on the same check made that
                 * pointless and lost the campaign outright: qualifies() counts
                 * knowledge base rows above a content threshold, and this runs
                 * the moment extraction finishes, which is not the moment the
                 * crawl has finished writing content into them.
                 *
                 * Seen live on customer 52: brand guideline written,
                 * qualifies() true a minute later, campaigns zero for ever.
                 * The customer confirmed their brand profile and was dropped
                 * into the wizard to build by hand the campaign that should
                 * have been waiting for them.
                 *
                 * The second dispatch catches content that lands late. Both
                 * are safe: the job refuses when a campaign already exists.
                 */
                GenerateFirstCampaign::dispatch($this->customer);
                GenerateFirstCampaign::dispatch($this->customer)->delay(now()->addSeconds(90));

                if (GenerateFirstCampaign::qualifies($this->customer)) {
                    // It sends its own mail when it succeeds, so the crawl
                    // notice below is only for accounts that will not get one.
                    return;
                }

                // Notify all users: brand extraction is complete and the
                // knowledge base is ready. Mail plus the in-app bell — the
                // dashboard checklist flips quietly, and "quietly" is how a
                // customer ends up watching a finished scan wondering if it
                // ever ran.
                foreach ($this->customer->users as $user) {
                    $user->notify(new \App\Notifications\SiteScanCompleted(
                        $this->customer,
                        $totalPages,
                    ));
                }
            } else {
                Log::warning('Brand guideline extraction returned null', [
                    'customer_id' => $this->customer->id,
                ]);

                // Null does not always mean failure: a duplicate dispatch that
                // slipped past the freshness check (e.g. the extractor's own
                // rate-limit guard) returns null while a perfectly good
                // guideline sits in the table. Only report failure when the
                // customer actually has nothing.
                if ($this->customer->brandGuideline()->exists()) {
                    Log::info('ExtractBrandGuidelines: extraction returned null but a guideline exists — not a failure', [
                        'customer_id' => $this->customer->id,
                    ]);

                    return;
                }

                // This is the end of the onboarding chain — nothing downstream
                // runs without a brand guideline, so tell the user now rather
                // than leaving them on "we're scanning your website".
                foreach ($this->customer->users as $user) {
                    $user->notify(new \App\Notifications\SiteScanFailed(
                        $this->customer,
                        'We scanned your site but couldn\'t extract enough about your brand to build campaigns from.'
                    ));
                }
            }

        } catch (\Throwable $e) {
            Log::error('ExtractBrandGuidelines job failed', [
                'customer_id' => $this->customer->id,
                'error' => $e->getMessage(),
            ]);

            // Re-throw to trigger retry mechanism
            throw $e;
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        if (! Customer::advertisingEnabledFor($this->customer->id)) {
            return;
        }

        Log::error('ExtractBrandGuidelines job failed permanently', [
            'customer_id' => $this->customer->id,
            'error' => $exception->getMessage(),
        ]);

        // A racing copy may have finished the extraction while this one was
        // failing. Mailing "our analysis kept failing" to a customer whose
        // guideline is sitting in the table — very possibly right after the
        // winner's SiteScanCompleted — is worse than saying nothing.
        if ($this->customer->brandGuideline()->exists()) {
            Log::info('ExtractBrandGuidelines: job failed but a guideline exists — not notifying', [
                'customer_id' => $this->customer->id,
            ]);

            return;
        }

        // Out of retries — the onboarding chain ends here, so the user must
        // hear about it from us rather than from silence.
        try {
            foreach ($this->customer->users as $user) {
                $user->notify(new \App\Notifications\SiteScanFailed(
                    $this->customer,
                    'Our analysis of your site kept failing partway through.'
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
