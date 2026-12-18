<?php

namespace App\Services\Agents;

use App\Models\Competitor;
use App\Models\Customer;
use App\Models\KnowledgeBase;
use App\Prompts\CompetitorDiscoveryPrompt;
use App\Services\Agents\Concerns\ParsesLlmJson;
use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\GeminiService;
use App\Services\GoogleSearchService;
use App\Services\Observatory\AgentTrace;
use Illuminate\Support\Facades\Log;

/**
 * CompetitorDiscoveryAgent
 *
 * An agentic service that uses AI with Google Search grounding to discover
 * competitors based on the customer's website content and industry.
 *
 * Flow:
 * 1. Gathers context from customer's knowledge base (sitemap content)
 * 2. Uses Google Custom Search API to find competitors programmatically
 * 3. Uses Gemini with Google Search grounding for AI-enhanced discovery
 * 4. Validates discovered URLs
 * 5. Stores new competitors in the database
 */
class CompetitorDiscoveryAgent
{
    use ParsesLlmJson;

    protected GeminiService $gemini;

    protected GoogleSearchService $searchService;

    protected array $config;

    public function __construct(GeminiService $gemini, ?GoogleSearchService $searchService = null)
    {
        $this->gemini = $gemini;
        $this->searchService = $searchService ?? new GoogleSearchService;
        $this->config = config('competitive_intelligence', [
            'max_competitors' => 10,
            'discovery_model' => config('ai.models.default'),
        ]);
    }

