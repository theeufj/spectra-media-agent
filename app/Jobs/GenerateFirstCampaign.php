<?php

namespace App\Jobs;

use App\Mail\FirstCampaignReady;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\CustomerPage;
use App\Prompts\FirstCampaignPrompt;
use App\Services\GeminiService;
use App\Services\KnowledgeBase\KnowledgeBaseRetriever;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Build a customer's first campaign for them, from their own website.
 *
 * By the time the crawl finishes the platform knows their brand voice,
 * audience, messaging and every page they sell from. Asking them to then fill
 * in a nine-step wizard describing the business we just read is the reason
 * sixteen accounts pasted a URL and none of them ever built anything.
 *
 * WHAT THIS DELIBERATELY DOES NOT DO: charge anybody, or set a budget anyone is
 * committed to. The model proposes a daily budget and explains it, but
 * budget_confirmed_at stays null and deployment refuses until a human accepts
 * the figure — because that number is multiplied by seven and charged up front.
 *
 * Never throws. This runs unbidden at the end of onboarding; a failure here
 * means the customer does not get a bonus, not that their signup broke.
 */
class GenerateFirstCampaign implements ShouldQueue
{
    /**
     * A soft-deleted customer/campaign mid-queue means the work is moot —
     * discard quietly instead of filling failed_jobs with ModelNotFound.
     */
    public $deleteWhenMissingModels = true;

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * How many pages with real text on them the crawl must have found.
     *
     * COUNTED ON CONTENT, NOT ON ROWS. This gate originally counted
     * customer_pages, and production showed why that fails: one Shopify store
     * had 1,236 crawled pages of which 3 held more than 300 characters — the
     * crawler had captured navigation chrome and "there was a problem loading
     * this website" instead of product text. Another had 51 pages and 1 with
     * content. Both would have sailed through a row count and been handed a
     * generic campaign, which is the exact "worse than nothing" first
     * impression this gate exists to prevent.
     */
    public const MIN_SUBSTANTIVE_PAGES = 4;

    /*
       Four, not five, measured against every account that has ever been
       crawled. The distribution is bimodal and there is nothing in the middle
       of it:

           1 substantive page    5 customers   (the chrome-only crawls above)
           2 pages               0
           3 pages               0
           4 pages               2 customers   (real sites, one page short)
           5+ pages             13 customers

       So a threshold anywhere from 2 to 4 admits the same two accounts and
       excludes the same five. Five was a cliff that caught a tenth of all
       crawls for no benefit, and what it cost them is the whole point of this
       job: declining means the customer is handed the eight-step wizard
       instead of a written campaign, which is the experience
       ExtractBrandGuidelines describes as why sixteen accounts were crawled
       and none of them built anything.

       Found by walking the managed signup: yourfirststore.com crawls four
       pages of 2,632 to 3,945 characters — ample material — and missed by one.
    */

    /**
     * Below this a page is chrome — a menu, a cookie banner, an error. Chosen
     * against real data: the healthy accounts average 2,000–4,500 characters a
     * page, the unusable ones 100–240.
     */
    public const MIN_CONTENT_CHARS = 300;

    /**
     * @param  bool  $paidFor  bypass the content threshold — see qualifies()
     */
    public function __construct(public Customer $customer, public bool $paidFor = false) {}

    public function handle(GeminiService $gemini, KnowledgeBaseRetriever $knowledgeBase): void
    {
        try {
            // Re-checked rather than trusted from dispatch time: a queued
            // job can run minutes later, by which point the customer may
            // have built a campaign themselves.
            if (! self::qualifies($this->customer, $this->paidFor)) {
                return;
            }

            $brand = $this->customer->brandGuideline;
            $pageTitles = CustomerPage::where('customer_id', $this->customer->id)
                ->orderBy('id')
                ->limit(40)
                ->pluck('title')
                ->filter()
                ->values()
                ->all();

            // The campaign has to be about what they actually sell, in their own
            // words. Brand guidelines are a summary of the site and page titles
            // are its table of contents; neither says what is on offer. This
            // pulls the pages that answer that question straight from the
            // knowledge base the crawl built.
            $pages = $knowledgeBase->search(
                $this->customer,
                'What products or services does this business sell, who buys them, and what makes them worth choosing?',
                limit: 10,
            );

            $response = $gemini->generateContent(
                model: config('ai.models.default'),
                prompt: FirstCampaignPrompt::generate($this->customer, $brand, $pageTitles, $pages),
                config: ['temperature' => 0.6, 'maxOutputTokens' => 1500],
                systemInstruction: FirstCampaignPrompt::systemInstruction(),
                context: ['customer_id' => $this->customer->id, 'task_type' => 'strategy'],
            );

            $brief = $this->decode($response['text'] ?? '');

            if (! Customer::advertisingEnabledFor($this->customer->id)) {
                return;
            }

            if ($brief === null) {
                Log::warning('GenerateFirstCampaign: model returned nothing usable', [
                    'customer_id' => $this->customer->id,
                ]);

                // ExtractBrandGuidelines skipped its own "your site is ready"
                // email on the promise this job would notify instead. Keep that
                // promise even when the bonus campaign falls through — the scan
                // itself succeeded, and the user can build a campaign by hand.
                $this->sendCrawlCompletedFallback();

                return;
            }

            $campaign = $this->createFrom($brief);

            Log::info('GenerateFirstCampaign: campaign created', [
                'customer_id' => $this->customer->id,
                'campaign_id' => $campaign->id,
            ]);

            // Same path a hand-built campaign takes, so the customer has
            // something real to review rather than an empty shell.
            GenerateStrategy::dispatch($campaign);

            $this->notify($campaign);
        } catch (\Throwable $e) {
            // report() reaches the admin exception dashboard; Log::error alone
            // does not. Onboarding must survive this failing.
            report($e);
            Log::error('GenerateFirstCampaign failed', [
                'customer_id' => $this->customer->id,
                'error' => $e->getMessage(),
            ]);

            $this->sendCrawlCompletedFallback();
        }
    }

