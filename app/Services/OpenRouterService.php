<?php

namespace App\Services;

use App\Models\AiCost;
use App\Support\BillingAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * OpenRouter provider for creative generation — currently xAI's Grok Imagine
 * models, selected as the default after a side-by-side shootout against
 * Gemini (2026-08-24): stronger image composition at ~half the price, and
 * video with native single-pass audio (one narrator by construction, where
 * Veo's per-call narrator forced a TTS re-voice step).
 */
class OpenRouterService
{
    private const BASE = 'https://openrouter.ai/api/v1';

    public function isConfigured(): bool
    {
        return filled(config('services.openrouter.api_key'));
    }

    /**
     * Generate one image. Returns ['data' => base64, 'mimeType' => ...] to
     * match GeminiService::generateImage(), or null.
     */
    /**
     * Cache key marking the account as unusable, and for how long.
     *
     * A 402 means the balance is empty, and no number of retries adds credit.
     * Without this the caller kept asking: three attempts per aspect, three
     * aspects, five scenes, three concurrent jobs — about 135 calls in two
     * minutes, each one failing instantly and falling through to Gemini. That
     * is what drove the image fallback into 429 RESOURCE_EXHAUSTED: not our
     * Gemini quota being small, but every Grok call becoming a Gemini call at
     * three times the intended rate.
     *
     * Short enough that topping up the balance is picked up within the quarter
     * hour without anyone clearing a cache.
     */
    private const UNAVAILABLE_KEY = 'openrouter:unavailable';

    private const UNAVAILABLE_MINUTES = 15;

    /**
     * Whether the account is known to be out of credit right now.
     *
     * Callers check this to route straight to the fallback instead of paying
     * for a round trip that cannot succeed.
     */
    public static function isUnavailable(): bool
    {
        return (bool) Cache::get(self::UNAVAILABLE_KEY, false);
    }

    public function generateImage(string $prompt, array $context = [], string $size = '1024x1024'): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        // Already known to be out of credit — do not spend a round trip.
        if (self::isUnavailable()) {
            return null;
        }

        $model = config('ai.models.image_grok');

        try {
            $response = Http::withToken(config('services.openrouter.api_key'))
                ->timeout(300)
                ->post(self::BASE.'/images/generations', [
                    'model' => $model,
                    'prompt' => $prompt,
                    // Requested at the target aspect rather than always square:
                    // centre-cropping a square to 1200x628 loses 23.8% of the
                    // height off each edge, which removes the headline.
                    'size' => $size,
                ]);

            if ($response->failed()) {
                Log::error('OpenRouterService: image generation failed', [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 300),
                ]);

                BillingAlert::check('OpenRouter', $response->body(), $response->status());

                /*
                 * 402 is not a blip. The balance is empty and every subsequent
                 * call this run will fail the same way, so stop asking rather
                 * than letting the caller's retry loop multiply the fallback's
                 * load. 429 is included because hammering a rate limit is how
                 * a rate limit stays hit.
                 */
                if (in_array($response->status(), [402, 429], true)) {
                    Cache::put(self::UNAVAILABLE_KEY, true, now()->addMinutes(self::UNAVAILABLE_MINUTES));

                    Log::warning('OpenRouterService: marking provider unavailable', [
                        'status' => $response->status(),
                        'minutes' => self::UNAVAILABLE_MINUTES,
                    ]);
                }

                return null;
            }

            $b64 = $response->json('data.0.b64_json');
            if (! $b64) {
                Log::error('OpenRouterService: image response missing b64_json');

                return null;
            }

            $this->recordCost($model, 'generateImage', (float) config('ai.openrouter_image_cost', 0.04), $context);

            // Grok returns JPEG bytes.
            return ['data' => $b64, 'mimeType' => 'image/jpeg'];
        } catch (\Throwable $e) {
            Log::error('OpenRouterService: image generation exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Text generation, for when the Gemini chain is gone.
     *
     * Returns ['text' => string] to match GeminiService::generateContent(), so
     * a caller cannot tell which vendor answered.
     *
     * This exists because Google moved the project from postpay to prepay
     * without telling anyone: the balance ran dry and every text call returned
     * 403 BILLING_DISABLED for more than a day — strategy, brand extraction,
     * creative, the copilot and the public demo, all at once. Two vendors on
     * separate balances turns that into a cost problem rather than an outage.
     *
     * @param  array<string, mixed>  $config  Gemini-shaped generation config
     * @param  array<string, mixed>  $context
     * @return array{text: string}|null
     */
    public function generateText(
        string $prompt,
        array $config = [],
        ?string $systemInstruction = null,
        array $context = [],
    ): ?array {
        if (! $this->isConfigured()) {
            return null;
        }

        $model = config('ai.models.text_grok');

        $messages = [];
        if ($systemInstruction) {
            $messages[] = ['role' => 'system', 'content' => $systemInstruction];
        }
        $messages[] = ['role' => 'user', 'content' => $prompt];

        $payload = [
            'model' => $model,
            'messages' => $messages,
        ];

        // Gemini takes responseMimeType; OpenRouter takes response_format. The
        // caller asked for JSON either way.
        if (is_array($config['responseJsonSchema'] ?? null) && $config['responseJsonSchema'] !== []) {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => [
                'name' => 'structured_response', 'strict' => true, 'schema' => $config['responseJsonSchema'],
            ]];
        } elseif (($config['responseMimeType'] ?? null) === 'application/json') {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        foreach (['temperature' => 'temperature', 'topP' => 'top_p', 'maxOutputTokens' => 'max_tokens'] as $from => $to) {
            if (isset($config[$from])) {
                $payload[$to] = $config[$from];
            }
        }

        try {
            $started = hrtime(true);

            $timeout = TextRequestTimeout::seconds($context, 120);
            if ($timeout === null) {
                return null;
            }
            $response = Http::withToken(config('services.openrouter.api_key'))
                ->timeout($timeout)
                ->post(self::BASE.'/chat/completions', $payload);

            if ($response->failed()) {
                $body = ! empty($context['private_input'])
                    ? (BillingAlert::detect($response->body(), $response->status()) ?? 'Private response omitted')
                    : $response->body();
                Log::error('OpenRouterService: text generation failed', [
                    'model' => $model,
                    'status' => $response->status(),
                    'body' => substr($body, 0, 300),
                ]);

                BillingAlert::check('OpenRouter', $body, $response->status());

                return null;
            }

            $text = $response->json('choices.0.message.content');

            if (! is_string($text) || trim($text) === '') {
                Log::error('OpenRouterService: text response carried no content', [
                    'model' => $model,
                    'finish_reason' => $response->json('choices.0.finish_reason'),
                ]);

                return null;
            }

            $usage = $response->json('usage') ?? [];
            $this->recordTokenCost($model, 'generateText', $usage, (int) ((hrtime(true) - $started) / 1e6), $context);

            return ['text' => $text];
        } catch (\Throwable $e) {
            if (! empty($context['private_input'])) {
                report(new \RuntimeException('Private fallback text generation failed. '.get_class($e)));

                return null;
            }
            report($e);
            Log::error('OpenRouterService: text generation exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Start an async video generation. Returns the job id or null.
     */
    public function startVideoGeneration(string $prompt, int $durationSeconds, array $parameters = [], array $context = []): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $model = config('ai.models.video_grok');
        $duration = max(1, min(15, $durationSeconds));

        try {
            $response = Http::withToken(config('services.openrouter.api_key'))
                ->timeout(120)
                ->post(self::BASE.'/videos', array_merge([
                    'model' => $model,
                    'prompt' => $prompt,
                    'duration' => $duration,
                    'resolution' => '720p',
                    'aspect_ratio' => '16:9',
                    'generate_audio' => true,
                ], $parameters));

            if ($response->failed()) {
                Log::error('OpenRouterService: video start failed', [
                    'status' => $response->status(),
                    'body' => substr($response->body(), 0, 300),
                ]);

                return null;
            }

            $jobId = $response->json('id');
            if ($jobId) {
                $perSecond = (float) config("ai.video_cost_per_second.{$model}", 0.15);
                $this->recordCost($model, 'startVideoGeneration', round($duration * $perSecond, 6), array_merge($context, [
                    'duration_seconds' => $duration,
                ]));
            }

            return $jobId;
        } catch (\Throwable $e) {
            Log::error('OpenRouterService: video start exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Poll a video job. Returns:
     *  - null while still generating
     *  - ['error' => ...] on failure
     *  - ['bytes' => rawVideo] when complete
     */
    public function checkVideoStatus(string $jobId): ?array
    {
        try {
            $response = Http::withToken(config('services.openrouter.api_key'))
                ->timeout(120)
                ->get(self::BASE."/videos/{$jobId}");

            if ($response->failed()) {
                return ['error' => 'status check failed: '.$response->status()];
            }

            $status = $response->json('status');

            if (in_array($status, ['pending', 'processing', 'running', 'queued'], true)) {
                return null;
            }

            if ($status !== 'completed') {
                return ['error' => 'job status: '.($status ?? 'unknown')];
            }

            $content = Http::withToken(config('services.openrouter.api_key'))
                ->timeout(300)
                ->get(self::BASE."/videos/{$jobId}/content", ['index' => 0]);

            if ($content->failed() || $content->body() === '') {
                return ['error' => 'content download failed: '.$content->status()];
            }

            return ['bytes' => $content->body()];
        } catch (\Throwable $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Current credit balance, cached briefly. Null when unavailable — never
     * let a billing-status call break anything.
     *
     * @return array{total: float, used: float, remaining: float}|null
     */
    public function creditBalance(): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            return \Illuminate\Support\Facades\Cache::remember('openrouter_credits', 300, function () {
                $response = Http::withToken(config('services.openrouter.api_key'))
                    ->timeout(15)
                    ->get(self::BASE.'/credits');

                if ($response->failed()) {
                    return null;
                }

                $total = (float) $response->json('data.total_credits');
                $used = (float) $response->json('data.total_usage');

                return [
                    'total' => $total,
                    'used' => round($used, 2),
                    'remaining' => round($total - $used, 2),
                ];
            });
        } catch (\Throwable $e) {
            Log::warning('OpenRouterService: credit check failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Token-priced cost, from the rates in config/ai.php.
     *
     * recordCost() below takes a flat figure, which is right for an image and
     * wrong for text. A model missing from the pricing table records its spend
     * as zero, which is how twelve of them went unnoticed — so an absent rate
     * is logged rather than silently costing nothing.
     *
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $context
     */
    private function recordTokenCost(string $model, string $operation, array $usage, int $durationMs, array $context): void
    {
        $rates = config('ai.pricing.'.$model);

        if (! is_array($rates)) {
            Log::warning('OpenRouterService: no pricing for model, recording zero cost', ['model' => $model]);
        }

        $inputTokens = (int) ($usage['prompt_tokens'] ?? 0);
        $outputTokens = (int) ($usage['completion_tokens'] ?? 0);

        $cost = (($inputTokens / 1_000_000) * (float) ($rates['input'] ?? 0))
            + (($outputTokens / 1_000_000) * (float) ($rates['output'] ?? 0));

        try {
            AiCost::create([
                'campaign_id' => $context['campaign_id'] ?? null,
                'customer_id' => $context['customer_id'] ?? null,
                'service' => 'OpenRouter',
                'operation' => $operation,
                'model' => $model,
                'input_tokens' => $inputTokens,
                'output_tokens' => $outputTokens,
                'cached_tokens' => 0,
                'cost' => $cost,
                'duration_ms' => $durationMs,
                'task_type' => $context['task_type'] ?? null,
            ]);
        } catch (\Throwable $e) {
            report($e);
            Log::warning('OpenRouterService: could not record cost: '.$e->getMessage());
        }
    }

    private function recordCost(string $model, string $operation, float $cost, array $context): void
    {
        try {
            AiCost::create([
                'campaign_id' => $context['campaign_id'] ?? null,
                'customer_id' => $context['customer_id'] ?? null,
                'service' => 'OpenRouter',
                'operation' => $operation,
                'model' => $model,
                'input_tokens' => 0,
                'output_tokens' => 0,
                'cached_tokens' => 0,
                'cost' => $cost,
                'duration_ms' => 0,
                'task_type' => $context['task_type'] ?? null,
                'metadata' => array_filter([
                    'duration_seconds' => $context['duration_seconds'] ?? null,
                ]),
            ]);
        } catch (\Throwable $e) {
            Log::warning('OpenRouterService: failed to record cost: '.$e->getMessage());
        }
    }
}