    /**
     * Discover competitors for a customer.
     *
     * @param  Customer  $customer  The customer to find competitors for
     * @return array Results including discovered competitors
     */
    public function discover(Customer $customer): array
    {
        $results = [
            'customer_id' => $customer->id,
            'competitors_found' => [],
            'competitors_saved' => 0,
            'discovery_methods' => [],
            'warnings' => [],
            'errors' => [],
        ];

        try {
            // Step 1: Gather knowledge base content
            $knowledgeBaseContent = $this->getKnowledgeBaseSummary($customer);

            // Step 2: Get existing competitors to exclude
            $existingCompetitors = $this->getExistingCompetitorDomains($customer);

            Log::info('CompetitorDiscoveryAgent: Starting discovery', [
                'customer_id' => $customer->id,
                'website' => $customer->website,
                'existing_competitors' => count($existingCompetitors),
                'has_knowledge_base' => ! empty($knowledgeBaseContent),
                'search_api_configured' => $this->searchService->isConfigured(),
            ]);

            // Step 3: Try Google Custom Search API first (structured results)
            if ($this->searchService->isConfigured()) {
                try {
                    $searchResults = $this->discoverViaSearchAPI($customer, $existingCompetitors);
                    $results['discovery_methods'][] = 'google_custom_search';
                } catch (\Throwable $e) {
                    report($e);
                    $results['warnings'][] = 'custom_search_unavailable';
                    $searchResults = [];
                }

                foreach ($searchResults as $competitorData) {
                    $saved = $this->saveCompetitor($customer, $competitorData);
                    if ($saved) {
                        $results['competitors_saved']++;
                        $results['competitors_found'][] = $competitorData;
                    }
                }
            } else {
                $results['warnings'][] = 'custom_search_not_configured';
            }

            // Step 4: Use Gemini with Google Search grounding for AI-enhanced discovery
            // Fall back to website + business type context when knowledge base is empty
            $geminiContext = $knowledgeBaseContent;
            if (empty($geminiContext) && ! empty($customer->website)) {
                $geminiContext = "Website: {$customer->website}\n"
                    ."Business: {$customer->name}\n"
                    .'Type: '.($customer->business_type ?? $customer->industry ?? 'unknown')."\n"
                    .'Description: '.($customer->description ?? '');
            }

            if (! empty($geminiContext)) {
                app(AgentTrace::class)->step('competitor_discovery', $results['warnings'] ? 'degraded' : 'started', [
                    'provider' => 'gemini_grounded_search', 'reason' => $results['warnings'][0] ?? 'enhance_custom_search',
                    'source' => $knowledgeBaseContent ? 'customer_knowledge_base' : 'website_context',
                ]);
                $results['discovery_methods'][] = 'gemini_grounded_search';
                $aiResults = $this->discoverViaGemini($customer, $geminiContext, $existingCompetitors);

                foreach ($aiResults as $competitorData) {
                    $saved = $this->saveCompetitor($customer, $competitorData);
                    if ($saved) {
                        $results['competitors_saved']++;
                        $results['competitors_found'][] = $competitorData;
                    }
                }

            }

            // A refresh with no new discoveries can still analyse existing competitors.
            if (empty($results['discovery_methods']) || (! $existingCompetitors && empty($results['competitors_found']))) {
                $results['errors'][] = 'No competitors discovered through any method';
            }

            Log::info('CompetitorDiscoveryAgent: Discovery complete', [
                'customer_id' => $customer->id,
                'found' => count($results['competitors_found']),
                'saved' => $results['competitors_saved'],
                'methods' => $results['discovery_methods'],
            ]);

        } catch (\Throwable $e) {
            report($e);
            $results['errors'][] = 'Discovery failed before all sources could be checked.';
            Log::error('CompetitorDiscoveryAgent: Exception', [
                'customer_id' => $customer->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }

        app(AgentTrace::class)->step('competitor_discovery', $results['errors'] ? 'failed' : 'completed', [
            'source' => $results['discovery_methods'], 'added_count' => $results['competitors_saved'],
            'reason' => $results['errors'] ? 'discovery_incomplete' : ($results['competitors_saved'] ? 'new_competitors' : 'no_new_competitors'),
        ]);

        return $results;
    }

    /**
     * Discover competitors using Google Custom Search API.
     */
    protected function discoverViaSearchAPI(Customer $customer, array $existingCompetitors): array
    {
        $competitors = [];
        $ourDomain = Competitor::extractDomain($customer->website ?? '');

        // Build search query based on business type/industry
        $businessType = $customer->business_type ?? $customer->industry ?? 'business';

        $searchResults = $this->searchService->searchCompetitors(
            $businessType,
            $customer->country
        );

        if (isset($searchResults['error'])) {
            throw new \RuntimeException('Custom Search unavailable. Trying grounded search.');
        }

        foreach ($searchResults['competitors'] ?? [] as $result) {
            $domain = $result['domain'] ?? '';

            // Skip if it's our own domain or already tracked
            if ($domain === $ourDomain || in_array($domain, $existingCompetitors)) {
                continue;
            }

            // Skip common non-competitor sites
            if ($this->isExcludedDomain($domain)) {
                continue;
            }

            $competitors[] = [
                'url' => $result['link'],
                'domain' => $domain,
                'name' => $result['title'] ?? $domain,
                'description' => $result['snippet'] ?? null,
                'competition_type' => 'direct',
                'why_competitor' => "Found via search: {$result['search_query']}",
                'discovery_source' => 'google_custom_search',
            ];
        }

        Log::info('CompetitorDiscoveryAgent: Search API results', [
            'customer_id' => $customer->id,
            'competitors_found' => count($competitors),
        ]);

        return $competitors;
    }

    /**
     * Discover competitors using Gemini with Google Search grounding.
     */
    protected function discoverViaGemini(Customer $customer, string $knowledgeBaseContent, array $existingCompetitors): array
    {
        $competitors = [];
        $ourDomain = Competitor::extractDomain($customer->website ?? '');

        // Build the discovery prompt with sitemap context
        $prompt = CompetitorDiscoveryPrompt::build(
            $customer->name,
            $customer->website ?? '',
            $knowledgeBaseContent,
            $customer->business_type ?? $customer->industry ?? null,
            $existingCompetitors
        );

        $response = $this->gemini->generateContent(
            $this->config['discovery_model'] ?? config('ai.models.default'),
            $prompt,
            ['temperature' => 0.3],
            CompetitorDiscoveryPrompt::getSystemInstruction(),
            enableGoogleSearch: true,
            context: ['customer_id' => $customer->id, 'operation' => 'competitor_discovery', 'task_type' => 'research',
                'require_search_grounding' => true],
        );
        if (empty($response['web_source_count'])) {
            app(AgentTrace::class)->step('search_sources', 'unavailable', ['reason' => 'no_verified_search_response']);
            throw new \RuntimeException('Grounded search did not supply web sources.');
        }
        app(AgentTrace::class)->step('search_sources', 'observed', ['count' => $response['web_source_count']]);
        $parsed = $this->parseJson($response['text'] ?? '');
        $candidates = $parsed['competitors'] ?? $parsed;
        if (! $parsed || ! is_array($candidates) || ! array_is_list($candidates)) {
            throw new \RuntimeException('Grounded search returned no usable discovery response.');
        }

        foreach (array_slice($candidates, 0, $this->config['max_competitors'] ?? 10) as $candidate) {
            if (! is_array($candidate) || ! is_string($candidate['url'] ?? null)) {
                continue;
            }
            $domain = Competitor::extractDomain($candidate['url']);
            if ($domain === $ourDomain || in_array($domain, $existingCompetitors, true) || $this->isExcludedDomain($domain)) {
                continue;
            }
            $candidate['domain'] = $domain;
            $candidate['discovery_source'] = 'gemini_grounded_search';
            $competitors[] = $candidate;
        }

        return $competitors;
    }

    /**
     * Get a summary of the customer's knowledge base for context.
     */
    protected function getKnowledgeBaseSummary(Customer $customer): string
    {
        // A user can manage multiple websites. Queue workers have no tenant scope.
        $pages = KnowledgeBase::where('customer_id', $customer->id)
            ->where('source_type', 'url')->where('processing_status', 'ready')
            ->whereNull('excluded_at')->whereNotNull('content')
            ->take(10)
            ->get(['url', 'content']);

        if ($pages->isEmpty()) {
            return '';
        }

        // Build a summary
        $summary = [];
        foreach ($pages as $page) {
            $content = substr($page->content, 0, 1000); // First 1000 chars
            $summary[] = "URL: {$page->url}\nContent: {$content}";
        }

        return implode("\n\n---\n\n", $summary);
    }

    /**
     * Check if a domain should be excluded from competitor discovery.
     */
    protected function isExcludedDomain(string $domain): bool
    {
        $excludedDomains = [
            'wikipedia.org',
            'facebook.com',
            'twitter.com',
            'linkedin.com',
            'instagram.com',
            'youtube.com',
            'pinterest.com',
            'reddit.com',
            'yelp.com',
            'bbb.org',
            'google.com',
            'apple.com',
            'amazon.com',
            'ebay.com',
            'craigslist.org',
            'indeed.com',
            'glassdoor.com',
            'gov',
            'edu',
        ];

        foreach ($excludedDomains as $excluded) {
            if (str_contains($domain, $excluded)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get existing competitor domains for a customer.
     */
    protected function getExistingCompetitorDomains(Customer $customer): array
    {
        return $customer->competitors()
            ->pluck('domain')
            ->toArray();
    }

    /**
     * Validate and save a competitor.
     */
    protected function saveCompetitor(Customer $customer, array $data): bool
    {
        try {
            $url = $data['url'] ?? null;

            if (! $url || ! filter_var($url, FILTER_VALIDATE_URL)) {
                Log::debug('CompetitorDiscoveryAgent: Invalid URL', ['url' => $url]);

                return false;
            }

            $domain = Competitor::extractDomain($url);

            // Check if competitor already exists
            $existing = $customer->competitors()->where('domain', $domain)->first();
            if ($existing) {
                Log::debug('CompetitorDiscoveryAgent: Competitor already exists', ['domain' => $domain]);

                return false;
            }

            // Only the public crawler may follow a URL supplied by a model.
            if (! $this->isUrlReachable($url)) {
                Log::debug('CompetitorDiscoveryAgent: URL not reachable', ['url' => $url]);

                return false;
            }

            // Create the competitor record
            $customer->competitors()->create([
                'url' => $url,
                'domain' => $domain,
                'name' => $data['name'] ?? $domain,
                'meta_description' => $data['description'] ?? null,
                'discovery_source' => $data['discovery_source'] ?? 'google_search',
                'messaging_analysis' => [
                    'competition_type' => $data['competition_type'] ?? 'unknown',
                    'why_competitor' => $data['why_competitor'] ?? null,
                    'estimated_size' => $data['estimated_size'] ?? null,
                ],
            ]);

            return true;

        } catch (\Throwable $e) {
            report($e);
            Log::warning('CompetitorDiscoveryAgent: Failed to save competitor', [
                'error' => $e->getMessage(),
                'data' => $data,
            ]);

            return false;
        }
    }

    /**
     * Quick check if URL is reachable.
     */
    protected function isUrlReachable(string $url): bool
    {
        try {
            return app(PublicWebsiteFetcher::class)->get($url)->successful();
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
