<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Services\AgentWork\Pages\PublicPage;
use App\Services\AgentWork\TagManager;
use App\Services\Crawling\WebsiteRenderer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MonitoredTagJourneyTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/enquiry';

    private const RENDER = 'https://isolated.example/render';

    private const PAGE = '<body>Contact us<script src="https://www.googletagmanager.com/gtm.js?id=GTM-BIKES"></script></body>';

    private const SETTINGS = [
        'url' => self::URL, 'monitor' => true, 'container_id' => 'gtm-bikes',
        'event_name' => 'generate_lead', 'destination' => 'g-abc',
        'required_fields' => 'transaction_id, ecommerce.currency,transaction_id', 'value_cents' => '1250',
    ];

    private const CLEAN = ['events' => 1, 'sends' => 1, 'missing' => false, 'wrong_value' => false, 'unexpected' => 0];

    private const SILENT = ['events' => 0, 'sends' => 0, 'missing' => false, 'wrong_value' => false, 'unexpected' => 0];

    private const OBSERVATIONS = [
        'complete' => self::CLEAN, 'repeat' => self::CLEAN,
        'abandon' => self::SILENT, 'denied' => self::SILENT,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['browsershot.renderer_url' => 'https://isolated.example', 'browsershot.renderer_token' => str_repeat('a', 32)]);
    }

    public function test_monitored_input_validates_the_expected_event_destination_fields_and_value(): void
    {
        $tags = app(TagManager::class);
        $clean = $tags->settings(self::SETTINGS + ['script' => 'ignored']);
        $this->assertSame('GTM-BIKES', $clean['container_id']);
        $this->assertSame('G-ABC', $clean['destination']);
        $this->assertSame('transaction_id,ecommerce.currency', $clean['required_fields']);
        $this->assertSame(1250, $clean['value_cents']);
        $this->assertArrayNotHasKey('script', $clean);
        $this->assertSame(0, $tags->settings(['value_cents' => 0] + self::SETTINGS)['value_cents']);
        foreach ([
            ['container_id' => 'other'], ['event_name' => ''], ['event_name' => 'lead()'],
            ['destination' => ''], ['destination' => 'https://example.test'],
            ['value_cents' => -1], ['value_cents' => '1.25'], ['required_fields' => 'x[y]'],
            ['required_fields' => implode(',', array_fill(0, 13, 'x'))],
        ] as $changes) {
            $this->assertThrows(fn () => $tags->settings($changes + self::SETTINGS), ValidationException::class);
        }
    }

    public function test_the_renderer_only_receives_the_approved_url_and_journey_and_never_touching_the_live_destination(): void
    {
        Http::fake([self::RENDER => Http::response(['result' => self::OBSERVATIONS])]);
        $result = $this->inspect();
        $this->assertTrue($result['runtime_tested']);
        $this->assertSame([], $result['issues']);
        $this->assertSame(['GTM-BIKES'], $result['scripts']);
        $this->assertContains('tag_runtime', $result['checks']);
        $this->assertContains('tag_consent', $result['checks']);
        $this->assertContains('tag_repeat', $result['checks']);
        $this->assertContains('tag_destination', $result['checks']);
        $this->assertContains('tag_fields', $result['checks']);
        $this->assertContains('tag_value', $result['checks']);
        $this->assertStringContainsString('receipt remains unverified', $result['runtime']);
        Http::assertSentCount(1);
        Http::assertSent(static fn (Request $request) => $request->url() === self::RENDER
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 32))
            && $request['url'] === self::URL && $request['action'] === 'tag_journey'
            && $request['journey'] === [
                'container_id' => 'GTM-BIKES', 'event_name' => 'generate_lead', 'destination' => 'G-ABC',
                'required_fields' => 'transaction_id,ecommerce.currency', 'value_cents' => 1250,
            ]);
    }

    public function test_duplicate_and_missing_events_payload_errors_consent_and_misdirection_raise_actionable_tickets(): void
    {
        $fault = ['events' => 2, 'sends' => 2, 'missing' => true, 'wrong_value' => true, 'unexpected' => 1, 'raw' => 'DO-NOT-RETAIN'];
        $data = ['complete' => $fault, 'repeat' => $fault, 'abandon' => self::CLEAN, 'denied' => self::CLEAN];
        Http::fake([self::RENDER => Http::sequence()
            ->push(['result' => $data])->push(['result' => ['complete' => self::SILENT, 'repeat' => self::SILENT] + self::OBSERVATIONS])]);
        $result = $this->inspect(self::PAGE.self::PAGE);
        $this->assertTrue($result['runtime_tested']);
        $issues = array_column($result['issues'], null, 'code');
        foreach (['tag_duplicates', 'tag_event_count', 'tag_send_count', 'tag_consent', 'tag_destination', 'tag_abandon', 'tag_repeat', 'tag_fields', 'tag_value'] as $code) {
            $this->assertNotEmpty($issues[$code]['recommendation']);
            $this->assertContains($code, $result['checks']);
        }
        $this->assertSame('critical', $issues['tag_consent']['severity']);
        $this->assertStringNotContainsString('DO-NOT-RETAIN', json_encode($result));
        $missing = $this->inspect();
        $this->assertContains('tag_event_count', array_column($missing['issues'], 'code'));
        $this->assertNotContains('tag_fields', $missing['checks']);
        $this->assertNotContains('tag_value', $missing['checks']);
        $this->assertNotContains('tag_destination', $missing['checks']);
        $this->assertNotContains('tag_consent', $missing['checks']);
        $this->assertNotContains('tag_abandon', $missing['checks']);
    }

    public function test_missing_hook_bad_payload_or_unconfigured_renderer_cannot_close_a_previous_runtime_issue(): void
    {
        Http::fake([self::RENDER => Http::sequence()->push(['result' => ['status' => 'missing_hook']])
            ->push(['result' => ['complete' => self::CLEAN]])->push(['result' => ['repeat' => ['events' => -1] + self::CLEAN] + self::OBSERVATIONS])
            ->push(['result' => 'raw data'])->pushStatus(429)->pushResponse(Http::failedConnection())]);
        foreach (range(1, 7) as $attempt) {
            if ($attempt === 7) {
                config(['browsershot.renderer_token' => null]);
            }
            $result = $this->inspect('<body>Missing snippet</body>');
            $this->assertFalse($result['runtime_tested']);
            $this->assertStringContainsString('Unverified', $result['runtime']);
            $this->assertNotContains('tag_consent', $result['checks']);
            $this->assertSame(['tag_installation', 'tag_runtime'], array_column($result['issues'], 'code'));
        }
    }

    public function test_no_hook_is_invoked_outside_the_approved_primary_page_or_without_an_event(): void
    {
        Http::fake();
        $tag = app(TagManager::class);
        $hire = new AgentHire;
        $hire->settings = $tag->settings(['url' => self::URL, 'monitor' => true]);
        $this->assertFalse($tag->inspectPage($hire, PublicPage::fromHtml(self::PAGE, self::URL))['runtime_tested']);
        $hire->settings = $tag->settings(self::SETTINGS);
        $this->assertFalse($tag->inspectPage($hire, PublicPage::fromHtml(self::PAGE, self::URL.'/extra'))['runtime_tested']);
        $this->assertFalse($tag->inspectPage($hire, PublicPage::fromHtml(self::PAGE, self::URL.'/'))['runtime_tested']);
        Http::assertNothingSent();
    }

    public function test_seo_agent_rendering_never_falls_back_to_the_unconstrained_renderer(): void
    {
        Http::fake([self::RENDER => Http::sequence()->push(['result' => '<body>Rendered</body>'])
            ->push(['result' => str_repeat('x', 2000001)])->pushStatus(422)]);
        $renderer = app(WebsiteRenderer::class);
        $this->assertSame('<body>Rendered</body>', $renderer->agentHtml(self::URL));
        $this->assertThrows(fn () => $renderer->agentHtml(self::URL), \RuntimeException::class);
        $this->assertThrows(fn () => $renderer->agentHtml(self::URL), \RuntimeException::class);
        $this->assertThrows(fn () => $renderer->agentHtml('https://127.0.0.1'), \InvalidArgumentException::class);
        config(['browsershot.renderer_url' => null]);
        $this->assertThrows(fn () => $renderer->agentHtml(self::URL), \RuntimeException::class);
        Http::assertSentCount(3);
        Http::assertSent(static fn (Request $request) => $request->data() === ['url' => self::URL, 'action' => 'agent_html']);
    }

    private function inspect(string $body = self::PAGE): array
    {
        $tag = app(TagManager::class);
        $hire = new AgentHire;
        $hire->settings = $tag->settings(self::SETTINGS);

        return $tag->inspectPage($hire, PublicPage::fromHtml($body, self::URL));
    }
}
