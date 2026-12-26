<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\AiCost;
use App\Models\Customer;
use App\Services\AgentWork\AdCreativeProducer;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\GoogleAds\PerformanceMaxServices\PerformanceMaxCopy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentCreativeReportTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/service?token=private';

    private const BRIEF = "Bicycle servicing\nFor Sydney commuters. Includes brake and gear checks. Invite people to request a quote.";

    private const DRAFT = [
        'headlines' => ['Bicycle servicing', 'Sydney bicycle service', 'Brake and gear checks', 'Commuter bike servicing', 'Request a bike service quote'],
        'descriptions' => [
            'Bicycle service for Sydney commuters. Ask about brake and gear checks.',
            'Request a quote for your next bicycle service in Sydney.',
            'Have a mechanic check your gears and brakes before your next commute.',
        ],
        'directions' => [
            'Show a commuter wheeling their bicycle towards a workshop in Sydney.',
            'Frame a close-up of a mechanic checking the rear brake.',
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai.text_provider' => 'gemini',
            'services.google.project_id' => 'test-project',
            'services.google.credentials_path' => null,
            'services.openrouter.api_key' => null,
            'services.xai.api_key' => null,
        ]);
    }

    public function test_drafts_use_the_configured_platform_rules_and_record_provider_use_without_touching_ads(): void
    {
        $this->fakeWriter(json_encode(self::DRAFT, JSON_THROW_ON_ERROR));
        $hire = $this->hire();
        $report = app(AdCreativeProducer::class)->run($hire, new AgentWorkItem);

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $schema = $request['generationConfig']['responseJsonSchema']['properties'];

            return str_contains($request->url(), config('ai.models.default').':streamGenerateContent')
                && ! str_contains($request->body(), 'token=private')
                && str_contains($request['systemInstruction']['parts'][0]['text'], PerformanceMaxCopy::DESCRIPTION_INSTRUCTION)
                && json_decode($request['contents'][0]['parts'][0]['text'], true) === ['brief' => self::BRIEF]
                && $schema['headlines']['items']['maxLength'] === config('platform_rules.google.headline_max_length')
                && $schema['descriptions']['maxItems'] === config('platform_rules.google.description_count');
        });
        $this->assertSame(['5', '3', '2'], array_column($report['metrics'], 'value'));
        $this->assertSame(array_merge(...array_values(self::DRAFT)), array_column($report['findings'], 'detail'));
        $this->assertStringContainsString('Nothing has been published', $report['summary']);
        $this->assertDatabaseHas('ai_costs', ['customer_id' => $hire->customer_id, 'operation' => 'agent_creative_draft', 'campaign_id' => null]);
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $hire->customer_id]);
        Queue::assertNothingPushed();
    }

    public function test_a_description_cut_off_at_the_schema_limit_is_redrafted_before_reporting(): void
    {
        $cut = self::DRAFT;
        $cut['descriptions'][0] = 'Website tracking audit checks tags and conversion reports to reveal gaps for small busines';
        $this->assertSame(90, mb_strlen($cut['descriptions'][0]));
        $this->fakeWriter(json_encode($cut), json_encode(self::DRAFT));
        $report = app(AdCreativeProducer::class)->run($this->hire(), new AgentWorkItem);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_contains($request['systemInstruction']['parts'][0]['text'], 'shorter sentences')
            && ! str_contains($request->body(), $cut['descriptions'][0]));
        $this->assertSame(array_merge(...array_values(self::DRAFT)), array_column($report['findings'], 'detail'));
    }

    #[TestWith([0, 2])]
    #[TestWith([60, 1])]
    public function test_incomplete_copy_fails_safely_after_one_retry_or_when_too_little_time_remains(int $elapsed, int $requests): void
    {
        $draft = self::DRAFT;
        $draft['descriptions'][0] = 'A service for Sydney commuters...';
        $this->fakeWriter(json_encode($draft), json_encode($draft));
        $item = new AgentWorkItem;
        $item->started_at = now()->subSeconds($elapsed);
        try {
            app(AdCreativeProducer::class)->run($this->hire(), $item);
            $this->fail('An incomplete description reached the report.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('creative_copy_invalid', $e->issueCode);
            $this->assertStringContainsString('incomplete', $e->getMessage());
        }
        Http::assertSentCount($requests);
    }

    #[TestWith([0, 2])]
    #[TestWith([60, 1])]
    public function test_unapproved_figures_fail_safely_after_one_retry_or_when_too_little_time_remains(int $elapsed, int $requests): void
    {
        $draft = self::DRAFT;
        $draft['headlines'][0] = 'Bicycle service for $99';
        $this->fakeWriter(json_encode($draft), json_encode($draft));
        $item = new AgentWorkItem;
        $item->started_at = now()->subSeconds($elapsed);
        try {
            app(AdCreativeProducer::class)->run($this->hire(), $item);
            $this->fail('An unapproved price reached the report.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('creative_unapproved_figure', $e->issueCode);
        }
        Http::assertSentCount($requests);
    }

    public function test_draft_survives_a_timeout_then_a_truncated_model_response(): void
    {
        config(['ai.text_provider' => 'xai', 'services.xai.api_key' => 'test-key',
            'services.google.credentials_path' => '/dev/null']);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        $timeouts = $limits = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts, &$limits) {
            $timeouts[] = $options['timeout'];
            if (str_contains($request->url(), 'api.x.ai/')) {
                $limits[] = $request['max_tokens'];
                throw new ConnectionException('Test timeout');
            }
            $limits[] = $request['generationConfig']['maxOutputTokens'];
            $partial = count($timeouts) === 2;

            return Http::response([[
                'candidates' => [['content' => ['parts' => [['text' => $partial ? '{' : json_encode(self::DRAFT)]]],
                    'finishReason' => $partial ? 'MAX_TOKENS' : 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
            ]]);
        });

        $hire = $this->hire();
        $report = app(AdCreativeProducer::class)->run($hire, new AgentWorkItem);
        $this->assertEquals([25, 25, 25], $timeouts);
        $this->assertGreaterThanOrEqual(8192, min($limits));
        $this->assertSame(['5', '3', '2'], array_column($report['metrics'], 'value'));
        $this->assertSame(2, AiCost::where('customer_id', $hire->customer_id)->where('operation', 'agent_creative_draft')->count());
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $hire->customer_id]);
    }

    public function test_all_providers_share_the_time_left_after_tool_reads(): void
    {
        config(['ai.text_provider' => 'xai', 'services.xai.api_key' => 'test-key',
            'services.google.credentials_path' => '/dev/null', 'services.openrouter.api_key' => 'test-key']);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'];
            if (str_contains($request->url(), 'openrouter.ai/')) {
                return Http::response(['choices' => [['message' => ['content' => json_encode(self::DRAFT)]]]]);
            }

            return Http::response([], 503);
        });
        $item = new AgentWorkItem;
        $item->started_at = now()->subSeconds(58);
        $report = app(AdCreativeProducer::class)->run($this->hire(), $item);
        $this->assertCount(4, $timeouts);
        $this->assertGreaterThan(0, min($timeouts));
        $this->assertLessThanOrEqual(7, max($timeouts));
        $this->assertSame(['5', '3', '2'], array_column($report['metrics'], 'value'));
    }

    public function test_an_expired_draft_does_not_start_another_http_request(): void
    {
        $this->fakeWriter(json_encode(self::DRAFT, JSON_THROW_ON_ERROR));
        $item = new AgentWorkItem;
        $item->started_at = now()->subSeconds(66);
        try {
            app(AdCreativeProducer::class)->run($this->hire(), $item);
            $this->fail('Expired work produced a draft.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('creative_provider_unavailable', $e->issueCode);
        }
        Http::assertNothingSent();
    }

    public function test_no_provider_uses_labelled_offer_templates_without_exposing_notes_or_requesting_the_page(): void
    {
        Http::fake();
        $producer = app(AdCreativeProducer::class);
        $hire = $this->hire(self::BRIEF."\nPrivate notes");
        $this->assertSame(['draft'], $producer->actions());
        $this->assertSame(self::URL, $producer->target($hire->settings));
        $this->assertArrayNotHasKey('publish', $hire->settings);
        $report = $producer->run($hire, new AgentWorkItem);
        $this->assertStringContainsString('Local template', $report['summary']);
        $this->assertSame(['3', '2', '2'], array_column($report['metrics'], 'value'));
        $this->assertSame('Bicycle servicing', $report['findings'][0]['detail']);
        $this->assertContains('Request a Quote', array_column($report['findings'], 'detail'));
        $this->assertContains('Bicycle servicing. Includes brake and gear checks.', array_column($report['findings'], 'detail'));
        $this->assertStringNotContainsString('Private notes', json_encode($report, JSON_THROW_ON_ERROR));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_local_drafts_leave_out_unsupported_or_incomplete_details(): void
    {
        $hire = $this->hire("Cycle servicing\nDo not invite people to request a quote.\nIncludes ".str_repeat('cycle repairs ', 9).'.');
        $report = app(AdCreativeProducer::class)->run($hire, new AgentWorkItem);
        $copy = implode(' ', array_column($report['findings'], 'detail'));
        $this->assertStringNotContainsStringIgnoringCase('quote', $copy);
        $this->assertStringNotContainsString('cycle repairs', $copy);
    }

    #[TestWith(['https://127.0.0.1', 'Public offer'])]
    #[TestWith([self::URL, '    '])]
    #[TestWith([self::URL, ['offer']])]
    public function test_unsafe_urls_and_missing_or_invalid_briefs_are_rejected(string $url, mixed $brief): void
    {
        $this->expectException(ValidationException::class);
        app(AdCreativeProducer::class)->settings(compact('url', 'brief'));
    }

    #[TestWith(['headlines', 0, 'More than thirty characters in one headline'])]
    #[TestWith(['headlines', 1, 'BICYCLE SERVICING'])]
    #[TestWith(['headlines', 2, 'No recurring fees'])]
    #[TestWith(['descriptions', 0, ['untrusted' => true]])]
    #[TestWith(['directions', 1, '<script>alert(1)</script>'])]
    public function test_invalid_generated_material_never_becomes_a_report(string $field, int $index, mixed $asset): void
    {
        $draft = self::DRAFT;
        $draft[$field][$index] = $asset;
        $this->fakeWriter(json_encode($draft, JSON_THROW_ON_ERROR), json_encode(self::DRAFT, JSON_THROW_ON_ERROR));
        $hire = $this->hire(self::BRIEF."\nAd spend is paid separately.");
        try {
            app(AdCreativeProducer::class)->run($hire, new AgentWorkItem);
            $this->fail('An invalid draft was accepted or retried.');
        } catch (WorkUnavailable $e) {
            $this->assertSame('creative_copy_invalid', $e->issueCode);
        }
        Http::assertSentCount(1);
    }

    public function test_a_bad_provider_reply_is_a_safe_failure(): void
    {
        $this->fakeWriter('Private provider error');
        $this->expectException(WorkUnavailable::class);
        $this->expectExceptionMessage('The writing service returned no usable draft.');
        app(AdCreativeProducer::class)->run($this->hire(), new AgentWorkItem);
    }

    private function hire(string $brief = self::BRIEF): AgentHire
    {
        $hire = new AgentHire;
        $hire->customer_id = Customer::factory()->create(['advertising_enabled' => false, 'website' => null])->id;
        $hire->settings = app(AdCreativeProducer::class)->settings(['url' => self::URL, 'brief' => $brief, 'publish' => true]);

        return $hire;
    }

    private function fakeWriter(string ...$texts): void
    {
        config(['services.google.credentials_path' => '/dev/null']);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        $sequence = Http::sequence();
        foreach ($texts as $text) {
            $sequence->push([[
                'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
            ]]);
        }
        Http::fake(['https://aiplatform.googleapis.com/*' => $sequence]);
    }
}
