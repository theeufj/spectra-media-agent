<?php

namespace App\Services;

use App\Exceptions\GeminiUnavailable;
use App\Models\AiCost;
use App\Support\BillingAlert;
use Google\Auth\CredentialsLoader;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Vertex generation, with model selection, compatibility and pricing in config/ai.php.
 */
class GeminiService
{
    /**
     * Why the most recent attempt failed, for the outage report. Not part of
     * the public contract — callers still get null.
     */
    private ?string $lastFailure = null;

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $context
     * @return array{text: string}|null
     */
    private function generateViaOpenRouter(
        string $prompt,
        array $config,
        ?string $systemInstruction,
        array $context,
        string $failedModel,
    ): ?array {
        $openRouter = app(OpenRouterService::class);

        if (! $openRouter->isConfigured()) {
            return null;
        }

        $result = $openRouter->generateText(
            $prompt,
            $config,
            $systemInstruction,
            array_merge($context, ['task_type' => ($context['task_type'] ?? 'text').':gemini_fallback']),
        );

        if ($result !== null) {
            // Worth a line at warning: the product is working, but on the
            // backup, and somebody should know before the invoice says so.
            Log::warning('GeminiService: served by OpenRouter after Gemini failed', [
                'failed_model' => $failedModel,
                'fallback_model' => config('ai.models.text_grok'),
            ]);
        }

        return $result;
    }

    /**
     * How long one outage stays quiet after it has been reported once.
     *
     * A billing lapse fails every call, and the demo alone makes several per
     * visitor. Reporting each one would bury the dashboard in thousands of rows
     * describing a single problem, which is its own kind of silence.
     */
    private const OUTAGE_REPORT_EVERY_MINUTES = 15;

    /**
     * Put a total generation failure on the admin dashboard.
     *
     * Throttled per distinct cause, so a sustained outage is one row every
     * quarter hour rather than one per request, and two different causes are
     * never collapsed into each other.
     *
     * @param  array<string, mixed>  $context
     */
    private function reportOutage(string $model, array $context): void
    {
        $reason = $this->lastFailure ?? 'no response and no exception';
        $this->lastFailure = null;

        // Keyed on the shape of the failure, not its text: an upstream message
        // that embeds a request id would defeat the throttle entirely.
        $key = 'gemini-outage:'.$model.':'.md5(preg_replace('/\d+/', '#', $reason) ?? $reason);

        try {
            if (! Cache::add($key, true, now()->addMinutes(self::OUTAGE_REPORT_EVERY_MINUTES))) {
                return;
            }
        } catch (\Throwable) {
            // Cache down as well: report anyway rather than swallow the outage.
        }

        report(new GeminiUnavailable(
            "Gemini produced nothing for {$model} or its fallback. {$reason}"
            .($context ? ' Context: '.json_encode($context) : '')
        ));
    }

    private string $project;

    private string $location;

    // Global endpoint for text and image models on Vertex AI.
    private string $vertexBaseUrl;

    // Regional endpoint — Veo video models + gemini-embedding-2 require a specific region (not global)
    private string $videoBaseUrl;

    // Regional embedding endpoint — uses subdomain routing required by gemini-embedding-2-preview
    private string $embeddingBaseUrl;

    // Gemini Files API — used for video upload/extend (no Vertex AI equivalent yet)
    private string $geminiBaseUrl = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private int $maxRetries = 3;

    private int $initialRetryDelayMs = 1000;

    public function __construct()
    {
        $this->project = (string) config('services.google.project_id');
        $this->location = config('services.google.location', 'us-central1');

        $this->vertexBaseUrl = "https://aiplatform.googleapis.com/v1/projects/{$this->project}/locations/global/publishers/google/models/";
        $this->videoBaseUrl = "https://aiplatform.googleapis.com/v1/projects/{$this->project}/locations/{$this->location}/publishers/google/models/";
        $this->embeddingBaseUrl = "https://{$this->location}-aiplatform.googleapis.com/v1/projects/{$this->project}/locations/{$this->location}/publishers/google/models/";
    }

    // ─── Auth ────────────────────────────────────────────────────────────────

    private function getAccessToken(?int $timeout = null): string
    {
        if ($this->project === '') {
            throw new \RuntimeException('Google Vertex project ID is not configured.');
        }

        // Tokens expire after 60 min; cache for 50 to ensure we never send a stale one.
        return Cache::remember('gcp_vertex_access_token', 3000, function () use ($timeout) {
            // Laravel 12 does not call putenv() for .env values, so google/auth's
            // getenv('GOOGLE_APPLICATION_CREDENTIALS') check always returns false.
            // Load the credentials file explicitly via the Laravel config instead.
            $credentialsPath = config('services.google.credentials_path');

            // Fail with something legible. Previously a missing or unreadable
            // credentials file produced "makeCredentials(): Argument #2 ($jsonKey)
            // must be of type array, null given" from deep inside google/auth,
            // which says nothing about which file or why.
            if (! $credentialsPath || ! is_readable($credentialsPath)) {
                throw new \RuntimeException(
                    'Google credentials file is missing or unreadable: '
                    .($credentialsPath ?: '(services.google.credentials_path is not set)')
                );
            }

            $keyData = json_decode(file_get_contents($credentialsPath), true);

            if (! is_array($keyData)) {
                throw new \RuntimeException("Google credentials file is not valid JSON: {$credentialsPath}");
            }

            $credentials = CredentialsLoader::makeCredentials(
                ['https://www.googleapis.com/auth/cloud-platform'],
                $keyData
            );
            $token = $credentials->fetchAuthToken($timeout === null ? null : \Google\Auth\HttpHandler\HttpHandlerFactory::build(new \GuzzleHttp\Client(['timeout' => $timeout, 'connect_timeout' => min(2, $timeout)])));

            return $token['access_token'];
        });
    }

    private function authHeaders(?int $timeout = null): array
    {
        return [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer '.$this->getAccessToken($timeout),
        ];
    }

    public function isVertexConfigured(): bool
    {
        $credentialsPath = config('services.google.credentials_path');

        return $this->project !== '' && $credentialsPath && is_readable($credentialsPath);
    }

    public function checkVertexConnectivity(): bool
    {
        $model = config('ai.models.default');

        return Http::withHeaders($this->authHeaders(5))
            ->timeout(5)
            ->post("{$this->vertexBaseUrl}{$model}:countTokens", [
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Health check']]]],
            ])
            ->successful();
    }

    private function flushTokenCache(): void
    {
        Cache::forget('gcp_vertex_access_token');
    }

    // ─── Text generation ─────────────────────────────────────────────────────

