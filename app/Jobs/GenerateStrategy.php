<?php

namespace App\Jobs;

use App\Models\ABTest;
use App\Models\AgentActivity;
use App\Models\Campaign;
use App\Models\CustomerPage;
use App\Models\EnabledPlatform;
use App\Models\FacebookAdsPerformanceData;
use App\Models\GoogleAdsPerformanceData;
use App\Models\KnowledgeBase;
use App\Models\LandingPageAudit;
use App\Models\Recommendation;
use App\Notifications\StrategyGenerationFailed;
use App\Prompts\StrategyPrompt;
use App\Services\GeminiService;
use App\Services\KnowledgeBaseSearchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenerateStrategy implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The widest target CPA the bigint cpa_target column holds, in micros.
     *
     * Kept well inside PHP_INT_MAX so the float bounds check in
     * cpaTargetMicros() cannot itself overflow on the way in.
     */
    private const MAX_CPA_TARGET_MICROS = 9_000_000_000_000_000_000;

    public $timeout = 720;

    /**
     * @var \App\Models\Campaign
     */
    public $campaign;

    /**
     * Create a new job instance.
     */
    public function __construct(Campaign $campaign)
    {
        $this->campaign = $campaign;
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->campaign->customer()->advertising()->exists()) {
            return;
        }

        Log::info("Starting strategy generation for campaign {$this->campaign->id} (customer: {$this->campaign->customer_id})");

        // Mark strategy generation as started
        $this->campaign->update([
            'strategy_generation_started_at' => now(),
            'strategy_generation_completed_at' => null,
            'strategy_generation_error' => null,
        ]);

        try {
            // Step 1: Resolve customer user IDs for knowledge base search
            Log::info("Resolving user IDs for customer {$this->campaign->customer_id}");
            $customerUserIds = $this->campaign->customer->users()->pluck('users.id')->toArray();
            Log::info('Found '.count($customerUserIds)." users for customer {$this->campaign->customer_id}");

            // Verify that knowledge base / customer pages exist so we can give a useful error early
            $hasKb = KnowledgeBase::where('customer_id', $this->campaign->customer_id)->exists();
            $hasPages = CustomerPage::where('customer_id', $this->campaign->customer_id)->exists();
            if (! $hasKb && ! $hasPages) {
                Log::warning("No knowledge base or customer pages found for customer {$this->campaign->customer_id}");
                $this->failWithError('No knowledge base content found. Please add content to your knowledge base before generating strategies.');

                return;
            }
            Log::info('Knowledge base exists: '.($hasKb ? 'yes' : 'no').', customer pages: '.($hasPages ? 'yes' : 'no'));

            // Step 1.25: Fetch brand guidelines if available
            Log::info("Checking for brand guidelines for customer ID: {$this->campaign->customer_id}");
            $brandGuidelines = $this->campaign->customer->brandGuideline ?? null;
            if (! $brandGuidelines) {
                Log::warning("No brand guidelines found for customer ID: {$this->campaign->customer_id}");
            } else {
                Log::info("Brand guidelines found with quality score: {$brandGuidelines->extraction_quality_score}");
            }

            // Step 1.5: Gather any pending recommendations.
            Log::info("Fetching pending recommendations for campaign {$this->campaign->id}");
            $recommendations = Recommendation::where('campaign_id', $this->campaign->id)
                ->where('status', 'pending')
                ->get();
            Log::info("Found {$recommendations->count()} pending recommendations");

            // Step 1.55: If we have recommendations (re-generation), compute a plain-English
            // performance_gap so the AI understands *why* the previous strategy underperformed.
            $performanceGap = null;
            if ($recommendations->isNotEmpty()) {
                $gData = GoogleAdsPerformanceData::where('campaign_id', $this->campaign->id)
                    ->where('date', '>=', now()->subDays(7)->toDateString())
                    ->selectRaw('AVG(ctr) as avg_ctr, AVG(cpc) as avg_cpc, SUM(conversions) as total_conversions, SUM(cost) as total_cost')
                    ->first();
                $fData = FacebookAdsPerformanceData::where('campaign_id', $this->campaign->id)
                    ->where('date', '>=', now()->subDays(7)->toDateString())
                    ->selectRaw('AVG(ctr) as avg_ctr, AVG(cpc) as avg_cpc, SUM(conversions) as total_conversions, SUM(cost) as total_cost')
                    ->first();

                $gaps = [];
                foreach ([['google', $gData], ['facebook', $fData]] as [$platform, $data]) {
                    if (! $data || ! $data->total_cost) {
                        continue;
                    }
                    $ctr = round(($data->avg_ctr ?? 0) * 100, 2);
                    $conversions = round($data->total_conversions ?? 0, 1);
                    $spend = round($data->total_cost ?? 0, 2);
                    $cpa = $conversions > 0 ? round($spend / $conversions, 2) : null;
                    $gaps[] = ucfirst($platform).": CTR {$ctr}%, ".($cpa ? "CPA \${$cpa}" : "{$conversions} conversions").' over last 7 days';
                }
                $performanceGap = ! empty($gaps) ? implode('; ', $gaps) : null;
            }

            // Step 1.75: Get enabled platforms
            Log::info("Fetching enabled platforms for campaign {$this->campaign->id}");
            $enabledPlatforms = EnabledPlatform::getEnabledPlatformNames();
            Log::info('Found '.count($enabledPlatforms).' enabled platforms: '.implode(', ', $enabledPlatforms));

            // Step 1.8: Use campaign's user-selected platforms if available, otherwise fall back to plan-allowed filter
            if (! empty($this->campaign->platforms)) {
                // Filter user selection to only include system-enabled platforms (safety check)
                $enabledPlatforms = array_values(array_filter($this->campaign->platforms, function ($p) use ($enabledPlatforms) {
                    return in_array(strtolower($p), array_map('strtolower', $enabledPlatforms), true);
                }));
                Log::info("Using campaign-selected platforms for campaign {$this->campaign->id}: ".implode(', ', $enabledPlatforms));
            } else {
                // Fall back to the account's plan-allowed platforms. Its own
                // comment called this a legacy fallback and it took
                // users()->first() — not even the owner.
                $customer = $this->campaign->customer;
                if ($customer) {
                    $allowed = $customer->allowedPlatforms();
                    $enabledPlatforms = array_values(array_filter($enabledPlatforms, function ($p) use ($allowed) {
                        return in_array(strtolower($p), $allowed, true);
                    }));
                    Log::info("Plan-filtered platforms for campaign {$this->campaign->id}: ".implode(', ', $enabledPlatforms));
                }
            }

            if (empty($enabledPlatforms)) {
                Log::error("No enabled platforms found for campaign {$this->campaign->id}. Cannot generate strategy.");
                $this->failWithError('No advertising platforms are currently enabled. Please contact support.');

                return;
            }

            // Step 1.9: Load competitor intelligence if available
            $competitors = $this->campaign->customer->competitors()
                ->whereNotNull('last_analyzed_at')
                ->take(10)
                ->get();
            Log::info("Found {$competitors->count()} analyzed competitors for campaign {$this->campaign->id}");

            // Step 1.95: Load CRO audit results for the campaign's landing page (if any)
            $landingPageUrl = $this->campaign->landing_page_url ?? null;
            $croAudit = null;
            if ($landingPageUrl) {
                $croAudit = LandingPageAudit::where('customer_id', $this->campaign->customer_id)
                    ->where('url', $landingPageUrl)
                    ->orderByDesc('created_at')
                    ->first();
            }

            // Step 1.96: Load last 3 resolved A/B test winners for this customer's campaigns
            $abTestWinners = ABTest::whereHas('campaign', fn ($q) => $q->where('customer_id', $this->campaign->customer_id))
                ->whereIn('status', [ABTest::STATUS_SIGNIFICANT, ABTest::STATUS_APPLIED])
                ->orderByDesc('updated_at')
                ->take(3)
                ->get();

            // Step 2: Build a slim prompt — no KB dump; the model will search what it needs.
            Log::info("Building agentic strategy prompt for campaign {$this->campaign->id}");
            $buildPrompt = fn (?string $knowledge) => StrategyPrompt::build(
                $this->campaign,
                $knowledge,
                $recommendations->toArray(),
                $brandGuidelines,
                $enabledPlatforms,
                $competitors,
                $croAudit,
                $abTestWinners,
                $performanceGap
            );

            // Step 3: Use Vertex tools where available. The configured text
            // provider can work from retrieved website evidence without Vertex.

            $gemini = app(GeminiService::class);
            $searchService = app(KnowledgeBaseSearchService::class)->forCampaign($this->campaign->id);
            $campaignCustomerId = $this->campaign->customer_id;

            $toolDeclarations = [
                [
                    'name' => 'search_knowledge_base',
                    'description' => 'Search the client\'s website content and knowledge base for specific business information. Use this to find pricing, products, services, service areas, target audience, testimonials, brand voice, or any other details needed to craft compelling, specific ad copy.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => [
                                'type' => 'string',
                                'description' => 'What to search for (e.g. "pricing packages", "service areas", "target audience", "testimonials", "products")',
                            ],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ];

            $generationContext = ['campaign_id' => $this->campaign->id, 'customer_id' => $campaignCustomerId, 'task_type' => 'strategy'];
            $result = null;
            if (filled(config('services.google.project_id')) && config('ai.text_provider') !== 'xai') {
                try {
                    $result = $gemini->generateWithFunctionCalling(
                        config('ai.models.pro'),
                        StrategyPrompt::getSystemInstruction(),
                        $buildPrompt(null),
                        $toolDeclarations,
                        function (string $name, array $args) use ($searchService, $campaignCustomerId) {
                            if ($name === 'search_knowledge_base') {
                                $query = trim($args['query'] ?? '');
                                Log::info("GenerateStrategy: KB search: \"{$query}\" for customer {$campaignCustomerId}");

                                return $searchService->search($campaignCustomerId, $query);
                            }

                            return "Unknown tool: {$name}";
                        },
                        [
                            'temperature' => 1,
                            'topP' => 0.95,
                            'topK' => 40,
                            'maxOutputTokens' => 65535,
                        ],
                        $generationContext
                    );
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            if (! $result) {
                $offer = mb_substr((string) $this->campaign->product_focus, 0, 200);
                $evidence = $searchService->search($campaignCustomerId, $offer.' services offers pricing audience locations', 6);
                $result = $gemini->generateContent(
                    config('ai.models.pro'),
                    $buildPrompt($evidence),
                    ['responseMimeType' => 'application/json', 'maxOutputTokens' => 16384],
                    systemInstruction: StrategyPrompt::getSystemInstruction(),
                    maxRetries: 1,
                    context: $generationContext,
                );
            }

            if (! $result) {
                Log::error("Failed to generate strategy for campaign {$this->campaign->id}: No response from the configured text providers");
                $this->failWithError('AI service did not return a response. Please try again.');

                return;
            }

            $jsonText = $result['text'] ?? null;

            if (! $jsonText) {
                Log::error("Failed to generate strategy for campaign {$this->campaign->id}: No text content in response");
                $this->failWithError('AI service returned an empty response. Please try again.');

                return;
            }

            Log::info("Found JSON text content for campaign {$this->campaign->id}, length: ".strlen($jsonText));

            $strategyData = $this->extractStrategyJson($jsonText);

            if (! $strategyData) {
                Log::error("Failed to parse JSON response for campaign {$this->campaign->id}", [
                    'raw_preview' => substr($jsonText, 0, 500),
                ]);
                $this->failWithError('The AI returned a response that could not be parsed. Please try regenerating.');

                return;
            }

            if (! isset($strategyData['strategies'])) {
                Log::error("AI response parsed but missing 'strategies' key for campaign {$this->campaign->id}", [
                    'keys_present' => array_keys($strategyData),
                    'raw_preview' => substr($jsonText, 0, 500),
                ]);
                $this->failWithError('The AI response was missing expected strategy data. Please try regenerating.');

                return;
            }

            Log::info("Successfully parsed strategy data for campaign {$this->campaign->id}, found ".count($strategyData['strategies']).' strategies');

            \Illuminate\Support\Facades\DB::transaction(function () use ($strategyData, $enabledPlatforms) {
                $current = Campaign::whereKey($this->campaign->id)->lockForUpdate()->firstOrFail();
                // Approval can change while the model is working. Normalize its
                // suggestions inside the approval lock using the current budget.
                $document = \App\Services\Campaigns\StrategyDocument::fromArray(
                    $strategyData, $enabledPlatforms, (float) $current->daily_budget, requireCreativeCandidates: true,
                    googleDefault: \App\Services\Campaigns\StrategyDocument::preferredGoogleType($current)
                );
                $strategyData['strategies'] = $document->strategies;
                $oldStrategies = $current->strategies()->get(['id', 'platform', 'campaign_type', 'bidding_strategy']);
                $oldIds = $oldStrategies->modelKeys();
                $singleLandingPage = $oldStrategies->contains(fn ($prior) => \App\Services\Campaigns\SingleGoogleSearchLandingPage::enabled($prior));
                $generationId = (string) \Illuminate\Support\Str::uuid();
                // Step 4: Parse the response and save the platform-specific strategies.
                Log::info("Creating strategy records for campaign {$this->campaign->id}");
                foreach ($strategyData['strategies'] as $index => $strategy) {
                    Log::info("Creating strategy #{$index} for platform '{$strategy['platform']}' on campaign {$this->campaign->id}");

                    // Budget mode is an operator choice. Preserve the campaign's fixed
                    // limit across generation and discard any model-proposed envelope.
                    unset($strategy['bidding_strategy']['google_total_budget'], $strategy['bidding_strategy']['single_landing_page']);
                    if ($singleLandingPage && $strategy['campaign_type'] === 'search' && str_contains(strtolower($strategy['platform']), 'google')) {
                        $strategy['bidding_strategy']['single_landing_page'] = true;
                    }
                    if (array_key_exists('google_total_budget', $current->spend_guardrails ?? [])) {
                        $strategy['bidding_strategy']['google_total_budget'] = $current->spend_guardrails['google_total_budget'];
                    }

                    // Inject landing_page_url into bidding_strategy to avoid schema changes
                    if (isset($strategy['landing_page_url'])) {
                        $strategy['bidding_strategy']['landing_page_url'] = $strategy['landing_page_url'];
                    }

                    try {
                        $newStrategy = $this->campaign->strategies()->create([
                            'platform' => $strategy['platform'],
                            'campaign_type' => $strategy['campaign_type'],
                            'creative_concepts' => $strategy['creative_concepts'] ?? null,
                            'creative_candidates' => $strategy['creative_candidates'] ?? null,
                            'daily_budget' => $strategy['daily_budget'],
                            'generation_id' => $generationId,
                            'ad_extensions' => $strategy['ad_extensions'] ?? [],
                            'conversion_goals' => $strategy['conversion_goals'] ?? [],
                            'ad_copy_strategy' => is_array($strategy['ad_copy_strategy']) ? implode("\n\n", $strategy['ad_copy_strategy']) : ($strategy['ad_copy_strategy'] ?? ''),
                            'imagery_strategy' => is_array($strategy['imagery_strategy']) ? implode("\n\n", $strategy['imagery_strategy']) : ($strategy['imagery_strategy'] ?? ''),
                            'video_strategy' => is_array($strategy['video_strategy']) ? implode("\n\n", $strategy['video_strategy']) : ($strategy['video_strategy'] ?? ''),
                            'bidding_strategy' => $strategy['bidding_strategy'],
                            'cpa_target' => $this->cpaTargetMicros($strategy['bidding_strategy']['parameters']['targetCpaMicros'] ?? null),
                            'revenue_cpa_multiple' => $strategy['revenue_cpa_multiple'],
                            // Never for a campaign nobody asked for — see
                            // Campaign::allowsAutomaticVideo().
                            'generate_video' => $this->campaign->allowsAutomaticVideo()
                                ? ($strategy['generate_video'] ?? true)
                                : false,
                        ]);

                        // Create TargetingConfig if targeting data is present
                        if (isset($strategy['targeting'])) {
                            $targeting = $strategy['targeting'];
                            $newStrategy->targetingConfig()->create([
                                'interests' => $targeting['interests'] ?? [],
                                'behaviors' => $targeting['behaviors'] ?? [],
                                'age_min' => $targeting['age_min'] ?? 18,
                                'age_max' => $targeting['age_max'] ?? 65,
                                'genders' => $targeting['genders'] ?? ['all'],
                                'geo_locations' => $targeting['geo_locations'] ?? [],
                                ...($newStrategy->campaign_type === 'performance_max' ? ['google_options' => [
                                    'search_themes' => \App\Services\GoogleAds\PerformanceMaxServices\AddAudienceSignals::themes($targeting['search_themes'] ?? []),
                                ]] : []),
                                'platform' => $strategy['platform'],
                            ]);
                            Log::info("Created targeting config for strategy {$newStrategy->id}");
                        }

                        Log::info("Successfully created strategy #{$index} for campaign {$this->campaign->id}");
                    } catch (\Throwable $e) {
                        Log::error("Failed to create strategy #{$index} for campaign {$this->campaign->id}: ".$e->getMessage());
                        throw $e;
                    }
                }

                app(\App\Services\Creative\RetireCampaignCollateral::class)->retire($this->campaign);
                $this->campaign->strategies()->whereIn('id', $oldIds)->delete();
            });

            Log::info("Successfully generated and saved strategies for campaign {$this->campaign->id}");

            // Mark strategy generation as completed
            $this->campaign->update([
                'strategy_generation_completed_at' => now(),
            ]);
            // Both manual and automatically generated campaigns arrive here.
            // Research is queued after the new strategy transaction commits;
            // it proposes a plan without authorizing any customer's spending.
            app(\App\Services\Campaigns\CampaignMarketResearchWorkflow::class)->request($this->campaign);

            /*
             * Tell them it is ready.
             *
             * Only failure was ever announced: a customer heard from us when
             * strategy generation broke and never when it worked. The whole
             * funnel depends on them coming back to review and deploy, and
             * nothing invited them to.
             */
            $firstStrategy = $this->campaign->strategies()->latest('id')->first();
            if ($firstStrategy) {
                app(\App\Services\NotificationService::class)
                    ->notifyStrategyReady($this->campaign, $firstStrategy);
            }

            $strategyCount = count($strategyData['strategies']);
            AgentActivity::record(
                'strategy',
                'generated_strategies',
                "Generated {$strategyCount} ".($strategyCount === 1 ? 'strategy' : 'strategies')." for \"{$this->campaign->name}\"",
                $this->campaign->customer_id,
                $this->campaign->id,
                ['strategy_count' => $strategyCount]
            );

        } catch (\Throwable $e) {
            Log::error("Error generating strategy for campaign {$this->campaign->id}: ".$e->getMessage(), [
                'campaign_id' => $this->campaign->id,
                'customer_id' => $this->campaign->customer_id,
                'exception' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            // failWithError records the failure AND notifies the user.
            // Updating the columns directly here used to skip the notification
            // for exactly the failures nobody predicted — the user watched a
            // spinner while the error sat unread in the database.
            $this->failWithError('Strategy generation hit an unexpected error. Our team has been notified — please try regenerating in a few minutes.');

            // Rethrow so the queue records the real failure (and its details).
            throw $e;
        }
    }

    /**
     * Record the error and notify the campaign's users.
     */
    /**
     * Robustly extract the strategy JSON object from the model's raw text.
     *
     * Handles three common failure modes:
     *   1. Clean JSON — returned as-is after trimming.
     *   2. Markdown fenced JSON — strips ```json ... ``` wrappers.
     *   3. JSON embedded in prose — extracts the outermost { ... } block,
     *      which occurs when the model prefixes or suffixes with commentary
     *      despite being instructed not to.
     */
    private function extractStrategyJson(string $raw): ?array
    {
        $text = trim($raw);

        // Pass 1: strip markdown fences anywhere in the string
        $text = preg_replace('/```json\s*/i', '', $text);
        $text = preg_replace('/```/', '', $text);
        $text = trim($text);

        // Pass 2: try a straight decode first (fast path for well-behaved responses)
        $data = json_decode($text, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            return $data;
        }

        // Pass 3: extract the outermost JSON object using brace counting
        // Handles prose before/after the JSON block
        $start = strpos($text, '{');
        if ($start !== false) {
            $depth = 0;
            $end = null;
            for ($i = $start; $i < strlen($text); $i++) {
                if ($text[$i] === '{') {
                    $depth++;
                } elseif ($text[$i] === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $end = $i;
                        break;
                    }
                }
            }

            if ($end !== null) {
                $candidate = substr($text, $start, $end - $start + 1);
                $data = json_decode($candidate, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
                    Log::info("GenerateStrategy: JSON extracted via brace-counting fallback for campaign {$this->campaign->id}");

                    return $data;
                }
            }
        }

        Log::error("GenerateStrategy: All JSON extraction passes failed for campaign {$this->campaign->id}", [
            'json_error' => json_last_error_msg(),
            'raw_preview' => substr($raw, 0, 300),
        ]);

        return null;
    }

    /**
     * Normalise the model's target CPA before it reaches the micros column.
     *
     * Whatever comes back here is model output: a float, a numeric string, or
     * a figure wider than the column. An unstorable value used to surface as
     * SQLSTATE 22003 partway through the strategy loop, which took down the
     * whole generation and left the strategies already created for the earlier
     * platforms behind. Drop the value instead — every reader treats a null
     * cpa_target as "no target", which is the truth in that case.
     */
    private function cpaTargetMicros(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $micros = (float) $value;

        if (! is_finite($micros) || $micros < 0 || $micros > self::MAX_CPA_TARGET_MICROS) {
            Log::warning("Discarding unusable targetCpaMicros for campaign {$this->campaign->id}", [
                'value' => $value,
            ]);

            return null;
        }

        return (int) round($micros);
    }

    protected function failWithError(string $message): void
    {
        $this->campaign->update([
            'strategy_generation_completed_at' => now(),
            'strategy_generation_error' => $message,
        ]);

        $cacheKey = "strategy_fail_notif:{$this->campaign->id}";
        if (\Illuminate\Support\Facades\Cache::has($cacheKey)) {
            return;
        }
        \Illuminate\Support\Facades\Cache::put($cacheKey, true, now()->addHours(24));

        $customer = $this->campaign->customer;
        if ($customer) {
            foreach ($customer->users as $user) {
                $user->notify(new StrategyGenerationFailed($this->campaign, $message));
            }
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('GenerateStrategy failed: '.$exception->getMessage(), [
            'exception' => $exception->getTraceAsString(),
        ]);
    }
}