    /**
     * The scan finished but the bonus campaign didn't materialise. Send the
     * same crawl-completed email the non-qualifying path sends, so the user
     * still hears their site is ready instead of nothing at all.
     */
    private function sendCrawlCompletedFallback(): void
    {
        try {
            if (! Customer::advertisingEnabledFor($this->customer->id)) {
                return;
            }

            $totalPages = CustomerPage::where('customer_id', $this->customer->id)->count();

            foreach ($this->customer->users as $user) {
                $user->notify(new \App\Notifications\SiteScanCompleted(
                    $this->customer,
                    $totalPages,
                ));
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Does this account look like a real business with a real website?
     *
     * Public and static because the caller needs to ask before dispatching:
     * ExtractBrandGuidelines sends a different email depending on the answer,
     * and it cannot wait for a queued job to tell it.
     */
    public static function qualifies(Customer $customer, bool $paidFor = false): bool
    {
        if (! config('first_campaign.enabled', true) || ! Customer::advertisingEnabledFor($customer->id)) {
            return false;
        }

        // One per customer, and never over the top of work they did themselves.
        if (Campaign::where('customer_id', $customer->id)->exists()) {
            return false;
        }

        // The knowledge base, not customer_pages: this is the text the campaign
        // is actually written from, so it is the thing worth counting.
        $substantive = DB::table('knowledge_bases')
            ->where('customer_id', $customer->id)
            ->whereRaw('length(content) >= ?', [self::MIN_CONTENT_CHARS])
            ->count();

        /*
           The threshold gates a free bonus, not a paid deliverable.

           Unprompted, this campaign is a gift we offer because the crawl went
           well, and declining to write one from four pages of chrome is the
           right call — a generic campaign is a worse first impression than
           none. A one-time setup customer is the opposite case: they have paid
           US$999 specifically for this campaign, they cannot reach the wizard
           to build one themselves, and nothing else in the engagement will ever
           produce it. Refusing leaves them paid-up and permanently stalled.

           Found by walking the funnel: yourfirststore.com crawled four pages of
           2.6k–3.9k characters each — ample material — and missed the
           five-page bar by one. The customer paid, the account and tracking
           were built, and the journey then sat at "writing your campaign"
           forever.
        */
        if ($paidFor && $substantive > 0) {
            return true;
        }

        if ($substantive < self::MIN_SUBSTANTIVE_PAGES) {
            Log::info('GenerateFirstCampaign skipped: crawl found too little readable content', [
                'customer_id' => $customer->id,
                'substantive_pages' => $substantive,
                'total_pages' => CustomerPage::where('customer_id', $customer->id)->count(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Tell them it is waiting.
     *
     * Guarded per recipient: one bad address must not stop the others hearing
     * about it, and the campaign exists either way.
     */
    private function notify(Campaign $campaign): void
    {
        foreach ($this->customer->users as $user) {
            try {
                Mail::to($user->email)->queue(new FirstCampaignReady($campaign, $user->name));

                // Bell only — FirstCampaignReady already covers the inbox,
                // but nothing in the app itself said the scan finished.
                $user->notify(new \App\Notifications\SiteScanCompleted(
                    $this->customer,
                    CustomerPage::where('customer_id', $this->customer->id)->count(),
                    campaign: $campaign,
                    withMail: false,
                ));
            } catch (\Throwable $e) {
                report($e);
                Log::error('Failed to send first-campaign email', [
                    'campaign_id' => $campaign->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $text): ?array
    {
        // Models wrap JSON in code fences however firmly you ask them not to.
        $clean = trim(preg_replace('/^```(?:json)?|```$/m', '', trim($text)) ?? '');

        $decoded = json_decode($clean, true);

        if (! is_array($decoded) || ! isset($decoded['name'], $decoded['daily_budget'])) {
            return null;
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $brief
     */
    private function createFrom(array $brief): Campaign
    {
        $daily = round((float) $brief['daily_budget'], 2);

        // A model figure is a suggestion, not a mandate. Clamped so a
        // misplaced decimal cannot present someone with a four-figure daily
        // spend, and floored so the campaign is not dead on arrival.
        $daily = max(5.0, min(200.0, $daily));

        return Campaign::create([
            'customer_id' => $this->customer->id,
            'name' => Str::limit(trim((string) $brief['name']), 60, ''),
            'reason' => $brief['reason'] ?? null,
            'goals' => $brief['goals'] ?? null,
            'target_market' => $brief['target_market'] ?? null,
            'voice' => $brief['voice'] ?? null,
            'primary_kpi' => $brief['primary_kpi'] ?? null,
            'product_focus' => $brief['product_focus'] ?? null,
            'landing_page_url' => $this->customer->website,
            'platforms' => ['google'],
            'daily_budget' => $daily,
            // Seven days at the suggested rate — the same window deployment
            // charges for, so the two figures cannot disagree.
            'total_budget' => round($daily * 7, 2),
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(30)->toDateString(),
            'status' => 'draft',
            'auto_generated_at' => now(),
            // Deliberately null: nothing may be charged against a number no
            // human has looked at. DeploymentController enforces this.
            'budget_confirmed_at' => null,
            'budget_rationale' => $brief['budget_rationale'] ?? null,
        ]);
    }
}