    /**
     * Generates content using a specified Gemini model with retry and fallback.
     *
     * @param  string  $model  The Gemini model to use.
     * @param  string  $prompt  The user prompt.
     * @param  array  $config  Generation config overrides (temperature, maxOutputTokens, etc.).
     * @param  string|null  $systemInstruction  Optional system instruction.
     * @param  bool  $enableThinking  Enable extended thinking (HIGH level).
     * @param  bool  $enableGoogleSearch  Enable Google Search grounding tool.
     * @param  int|null  $maxRetries  Override default retry count.
     * @param  string|null  $imageBase64  Optional base64-encoded image for multimodal input.
     * @param  string  $imageMimeType  MIME type of the image.
     * @param  array  $context  Tracking context: campaign_id, customer_id, operation, task_type.
     *                          task_type applies a preset temperature/topP when not overridden in $config.
     */
    public function generateContent(
        string $model,
        string $prompt,
        array $config = [],
        ?string $systemInstruction = null,
        bool $enableThinking = false,
        bool $enableGoogleSearch = false,
        ?int $maxRetries = null,
        ?string $imageBase64 = null,
        string $imageMimeType = 'image/jpeg',
        array $context = []
    ): ?array {
        $requireSources = ($context['require_search_grounding'] ?? false) === true;
        if ($requireSources && ! $enableGoogleSearch) {
            throw new \InvalidArgumentException('Grounded generation requires Google Search.');
        }
        $maxRetries = $maxRetries ?? $this->maxRetries;
        $startTime = hrtime(true);

        /*
           Grok first, when that is what the account is configured for.

           Every text path in the product — ad copy, strategy, brand
           extraction, the copilot, the public demo — arrives here, so this is
           the one place the decision can be made without touching 53 files
           that inject this class by name. The class keeps its name for the
           same reason; renaming it is a separate change to a great many
           imports, and a misleading name is a smaller problem than a risky
           sweep.

           Falls through to the Gemini chain below when xAI cannot answer,
           which is the whole reason for having two vendors on two balances:
           one lapse is a cost problem rather than an outage. That is not
           hypothetical — a dry Google balance took strategy, brand
           extraction, creative, the copilot and the demo down together for a
           day.
        */
        if (($context['text_provider'] ?? null) !== 'gemini' && $this->shouldUseXai($imageBase64, $enableGoogleSearch)) {
            $viaXai = app(XaiService::class)->generateText($prompt, $config, $systemInstruction, $context);

            if ($viaXai !== null) {
                return $viaXai;
            }

            Log::warning('GeminiService: xAI could not answer; falling through to Gemini', [
                'task_type' => $context['task_type'] ?? null,
            ]);
        }

        $result = $this->attemptGenerate(
            $model, $prompt, $config, $systemInstruction,
            $enableThinking, $enableGoogleSearch, $maxRetries,
            $imageBase64, $imageMimeType, $context, $startTime
        );

        // Model fallback: if primary fails, try the next model in the chain.
        // Use array access — dot notation breaks for model names that contain dots.
        if ($result === null) {
            $fallback = (config('ai.fallback_chain') ?? [])[$model] ?? null;
            if ($fallback) {
                Log::warning("GeminiService: Primary model {$model} failed. Falling back to {$fallback}.");
                $result = $this->attemptGenerate(
                    $fallback, $prompt, $config, $systemInstruction,
                    $enableThinking, $enableGoogleSearch, $maxRetries,
                    $imageBase64, $imageMimeType,
                    array_merge($context, ['fallback_from' => $model]),
                    hrtime(true)
                );
            }
        }

        /*
           Last resort: a different vendor, on a different balance.

           Google moved this project from postpay to prepay without telling
           anyone. When the balance ran dry every text call returned 403
           BILLING_DISABLED — both models, for more than a day — and strategy
           generation, brand extraction, creative, the copilot and the public
           demo all stopped together. One prepaid balance is a single point of
           failure for the entire product.

           Only after Gemini's own chain is exhausted, so nothing changes while
           it is healthy, and the answer is shaped identically: a caller cannot
           tell which vendor replied.
        */
        // This fallback sends text only. A vision task must fail visibly rather
        // than receive an answer from a model that never saw its image.
        // Text-only fallback also cannot supply provider-side search evidence.
        if ($result === null && $imageBase64 === null && ! $requireSources) {
            $result = $this->generateViaOpenRouter($prompt, $config, $systemInstruction, $context, $model);
        }

        if ($result === null) {
            $this->reportOutage($model, $context);
        } elseif ($requireSources && empty($result['web_source_count'])) {
            // Do not spend on another model when an otherwise valid response lacks sources.
            Log::warning('GeminiService: Search returned text without web sources.', ['model' => $model]);

            return null;
        }

        return $result;
    }

    /**
     * Whether this particular call can be served by xAI.
     *
     * Two kinds cannot, and silently degrading them would be worse than
     * ignoring the setting:
     *
     * An image in the prompt is a vision call, and this client sends text
     * only — routing one there would drop the picture and answer confidently
     * about nothing.
     *
     * Google Search grounding is Gemini's own feature. A caller asking for it
     * wants answers checked against the live web, and a model that cannot do
     * that returns something fluent and unchecked, which is the failure mode
     * grounding exists to prevent.
     */
    private function shouldUseXai(?string $imageBase64, bool $enableGoogleSearch): bool
    {
        if (config('ai.text_provider') !== 'xai') {
            return false;
        }

        if ($imageBase64 !== null || $enableGoogleSearch) {
            return false;
        }

        return app(XaiService::class)->isConfigured();
    }

    /**
     * Apply model limits without changing another model's caller settings.
     * Rebuilt on fallback, since streaming and unary ceilings can differ.
     */
    private function generationConfigForModel(string $model, array $config, bool $streaming): array
    {
        $profile = (config('ai.generation_profiles') ?? [])[$model] ?? null;

        if (! $profile) {
            return $config;
        }

        foreach ($profile['unsupported_parameters'] as $parameter) {
            unset($config[$parameter]);
        }

        $maximum = $profile[$streaming ? 'stream_max_output_tokens' : 'non_stream_max_output_tokens'];
        $config['maxOutputTokens'] = min($maximum, max($profile['min_output_tokens'], (int) ($config['maxOutputTokens'] ?? $profile['min_output_tokens'])));
        $thinking = $config['thinkingConfig'] ?? [];
        unset($thinking['thinkingBudget']);
        $thinking['thinkingLevel'] ??= $profile['default_thinking_level'];
        $config['thinkingConfig'] = $thinking;

        return $config;
    }

    private function attemptGenerate(
        string $model,
        string $prompt,
        array $config,
        ?string $systemInstruction,
        bool $enableThinking,
        bool $enableGoogleSearch,
        int $maxRetries,
        ?string $imageBase64,
        string $imageMimeType,
        array $context,
        int $startTime
    ): ?array {
        $attempt = 0;
        // A provider error can echo a visitor's figures. Keep only operational information for private requests.
        $private = ! empty($context['private_input']);

        // Apply task-type preset for temperature/topP, unless caller explicitly set them.
        // Use array access — task types could theoretically contain dots.
        $taskType = $context['task_type'] ?? null;
        $taskPreset = $taskType ? ((config('ai.task_config') ?? [])[$taskType] ?? []) : [];
        $defaultConfig = array_merge(
            ['temperature' => 1, 'topP' => 0.95, 'topK' => 40, 'maxOutputTokens' => 8192],
            $taskPreset,
            $config  // caller values always win
        );

        while ($attempt < $maxRetries) {
            try {
                $parts = [['text' => $prompt]];

                if ($imageBase64) {
                    $cleanBase64 = preg_replace('#^data:image/\w+;base64,#i', '', $imageBase64);
                    $parts[] = [
                        'inlineData' => [
                            'mimeType' => $imageMimeType,
                            'data' => $cleanBase64,
                        ],
                    ];
                }

                $payload = [
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => $defaultConfig,
                ];

                if ($enableThinking) {
                    $payload['generationConfig']['thinkingConfig'] = ['thinkingLevel' => 'HIGH'];
                }

                $payload['generationConfig'] = $this->generationConfigForModel($model, $payload['generationConfig'], streaming: true);

                if ($systemInstruction) {
                    $payload['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
                }

                if ($enableGoogleSearch) {
                    $payload['tools'] = [['googleSearch' => (object) []]];
                }

                $timeout = TextRequestTimeout::seconds($context, 300);
                if ($timeout === null) {
                    return null;
                }
                $headers = $this->authHeaders(isset($context['text_timeout_seconds']) || isset($context['text_deadline']) ? $timeout : null);
                // A Vertex token refresh can itself consume part of the shared budget.
                $timeout = TextRequestTimeout::seconds($context, 300);
                if ($timeout === null) {
                    return null;
                }
                $response = Http::withHeaders($headers)
                    ->timeout($timeout)
                    ->post("{$this->vertexBaseUrl}{$model}:streamGenerateContent", $payload);

                if ($response->successful()) {
                    $responseData = $response->json();

                    if (is_array($responseData)) {
                        $textContent = null;
                        $usageMetadata = [];
                        $finishReason = null;
                        $webSources = [];

                        foreach ($responseData as $chunk) {
                            if ($context['require_search_grounding'] ?? false) {
                                // Metadata may arrive separately from the text. Keep only the count.
                                foreach ($chunk['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [] as $grounding) {
                                    $uri = $grounding['web']['uri'] ?? null;
                                    if (is_string($uri) && preg_match('~^https?://~i', $uri) && parse_url($uri, PHP_URL_HOST)) {
                                        $webSources[$uri] = true;
                                    }
                                }
                            }
                            $chunkParts = $chunk['candidates'][0]['content']['parts'] ?? [];
                            foreach ($chunkParts as $part) {
                                if (isset($part['text']) && ! isset($part['thought'])) {
                                    $textContent = ($textContent ?? '').$part['text'];
                                }
                            }
                            // usageMetadata appears in the final chunk
                            if (! empty($chunk['usageMetadata'])) {
                                $usageMetadata = $chunk['usageMetadata'];
                            }
                            $finishReason = $chunk['candidates'][0]['finishReason'] ?? $finishReason;
                        }

                        // Thinking-only and truncated responses still incur a
                        // charge. Record them before deciding whether usable.
                        if ($textContent !== null || $usageMetadata !== []) {
                            $durationMs = (int) ((hrtime(true) - $startTime) / 1e6);
                            $this->recordCost($model, 'generateContent', $usageMetadata, $durationMs, $context);
                        }

                        if ($finishReason === 'MAX_TOKENS') {
                            $this->lastFailure = 'response truncated at maxOutputTokens';
                            Log::warning('GeminiService: response truncated at maxOutputTokens', ['model' => $model, 'context' => $context]);

                            return null;
                        }

                        if ($textContent) {
                            return ($context['require_search_grounding'] ?? false)
                                ? ['text' => $textContent, 'web_source_count' => count($webSources)]
                                : ['text' => $textContent];
                        }
                    }

                    Log::error('GeminiService: No text content found in response', [
                        'model' => $model,
                        'response' => $private ? null : $responseData,
                    ]);

                    return null;
                }

                $statusCode = $response->status();

                if ($statusCode === 401) {
                    $this->flushTokenCache();
                }

                // 429 = quota exhausted — retrying the same model won't help; fall through
                // immediately so generateContent() can try the next model in the fallback chain.
                if ($statusCode === 429) {
                    Log::warning("GeminiService: Rate limit (429) on model {$model}. Falling back immediately.", [
                        'model' => $model,
                    ]);

                    return null;
                }

                $errorBody = $private
                    ? (BillingAlert::detect($response->body(), $statusCode) ?? 'Private response omitted')
                    : $response->body();
                if ($this->isRetryableError($statusCode)) {
                    $attempt++;
                    if ($attempt < $maxRetries) {
                        $delayMs = $this->calculateBackoffDelay($attempt);
                        Log::warning("GeminiService: Retryable error ({$statusCode}) on attempt {$attempt}/{$maxRetries}. Retrying in {$delayMs}ms...", [
                            'model' => $model,
                            'response' => $errorBody,
                        ]);
                        usleep($delayMs * 1000);

                        continue;
                    }
                }

                Log::error("GeminiService: Failed to generate content from model {$model} (Status: {$statusCode}): ".$errorBody, [
                    'model' => $model,
                    'attempt' => $attempt + 1,
                    'max_retries' => $maxRetries,
                ]);

                // Kept for the report in generateContent(): without it the
                // dashboard entry would say "generation failed" and not why,
                // which is the difference between "enable billing" and a day of
                // guessing.
                $this->lastFailure = "HTTP {$statusCode} from {$model}: ".mb_substr((string) $errorBody, 0, 500);

                // Money, not a bad request: email the operator now rather than
                // wait for someone to notice the product has stopped.
                BillingAlert::check('Gemini', $errorBody, $statusCode);

                return null;

            } catch (\Throwable $e) {
                if ($private) {
                    $this->lastFailure = get_class($e).' from '.$model;
                    report(new \RuntimeException('Private text generation failed. '.$this->lastFailure));

                    return null;
                }
                report($e);
                $attempt++;

                /*
                 * Some failures never come good, and sleeping on them costs the
                 * whole request.
                 *
                 * A credential that will not exchange for a token fails
                 * identically every time — the token is cached for 3000s, so a
                 * retry re-reads the same bad credential. This loop backed off
                 * three times anyway, which is 30 seconds of a synchronous
                 * request spent proving the same thing, and it is how signup
                 * returns a 500 rather than a failed scan. During the
                 * BILLING_DISABLED outage every AI call in the product paid
                 * that cost before giving up.
                 */
                if (self::isTerminalFailure($e)) {
                    Log::warning('GeminiService: not retrying a failure that cannot succeed: '.$e->getMessage(), [
                        'model' => $model,
                        'exception' => get_class($e),
                    ]);
                    $attempt = $maxRetries;
                }

                if ($attempt < $maxRetries) {
                    $delayMs = $this->calculateBackoffDelay($attempt);
                    Log::warning("GeminiService: Exception on attempt {$attempt}/{$maxRetries}: ".$e->getMessage().". Retrying in {$delayMs}ms...", [
                        'model' => $model,
                        'exception' => get_class($e),
                    ]);
                    usleep($delayMs * 1000);

                    continue;
                }
                $this->lastFailure = get_class($e).' from '.$model.': '.mb_substr($e->getMessage(), 0, 500);

                Log::error("GeminiService: Exception during content generation from model {$model} (Max retries reached): ".$e->getMessage(), [
                    'model' => $model,
                    'attempt' => $attempt,
                    'max_retries' => $maxRetries,
                    'exception' => $e,
                ]);

                return null;
            }
        }

        return null;
    }

    /**
     * Resolve a model key ('default', 'pro', 'lite') or a task type to the
     * configured model string. Pass context['task_type'] to also apply the
     * right temperature preset automatically.
     *
     * Usage in agents:
     *   $model = $this->gemini->resolveModel('strategy');
     *   $this->gemini->generateContent($model, $prompt, [], null, false, false, null, null, 'image/jpeg',
     *       ['task_type' => 'strategy', 'customer_id' => $customer->id]);
     */
    public function resolveModel(string $taskTypeOrKey): string
    {
        // Direct model key ('default', 'pro', 'lite', 'image', 'video', 'embedding')
        $fromModels = config("ai.models.{$taskTypeOrKey}");
        if ($fromModels) {
            return $fromModels;
        }

        // Task type → model tier → model string (task types don't contain dots, safe to use dot-notation)
        $tier = config("ai.task_models.{$taskTypeOrKey}");
        if ($tier) {
            return config("ai.models.{$tier}", config('ai.models.default'));
        }

        // Assume it's already a raw model string
        return $taskTypeOrKey;
    }

    /**
     * Agentic function-calling loop using Vertex AI generateContent (non-streaming).
     *
     * The model receives a set of tool declarations and may call them zero or more times
     * before returning a final text response. The caller provides a $toolHandler callback
     * that executes the tool and returns a string result.
     *
     * @param  array  $tools  Array of functionDeclaration objects
     * @param  callable  $toolHandler  fn(string $name, array $args): string
     * @param  array  $config  generationConfig overrides
     * @param  array  $context  Cost-tracking context (campaign_id, customer_id, …)
     * @param  int  $maxToolCalls  Safety cap on tool call iterations
     */
    public function generateWithFunctionCalling(
        string $model,
        string $systemInstruction,
        string $prompt,
        array $tools,
        callable $toolHandler,
        array $config = [],
        array $context = [],
        int $maxToolCalls = 15
    ): ?array {
        $generationConfig = array_merge([
            'temperature' => 1,
            'topP' => 0.95,
            'topK' => 40,
            'maxOutputTokens' => 65535,
        ], $config);

        $contents = [
            ['role' => 'user', 'parts' => [['text' => $prompt]]],
        ];

        $payload = [
            'contents' => $contents,
            'tools' => [['functionDeclarations' => $tools]],
            'toolConfig' => ['functionCallingConfig' => ['mode' => 'AUTO']],
            'generationConfig' => $generationConfig,
        ];

        if ($systemInstruction) {
            $payload['systemInstruction'] = ['parts' => [['text' => $systemInstruction]]];
        }

        $toolCallCount = 0;
        $originalModel = $model;

        // Resolve fallback chain once so we can switch mid-loop on 429
        $fallback = (config('ai.fallback_chain') ?? [])[$model] ?? null;

        while (true) {
            $payload['generationConfig'] = $this->generationConfigForModel($model, $generationConfig, streaming: false);
            $requestStartTime = hrtime(true);
            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->post("{$this->vertexBaseUrl}{$model}:generateContent", $payload);

            if ($response->failed()) {
                $statusCode = $response->status();

                if ($statusCode === 401) {
                    $this->flushTokenCache();
                }

                if ($statusCode === 429 && $fallback) {
                    Log::warning("GeminiService: 429 on {$model} in function-calling loop; switching to {$fallback}");
                    $model = $fallback;
                    $fallback = null; // only fall back once

                    continue;
                }

                Log::error("GeminiService: generateWithFunctionCalling failed ({$statusCode}): ".$response->body(), [
                    'model' => $model,
                ]);

                return null;
            }

            $data = $response->json();
            $parts = $data['candidates'][0]['content']['parts'] ?? [];

            // Bill each successful request at the model that served it. A
            // later fallback or failed tool must not erase earlier paid work
            // or charge Argon's reasoning at the fallback model's rate.
            $costContext = $model === $originalModel ? $context : array_merge($context, ['fallback_from' => $originalModel]);
            $this->recordCost($model, 'generateContent', $data['usageMetadata'] ?? [], (int) ((hrtime(true) - $requestStartTime) / 1e6), $costContext);

            // Separate function calls from text parts. Preserve the FULL function-call
            // part (including thoughtSignature) — Gemini 3 thinking models reject the
            // follow-up turn with a 400 ("missing thought_signature") if the signature
            // from the model's function-call part is not echoed back verbatim.
            $functionCalls = [];
            $functionCallParts = [];
            $textContent = null;

            foreach ($parts as $part) {
                if (isset($part['functionCall'])) {
                    $functionCalls[] = $part['functionCall'];

                    // A tool called with no arguments comes back as "args": {},
                    // which json_decode turns into an empty PHP array — and
                    // json_encode turns THAT back into [], a list. The proto
                    // field is a Struct, so echoing it produces
                    // "Unknown name \"args\" ... cannot start list" and the
                    // whole loop 400s. Every parameterless tool hit this, which
                    // is why it went unnoticed: GenerateStrategy's tools all
                    // take arguments.
                    $echoedCall = $part['functionCall'];

                    if (($echoedCall['args'] ?? null) === []) {
                        $echoedCall['args'] = new \stdClass;
                    }

                    $functionCallParts[] = array_filter([
                        'functionCall' => $echoedCall,
                        'thoughtSignature' => $part['thoughtSignature'] ?? null,
                    ], fn ($v) => $v !== null);
                } elseif (isset($part['text'])) {
                    $textContent = ($textContent ?? '').$part['text'];
                }
            }

            if (! empty($functionCalls)) {
                $toolCallCount += count($functionCalls);

                if ($toolCallCount > $maxToolCalls) {
                    Log::warning("GeminiService: Exceeded max tool calls ({$maxToolCalls}); aborting function-calling loop", [
                        'model' => $model,
                    ]);

                    return null;
                }

                // Append the model's turn, preserving each part's thoughtSignature.
                $contents[] = [
                    'role' => 'model',
                    'parts' => $functionCallParts,
                ];

                // Execute each tool and collect responses
                $responseParts = [];
                foreach ($functionCalls as $fc) {
                    $fnName = $fc['name'];
                    $fnArgs = $fc['args'] ?? [];
                    Log::info("GeminiService: Tool call #{$toolCallCount}: {$fnName}", ['args' => $fnArgs]);
                    $result = $toolHandler($fnName, $fnArgs);
                    $responseParts[] = [
                        'functionResponse' => [
                            ...array_filter(['id' => $fc['id'] ?? null], fn ($value) => $value !== null),
                            'name' => $fnName,
                            // Same list-vs-object trap on the way back: an empty
                            // result would encode as [] and be rejected.
                            'response' => ['content' => $result === [] ? new \stdClass : $result],
                        ],
                    ];
                }

                $contents[] = ['role' => 'user', 'parts' => $responseParts];
                $payload['contents'] = $contents;

                continue;
            }

            // Model returned a final text response
            if ($textContent) {
                Log::info("GeminiService: Function-calling loop done. Tool calls: {$toolCallCount}, model: {$model}");

                // A response cut off at the token ceiling looks exactly like a
                // complete one to every caller — it is a string, it reads as
                // prose, and it ends mid-sentence. On thinking models the budget
                // is shared with reasoning, so a limit that used to be ample
                // silently starts truncating. Say so rather than hand back a
                // half-written sentence as though it were the answer.
                $finishReason = $data['candidates'][0]['finishReason'] ?? null;

                if ($finishReason === 'MAX_TOKENS') {
                    Log::warning('GeminiService: response truncated at maxOutputTokens', [
                        'model' => $model,
                        'context' => $context,
                        'characters_returned' => strlen($textContent),
                    ]);
                }

                return ['text' => $textContent, 'truncated' => $finishReason === 'MAX_TOKENS'];
            }

            Log::error('GeminiService: No text or function call in generateContent response', [
                'model' => $model,
                'response' => $data,
            ]);

            return null;
        }
    }

    /**
     * Generate content with system instruction, thinking, and Google Search.
     */
    public function generateWithThinkingAndSearch(
        string $model,
        string $systemInstruction,
        string $prompt,
        array $config = [],
        array $context = []
    ): ?array {
        return $this->generateContent(
            $model,
            $prompt,
            $config,
            $systemInstruction,
            true,
            true,
            null,
            null,
            'image/jpeg',
            $context
        );
    }

    // ─── Embeddings ──────────────────────────────────────────────────────────

    /**
     * Generates embeddings for a given text using the configured model's provider.
     *
     * `$usedModel` reports which model actually produced the vector, which is
     * not always `$model`: a 429 on the primary falls back to a different model
     * on a separate quota pool. Those two models embed into different spaces,
     * so cosine distance between their vectors is noise — a caller persisting
     * the result has to record which space it is in. Callers that do not care
     * can keep ignoring the parameter.
     */
    public function embedContent(string $model, #[\SensitiveParameter] string $text, array $context = [], ?string &$usedModel = null): ?array
    {
        $usedModel = null;
        $cloudflare = str_starts_with($model, '@cf/');
        // Throttle every embedding call across all workers, at the rate the
        // account is entitled to (config('ai.embedding_rpm'), default 4 — a
        // margin under the preview model's 5 RPM regional quota). Spin-wait in
        // 500 ms increments until a slot is free. Shared via cache (Redis in
        // production).
        $throttleKey = $cloudflare ? 'cloudflare_embedding_rpm' : 'gemini_embedding_rpm';
        $perMinute = max(1, (int) config('ai.embedding_rpm', 4));
        $waited = 0;
        $maxWait = max(0, min(120_000, (int) ($context['embedding_wait_ms'] ?? 120_000)));
        while (! RateLimiter::attempt($throttleKey, $perMinute, fn () => null, 60)) {
            if ($waited >= $maxWait) {
                Log::info('Embedding capacity busy; caller can retry or use text search', ['model' => $model]);

                return null;
            }
            usleep(500_000);
            $waited += 500;
        }

        $startTime = hrtime(true);
        $timeout = max(1, min(300, (int) ($context['embedding_timeout_seconds'] ?? 300)));

        if ($cloudflare) {
            $vector = $this->embedViaCloudflare($model, $text, $context, $timeout, $startTime);
            $usedModel = $vector !== null ? $model : null;

            return $vector;
        }

        // Which endpoint a model needs is a property of the model, so it lives
        // in config alongside the model names rather than as a literal here.
        $isGeminiEmbedding2 = $this->usesRegionalEmbeddingEndpoint($model);

        try {
            if ($isGeminiEmbedding2) {
                $url = "{$this->embeddingBaseUrl}{$model}:embedContent";
                $payload = ['content' => ['parts' => [['text' => $text]]]];
            } else {
                $url = "{$this->vertexBaseUrl}{$model}:predict";
                $payload = ['instances' => [['content' => $text]]];
            }

            $headers = $this->authHeaders($timeout);
            $remaining = $timeout - (hrtime(true) - $startTime) / 1e9;
            if ($remaining <= 0) {
                return null;
            }
            $response = Http::withHeaders($headers)
                ->connectTimeout(min(2, $remaining))->timeout($remaining)
                ->post($url, $payload);

            if ($response->failed()) {
                $statusCode = $response->status();

                // 429 on the primary embedding model — fall back to gemini-embedding-001
                // which uses a separate quota pool and a different endpoint (predict on global).
                $fallbackModel = config('ai.models.embedding_fallback');

                if ($statusCode === 429 && $isGeminiEmbedding2 && $fallbackModel && $fallbackModel !== $model) {
                    Log::warning("GeminiService: 429 on {$model}, falling back to {$fallbackModel}");
                    $fbUrl = "{$this->vertexBaseUrl}{$fallbackModel}:predict";
                    $fbPayload = ['instances' => [['content' => $text]]];
                    $remaining = $timeout - (hrtime(true) - $startTime) / 1e9;
                    if ($remaining <= 0) {
                        return null;
                    }
                    $fbResponse = Http::withHeaders($headers)->connectTimeout(min(2, $remaining))->timeout($remaining)->post($fbUrl, $fbPayload);
                    if ($fbResponse->successful()) {
                        $durationMs = (int) ((hrtime(true) - $startTime) / 1e6);
                        $approxTokens = (int) (strlen($text) / 4);
                        $this->recordCost($fallbackModel, 'embedContent', ['promptTokenCount' => $approxTokens], $durationMs, array_merge($context, ['fallback_from' => $model]));
                        $usedModel = $fallbackModel;

                        return $fbResponse->json()['predictions'][0]['embeddings']['values'] ?? null;
                    }
                    Log::error('GeminiService: Fallback embedding failed', [
                        'model' => $fallbackModel, 'status' => $fbResponse->status(),
                    ]);

                    return null;
                }

                Log::error('GeminiService: Embedding failed', ['model' => $model, 'status' => $statusCode]);

                return null;
            }

            $durationMs = (int) ((hrtime(true) - $startTime) / 1e6);
            $approxTokens = (int) (strlen($text) / 4);
            $this->recordCost($model, 'embedContent', ['promptTokenCount' => $approxTokens], $durationMs, $context);
            $usedModel = $model;

            if ($isGeminiEmbedding2) {
                // embedContent response: embedding.values
                return $response->json()['embedding']['values'] ?? null;
            }

            // predict response: predictions[0].embeddings.values
            return $response->json()['predictions'][0]['embeddings']['values'] ?? null;
        } catch (\Throwable $e) {
            // Embedding provider errors can echo private document text.
            report(new \RuntimeException("GeminiService: Embedding failed for {$model} (".$e::class.').'));
            Log::error('GeminiService: Embedding request failed', ['model' => $model, 'exception' => $e::class]);

            return null;
        }
    }

    private function embedViaCloudflare(string $model, string $text, array $context, int $timeout, int $startTime): ?array
    {
        $account = config('services.cloudflare.account_id');
        $token = config('services.cloudflare.workers_ai_token');
        $dimensions = config('ai.cloudflare_embedding_dimensions')[$model] ?? null;

        if (! $account || ! $token || ! $dimensions) {
            Log::warning('Cloudflare embedding credentials or model dimensions are missing', ['model' => $model]);

            return null;
        }

        $input = ($context['embedding_query'] ?? false) ? 'queries' : 'text';

        try {
            $response = Http::withToken($token)->acceptJson()
                ->connectTimeout(min(2, $timeout))->timeout($timeout)
                ->post("https://api.cloudflare.com/client/v4/accounts/{$account}/ai/run/{$model}", [$input => [$text]]);
        } catch (\Illuminate\Http\Client\ConnectionException) {
            Log::warning('Cloudflare embedding request could not connect or timed out', ['model' => $model]);

            return null;
        }

        $vector = $response->json('result.data.0');
        if (! $response->successful() || $response->json('success') !== true
            || ! is_array($vector) || ! array_is_list($vector) || count($vector) !== $dimensions
            || ! array_all($vector, fn ($value) => (is_int($value) || is_float($value)) && is_finite($value))) {
            Log::warning('Cloudflare embedding request failed or returned an invalid vector', [
                'model' => $model, 'status' => $response->status(),
            ]);

            return null;
        }

        $this->recordCost($model, 'embedContent', ['promptTokenCount' => (int) ceil(strlen($text) / 4)],
            (int) ((hrtime(true) - $startTime) / 1e6), $context + ['service' => 'Cloudflare']);

        return $vector;
    }

    /**
     * Does this embedding model live on the regional :embedContent endpoint?
     *
     * Matched as a name prefix against config('ai.regional_embedding_models'),
     * so adding a model that needs the regional host is a config line rather
     * than an edit to this method.
     */
    private function usesRegionalEmbeddingEndpoint(string $model): bool
    {
        foreach ((array) config('ai.regional_embedding_models', []) as $prefix) {
            if (str_starts_with($model, $prefix)) {
                return true;
            }
        }

        return false;
    }

    // ─── Image generation ────────────────────────────────────────────────────

    /**
     * Generates an image based on a prompt using a specified Gemini image generation model.
     */
    public function generateImage(string $prompt, ?string $model = null, string $imageSize = '1K', array $context = [], string $aspectRatio = '1:1'): ?array
    {
        // config('ai.models.image') is the source of truth (env-overridable);
        // most callers pass nothing, and the old hardcoded default meant the
        // config was silently ignored on the main generation path.
        $model ??= config('ai.models.image');
        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $prompt]],
                ],
            ],
            'generationConfig' => [
                'responseModalities' => ['IMAGE', 'TEXT'],
                // aspect_ratio must be explicit: 2.5 defaulted to square, but
                // gemini-3.1-flash-image returns 1408x768 without it. It is a
                // parameter rather than a constant because the alternative —
                // generating one square and centre-cropping it to landscape —
                // discards 23.8% of the height off each edge.
                'imageConfig' => ['image_size' => $imageSize, 'aspect_ratio' => $aspectRatio],
            ],
        ];

        $result = $this->sendImageRequest($model, $payload, $context);

        return $result ? $result[0] : null;
    }

    /**
     * Refines an existing image based on a new prompt and context images.
     */
    public function refineImage(string $prompt, array $contextImages, ?string $model = null, string $imageSize = '1K', array $context = [], string $aspectRatio = '1:1'): ?array
    {
        $model ??= config('ai.models.image');
        $parts = [['text' => $prompt]];
        foreach ($contextImages as $image) {
            if (isset($image['mime_type']) && isset($image['data'])) {
                $parts[] = ['inline_data' => $this->shrinkContextImage($image)];
            }
        }

        $payload = [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'responseModalities' => ['IMAGE', 'TEXT'],
                'imageConfig' => ['image_size' => $imageSize, 'aspect_ratio' => $aspectRatio],
                'candidateCount' => 1,
            ],
        ];

        $result = $this->sendImageRequest($model, $payload, $context);

        return $result ? $result[0] : null;
    }

    /**
     * Downscale a reference image before inlining it in a request.
     *
     * A full-resolution generated PNG is ~1.7MB, and multi-megabyte inline
     * payloads trip Google's anti-abuse layer (an HTML 417 "Sorry" page, not
     * an API error). The model only needs the reference for style and
     * content, so 768px JPEG is plenty — a 70KB context image refines
     * identically to the original.
     */
    private function shrinkContextImage(array $image): array
    {
        $raw = base64_decode($image['data'] ?? '', true);

        // Under the threshold, or not decodable as an image: send as-is.
        if ($raw === false || strlen($raw) < 300_000 || ! function_exists('imagecreatefromstring')) {
            return ['mime_type' => $image['mime_type'], 'data' => $image['data']];
        }

        $source = @imagecreatefromstring($raw);
        if ($source === false) {
            return ['mime_type' => $image['mime_type'], 'data' => $image['data']];
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = 768 / max($width, $height);
        $resized = $scale < 1
            ? imagescale($source, (int) round($width * $scale), (int) round($height * $scale))
            : $source;

        ob_start();
        imagejpeg($resized, null, 85);
        $jpeg = ob_get_clean();

        return ['mime_type' => 'image/jpeg', 'data' => base64_encode($jpeg)];
    }

    private function sendImageRequest(string $model, array $payload, array $context = []): ?array
    {
        $startTime = hrtime(true);
        $private = ! empty($context['private_input']);
        $timeout = isset($context['image_timeout_seconds']) ? max(1, (int) $context['image_timeout_seconds']) : null;

        try {
            $headers = $this->authHeaders($timeout === null ? null : min(5, $timeout));
            $pacer = app(GeminiImagePacer::class);
            if (! $pacer->awaitTurn($model, $context['image_max_wait_seconds'] ?? null)) {
                Log::warning('GeminiService: image request deferred by shared rate limit', ['model' => $model]);

                return null;
            }

            $response = Http::withHeaders($headers)
                ->timeout($timeout ?? 600)
                ->post("{$this->vertexBaseUrl}{$model}:streamGenerateContent", $payload);

            if ($response->failed()) {
                if ($response->status() === 429) {
                    $pacer->coolDown($model, $response);
                }

                // Provider errors may echo prompts and inline customer images.
                if ($private) {
                    Log::error('GeminiService: private image request failed', ['model' => $model, 'status_code' => $response->status()]);

                    return null;
                }

                $errorBody = $response->json();
                $errorCode = $errorBody[0]['error']['code'] ?? $response->status();
                $errorMessage = $errorBody[0]['error']['message'] ?? $response->body();
                $errorStatus = $errorBody[0]['error']['status'] ?? 'UNKNOWN';

                Log::error("GeminiService: Failed to generate image from model {$model}", [
                    'status_code' => $response->status(),
                    'error_code' => $errorCode,
                    'error_status' => $errorStatus,
                    'error_message' => $errorMessage,
                ]);

                return null;
            }

            $responseData = $response->json();
            $images = [];
            $usageMetadata = [];

            if (is_array($responseData)) {
                foreach ($responseData as $chunk) {
                    foreach ($chunk['candidates'][0]['content']['parts'] ?? [] as $part) {
                        $inlineData = $part['inlineData'] ?? [];
                        if (! ($part['thought'] ?? false) && isset($inlineData['data'], $inlineData['mimeType'])) {
                            $images[] = [
                                'data' => $inlineData['data'],
                                'mimeType' => $inlineData['mimeType'],
                            ];
                        }
                    }
                    if (! empty($chunk['usageMetadata'])) {
                        $usageMetadata = $chunk['usageMetadata'];
                    }
                }
            }

            if (empty($images)) {
                Log::warning('GeminiService: No inlineData found in image generation response.', $private ? ['model' => $model] : ['response' => $responseData]);

                return null;
            }

            $durationMs = (int) ((hrtime(true) - $startTime) / 1e6);
            $this->recordCost($model, 'generateImage', $usageMetadata, $durationMs, $context);

            return $images;

        } catch (\Throwable $e) {
            if ($private) {
                report(new \RuntimeException('Private image generation failed. '.get_class($e).' from '.$model));

                return null;
            }
            report($e);
            Log::error("GeminiService: Exception during image generation from model {$model}: ".$e->getMessage(), ['exception' => $e]);

            return null;
        }
    }

    // ─── Video generation (Vertex AI) ────────────────────────────────────────

    /**
     * Starts a long-running Veo video generation operation via Vertex AI.
     *
     * @return string|null The Vertex AI operation name, or null on failure.
     */
    public function startVideoGeneration(string $prompt, ?string $model = null, array $parameters = [], array $context = []): ?string
    {
        $model ??= config('ai.models.video');

        try {
            $requestBody = [
                'instances' => [['prompt' => $prompt]],
                'parameters' => array_merge([
                    'aspectRatio' => '16:9',
                    'sampleCount' => 1,
                    // Veo 3.1 text_to_video only supports [4,6,8]s. (PMax wants >=10s, which
                    // this model can't produce — that gap is handled by not auto-generating
                    // PMax videos; see RunSelfHealingChecks::ensurePMaxVideo.)
                    'durationSeconds' => 8,
                    'personGeneration' => 'ALLOW_ALL',
                ], $parameters),
            ];

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->post("{$this->videoBaseUrl}{$model}:predictLongRunning", $requestBody);

            if ($response->failed()) {
                Log::error("GeminiService: Failed to start video generation from model {$model}", [
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'model' => $model,
                ]);

                return null;
            }

            $json = $response->json();
            Log::info('GeminiService: Veo response keys: '.implode(', ', array_keys($json ?? [])));

            // Video is billed per second, not per token — the token-based cost
            // calc recorded every Veo generation as $0.
            $seconds = (int) ($requestBody['parameters']['durationSeconds'] ?? 8);
            $perSecond = (float) config("ai.video_cost_per_second.{$model}", config('ai.video_cost_per_second.default', 0));
            $this->recordCost($model, 'startVideoGeneration', [], 0, array_merge($context, [
                'duration_seconds' => $seconds,
                'cost_override' => round($seconds * $perSecond, 6),
            ]));

            return $json['name'] ?? null;
        } catch (\Throwable $e) {
            report($e);
            Log::error("GeminiService: Exception during video generation start from model {$model}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Checks the status of a Vertex AI long-running operation.
     *
     * @param  string  $operationName  Full Vertex AI operation name
     *                                 (e.g. projects/{p}/locations/{l}/operations/{id})
     * @return array|null The operation response if done, or null if still running or on failure.
     */
    public function checkVideoGenerationStatus(string $operationName): ?array
    {
        try {
            // Veo runs as a Vertex predictLongRunning operation. Its status is NOT
            // retrievable via GET /v1/{operationName} (that returns a 404) — it must
            // be fetched via POST {model}:fetchPredictOperation with the operation
            // name in the body. The model resource is the operation name up to
            // "/operations/".
            $modelResource = strstr($operationName, '/operations/', true) ?: $operationName;
            $url = "https://aiplatform.googleapis.com/v1/{$modelResource}:fetchPredictOperation";

            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->post($url, ['operationName' => $operationName]);

            if ($response->failed()) {
                Log::error("GeminiService: Failed to check operation status for {$operationName}: ".$response->body());

                return null;
            }

            $responseData = $response->json();

            if (isset($responseData['done']) && $responseData['done'] === true) {
                return $responseData;
            }

            return null;
        } catch (\Throwable $e) {
            report($e);
            Log::error("GeminiService: Exception during operation status check for {$operationName}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    /**
     * Synthesize speech with a Gemini TTS model.
     *
     * Returns raw PCM audio (s16le, 24kHz, mono) or null. Used to replace a
     * chained video's audio with one consistent narrator: Veo regenerates
     * the voice on every extension call, while a named TTS voice is
     * deterministic across calls.
     */
    public function synthesizeSpeech(string $text, ?string $voice = null, array $context = []): ?string
    {
        $model = config('ai.models.tts');
        $voice ??= config('ai.tts_voice', 'Charon');
        $style = 'Warm, confident, energetic delivery from a professional advertising narrator.';

        $payload = [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => "Read this advertising voiceover with warm, confident, energetic delivery — a professional ad narrator. Speak only the script, nothing else:\n\n".$text]],
            ]],
            'generationConfig' => [
                'responseModalities' => ['AUDIO'],
                'speechConfig' => [
                    'voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]],
                ],
            ],
        ];

        if (in_array($model, config('ai.tts_models_with_speech_metadata', []), true)) {
            $payload['contents'][0]['parts'] = [['text' => $text, 'speechMetadata' => ['style' => $style]]];
            $payload['generationConfig']['speechConfig']['voiceConfig'] = ['voice' => $voice];
            $payload['generationConfig']['responseFormat'] = [['audio' => ['mimeType' => 'AUDIO_L16']]];
        }

        $startTime = hrtime(true);

        try {
            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->post("{$this->vertexBaseUrl}{$model}:generateContent", $payload);

            if ($response->failed()) {
                Log::error("GeminiService: TTS synthesis failed on {$model}", [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 400),
                ]);

                return null;
            }

            $json = $response->json();
            $audio = $json['candidates'][0]['content']['parts'][0]['inlineData']['data'] ?? null;

            $this->recordCost(
                $model,
                'synthesizeSpeech',
                $json['usageMetadata'] ?? [],
                (int) ((hrtime(true) - $startTime) / 1_000_000),
                $context
            );

            return $audio ? base64_decode($audio) : null;
        } catch (\Throwable $e) {
            Log::error('GeminiService: TTS synthesis exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Downloads video data from a given URI.
     */
    public function downloadVideo(string $uri): ?string
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->get($uri);

            if ($response->failed()) {
                Log::error("GeminiService: Failed to download video from {$uri}: ".$response->body());

                return null;
            }

            return $response->body();
        } catch (\Throwable $e) {
            report($e);
            Log::error("GeminiService: Exception during video download from {$uri}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return null;
        }
    }

    // ─── Video Files API (Gemini endpoint — no Vertex AI equivalent yet) ─────

    /**
     * Upload a video file to the Gemini Files API and return a fresh persistent URI.
     *
     * NOTE: The Files API has no Vertex AI equivalent. A future migration should
     * replace this with a Cloud Storage upload and pass gs:// URIs to Veo instead.
     */
    public function uploadVideoToFilesApi(string $videoData, string $mimeType = 'video/mp4', string $displayName = 'source_video.mp4'): ?string
    {
        try {
            $numBytes = strlen($videoData);

            $initResponse = Http::withHeaders(array_merge($this->authHeaders(), [
                'X-Goog-Upload-Protocol' => 'resumable',
                'X-Goog-Upload-Command' => 'start',
                'X-Goog-Upload-Header-Content-Length' => $numBytes,
                'X-Goog-Upload-Header-Content-Type' => $mimeType,
            ]))->post('https://generativelanguage.googleapis.com/upload/v1beta/files', [
                'file' => ['display_name' => $displayName],
            ]);

            if ($initResponse->failed()) {
                Log::error('GeminiService: Failed to initiate Files API upload: '.$initResponse->body());

                return null;
            }

            $uploadUrl = $initResponse->header('X-Goog-Upload-URL');
            if (! $uploadUrl) {
                Log::error('GeminiService: No upload URL returned from Files API initiation');

                return null;
            }

            $uploadResponse = Http::withHeaders([
                'Content-Length' => $numBytes,
                'X-Goog-Upload-Offset' => 0,
                'X-Goog-Upload-Command' => 'upload, finalize',
            ])->withBody($videoData, $mimeType)->put($uploadUrl);

            if ($uploadResponse->failed()) {
                Log::error('GeminiService: Failed to upload video bytes to Files API: '.$uploadResponse->body());

                return null;
            }

            $fileUri = $uploadResponse->json()['file']['uri'] ?? null;
            Log::info('GeminiService: Video uploaded to Files API', ['uri' => $fileUri]);

            return $fileUri;
        } catch (\Throwable $e) {
            report($e);
            Log::error('GeminiService: Exception during Files API upload: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Extend a Veo-generated video by up to 7 seconds.
     */
    public function extendVideo(string $videoUri, string $prompt, array $parameters = [], array $context = []): ?string
    {
        $videoModel = config('ai.models.video');
        $requestBody = [
            'instances' => [
                [
                    'prompt' => $prompt,
                    'video' => ['uri' => $videoUri],
                ],
            ],
            'parameters' => array_merge([
                'aspectRatio' => '16:9',
                'sampleCount' => 1,
                'durationSeconds' => 8,
                'personGeneration' => 'ALLOW_ALL',
                'resolution' => '720p',
            ], $parameters),
        ];

        Log::info("GeminiService: Extending video with URI: {$videoUri}");

        $attempt = 0;
        $maxRetries = 3;

        while ($attempt < $maxRetries) {
            try {
                $response = Http::withHeaders($this->authHeaders())
                    ->timeout(300)
                    ->post("{$this->videoBaseUrl}{$videoModel}:predictLongRunning", $requestBody);

                if ($response->successful()) {
                    $operationName = $response->json()['name'] ?? null;
                    Log::info("GeminiService: Video extension started successfully. Operation: {$operationName}");
                    $this->recordCost($videoModel, 'extendVideo', [], 0, array_merge($context, ['cost_override' => round(8 * (float) config("ai.video_cost_per_second.{$videoModel}", 0.40), 6)]));

                    return $operationName;
                }

                $statusCode = $response->status();

                if ($statusCode === 401) {
                    $this->flushTokenCache();
                }

                if ($this->isRetryableError($statusCode)) {
                    $attempt++;
                    if ($attempt < $maxRetries) {
                        $delayMs = $this->calculateBackoffDelay($attempt);
                        Log::warning("GeminiService: Retryable error ({$statusCode}) on extension attempt {$attempt}/{$maxRetries}. Retrying in {$delayMs}ms...", [
                            'response' => $response->body(),
                        ]);
                        usleep($delayMs * 1000);

                        continue;
                    }
                }

                Log::error('GeminiService: Failed to extend video: '.$response->body());

                return null;

            } catch (\Throwable $e) {
                report($e);
                $attempt++;
                if ($attempt < $maxRetries) {
                    $delayMs = $this->calculateBackoffDelay($attempt);
                    Log::warning("GeminiService: Exception on extension attempt {$attempt}/{$maxRetries}: ".$e->getMessage().". Retrying in {$delayMs}ms...");
                    usleep($delayMs * 1000);

                    continue;
                }
                Log::error('GeminiService: Exception during video extension: '.$e->getMessage(), ['exception' => $e]);

                return null;
            }
        }

        return null;
    }

    /**
     * Extend a Veo-generated video passed as inline bytes (rather than a Gemini Files
     * URI). Used for Vertex-generated clips (which come back as inline base64, not a
     * file URI). Veo's video_extension feature only supports a 7-second extension, so an
     * 8s source becomes ~15s — enough to satisfy Google Ads PMax's 10s minimum.
     *
     * @return string|null Operation name to poll, or null on failure.
     */
    public function extendVideoFromBytes(string $base64Video, string $mimeType, string $prompt, array $context = []): ?string
    {
        $videoModel = config('ai.models.video');
        $requestBody = [
            'instances' => [[
                'prompt' => $prompt,
                'video' => ['bytesBase64Encoded' => $base64Video, 'mimeType' => $mimeType],
            ]],
            'parameters' => [
                'aspectRatio' => '16:9',
                'sampleCount' => 1,
                'durationSeconds' => 7, // video_extension only supports [7]
                'personGeneration' => 'ALLOW_ALL',
                'resolution' => '720p',
            ],
        ];

        try {
            $response = Http::withHeaders($this->authHeaders())
                ->timeout(300)
                ->post("{$this->videoBaseUrl}{$videoModel}:predictLongRunning", $requestBody);

            if ($response->successful()) {
                $operationName = $response->json()['name'] ?? null;
                $this->recordCost($videoModel, 'extendVideo', [], 0, array_merge($context, ['cost_override' => round(8 * (float) config("ai.video_cost_per_second.{$videoModel}", 0.40), 6)]));
                Log::info("GeminiService: Video extension (from bytes) started. Operation: {$operationName}");

                return $operationName;
            }

            Log::error('GeminiService: Failed to extend video from bytes: '.$response->body());

            return null;
        } catch (\Throwable $e) {
            report($e);
            Log::error('GeminiService: Exception extending video from bytes: '.$e->getMessage());

            return null;
        }
    }

    // ─── Cost tracking ───────────────────────────────────────────────────────

    /**
     * Calculate cost in USD from token counts and model pricing config.
     */
    public function calculateCost(string $model, int $inputTokens, int $outputTokens, int $cachedTokens = 0, int $imageOutputTokens = 0): float
    {
        // Array access required — model names contain dots which break Laravel's config dot-notation.
        $pricing = (config('ai.pricing') ?? [])[$model] ?? null;
        if (! $pricing) {
            // Returning 0 silently is how a model swap turns the whole AI spend
            // figure into zero without anyone noticing: every call still works,
            // the dashboard just says the platform costs nothing to run.
            Log::warning('GeminiService: no pricing configured, cost recorded as zero', ['model' => $model]);

            return 0.0;
        }

        // Introductory pricing, where a model has it, is resolved per call so
        // that it stops applying on the day it expires — not on the day someone
        // remembers to clear the config cache.
        $introductory = $pricing['introductory'] ?? null;

        if ($introductory && now()->lt($introductory['until'])) {
            $pricing = $introductory;
        }

        $imageOutputTokens = min($outputTokens, $imageOutputTokens);

        return round(
            ($inputTokens * $pricing['input'] / 1_000_000) +
            (($outputTokens - $imageOutputTokens) * $pricing['output'] / 1_000_000) +
            ($imageOutputTokens * ($pricing['image_output'] ?? $pricing['output']) / 1_000_000) +
            ($cachedTokens * $pricing['cached'] / 1_000_000),
            6
        );
    }

    /**
     * Record an AI API call to the ai_costs table.
     * Fire-and-forget — exceptions are swallowed so they never break a generation call.
     */
    private function recordCost(string $model, string $operation, array $usageMetadata, int $durationMs, array $context = []): void
    {
        try {
            $inputTokens = (int) ($usageMetadata['promptTokenCount'] ?? 0);
            // Reasoning is billed at the output rate, separately from visible text.
            $outputTokens = (int) ($usageMetadata['candidatesTokenCount'] ?? 0)
                + (int) ($usageMetadata['thoughtsTokenCount'] ?? 0);
            $cachedTokens = (int) ($usageMetadata['cachedContentTokenCount'] ?? 0);
            $imageOutputTokens = 0;
            foreach ($usageMetadata['candidatesTokensDetails'] ?? [] as $details) {
                if (($details['modality'] ?? null) === 'IMAGE') {
                    $imageOutputTokens += (int) ($details['tokenCount'] ?? 0);
                }
            }
            // Media billed by duration (video) carries an explicit cost; the
            // token calc only applies where tokens are the billing unit.
            $cost = array_key_exists('cost_override', $context)
                ? (float) $context['cost_override']
                : $this->calculateCost($model, max(0, $inputTokens - $cachedTokens), $outputTokens, $cachedTokens, $imageOutputTokens);

            AiCost::create([
                'campaign_id' => $context['campaign_id'] ?? null,
                'customer_id' => $context['customer_id'] ?? null,
                'service' => $context['service'] ?? 'Gemini',
                'operation' => $context['operation'] ?? $operation,
                'model' => $model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'cached_tokens' => $cachedTokens,
                'cost' => $cost,
                'duration_ms' => $durationMs,
                'task_type' => $context['task_type'] ?? null,
                'metadata' => array_filter([
                    'fallback_from' => $context['fallback_from'] ?? null,
                    'duration_seconds' => $context['duration_seconds'] ?? null,
                ]),
            ]);
        } catch (\Throwable $e) {
            // Never let cost tracking break a generation call
            Log::warning('GeminiService: Failed to record AI cost: '.$e->getMessage());
        }
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Will another attempt, right now, with the same credentials, do anything
     * different? For these, no.
     */
    private static function isTerminalFailure(\Throwable $e): bool
    {
        $message = mb_strtolower($e->getMessage());

        foreach ([
            'could not construct applicationdefaultcredentials',
            'oauth2.googleapis.com/token',
            'invalid_grant',
            'invalid_client',
            'unauthorized_client',
            'billing to be enabled',
            'billing_disabled',
            'permission_denied',
            'api has not been used',
            'is not enabled',
        ] as $terminal) {
            if (str_contains($message, $terminal)) {
                return true;
            }
        }

        return false;
    }

    private function isRetryableError(int $statusCode): bool
    {
        return ($statusCode >= 500 && $statusCode < 600) || $statusCode === 429 || $statusCode === 401;
    }

    private function calculateBackoffDelay(int $attempt): int
    {
        $delay = $this->initialRetryDelayMs * (2 ** ($attempt - 1));
        $jitter = rand(0, (int) ($delay * 0.1 * 2)) - ($delay * 0.1);

        return (int) max(100, $delay + $jitter);
    }
}
