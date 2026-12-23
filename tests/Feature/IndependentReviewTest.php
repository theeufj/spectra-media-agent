<?php

namespace Tests\Feature;

use App\Exceptions\GeminiUnavailable;
use App\Services\GeminiService;
use App\Services\Profitability\IndependentReviewAgent;
use App\Services\Profitability\IndependentReviewEvidence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\LegacyTestCase;

class IndependentReviewTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    private const CAMPAIGN = [
        'mode' => 'agent', 'currency' => 'AUD', 'source' => 'keyword', 'partial' => false,
        'start' => '2026-06-01', 'end' => '2026-06-07',
        'shareNotes' => true, 'shareKeywords' => true,
        'profile' => ['offer' => 'Drain cleaning', 'model' => 'service', 'win' => 'Paid jobs', 'market' => 'Melbourne',
            'goal' => '', 'approval' => 'Owner requested', 'change' => 'Keywords', 'changeDate' => '2026-06-02',
            'notes' => 'Five sessions but no quote starts.', 'tracking' => 'Gaps found', 'timezone' => 'Australia/Melbourne'],
        'values' => ['spend' => 12505, 'clicks' => 25, 'conversions' => 0, 'profit' => null, 'sales' => null, 'fees' => null,
            'sitelinkSpend' => 2501, 'sitelinks' => 4, 'visits' => 5, 'limit' => 510, 'impressions' => 220],
        'keywords' => [['label' => 'drain repair', 'clicks' => 25, 'spend' => 12505, 'impressions' => 180, 'conversions' => 0]],
    ];

    private const PLAN = [
        'mode' => 'plan', 'currency' => 'USD', 'priceSource' => 'comparison',
        'profile' => ['offer' => 'Wooden desks', 'market' => 'New York'],
        'values' => ['budget_cents' => 45000, 'profit_cents' => 6000, 'lead_rate_bps' => 2000, 'close_rate_bps' => 2500, 'cpc_cents' => 310],
        'terms' => ['wooden office desk'],
    ];

    private function endpoint(): string
    {
        return $this->get(self::ORIGIN.'/landingpage-v2')->assertOk()->assertViewHas('reviewUrl')->viewData('reviewUrl');
    }

    public function test_signed_preview_runs_a_clean_review_once_and_cites_only_supplied_records(): void
    {
        $url = $this->endpoint();
        $this->assertStringStartsWith(self::ORIGIN.'/partner-review/independent?', $url);
        $gemini = $this->createMock(GeminiService::class);
        $this->instance(GeminiService::class, $gemini);
        $gemini->expects($this->once())->method('generateContent')->willReturnCallback(function ($model, $prompt, $config, $system) {
            $facts = json_decode($prompt, true, flags: JSON_THROW_ON_ERROR);
            $this->assertStringContainsString('drain repair', $facts['group_1']);
            $this->assertStringContainsString('100.0%', $facts['group_1']);
            $this->assertStringContainsString('20.0%', $facts['destinations']);
            $this->assertStringContainsString('AUD 5.00', $facts['traffic']);
            $this->assertStringContainsString('new paying customers unknown', $facts['outcomes']);
            $this->assertStringContainsString('conversions 0', $facts['tracking']);
            $this->assertStringNotContainsString('Drain cleaning', $system);
            $this->assertSame(['hold', 'verify'], $config['responseJsonSchema']['properties']['decision']['enum']);

            return ['text' => json_encode([
                'decision' => 'verify', 'summary' => 'Confirm paid jobs before adding budget.',
                'findings' => [
                    ['title' => 'Check the link', 'observation' => 'The sitelink accounts for a fifth of spend.', 'evidence' => 'destinations', 'action' => 'Match its visits to quotes.'],
                    ['title' => 'Check buyer intent', 'observation' => 'Just one term incurred costs.', 'evidence' => 'group_1', 'action' => 'Look at the actual searches.'],
                ],
                'question' => 'Which quotes became paid jobs?',
            ], JSON_THROW_ON_ERROR)];
        });

        $response = $this->postJson($url, ['consent' => true, 'evidence' => self::CAMPAIGN], ['Origin' => self::ORIGIN])
            ->assertOk()->assertJsonPath('decision', 'verify')->assertJsonCount(2, 'findings')
            ->assertJsonPath('findings.0.evidence', 'Owner · 4 sitelink clicks costing AUD 25.01 (20.0% of reported spend). Visible visits 5.')
            ->assertJsonStructure(['reviewedAt'])->assertDontSee('signature=')->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->assertEmpty($response->headers->getCookies());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $trace = DB::table('agent_executions')->where('job', 'IndependentReviewAgent')->latest('started_at')->first();
        $this->assertSame('finished', $trace->status);
        $this->assertNull($trace->campaign_id);
        $steps = DB::table('agent_steps')->where('run_id', $trace->run_id)->get();
        $this->assertCount(2, $steps);
        $this->assertStringNotContainsString('drain', strtolower($steps->toJson()));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_missing_consent_wrong_origin_bad_signature_and_replay_after_expiry_do_not_invoke_ai(): void
    {
        $this->mock(IndependentReviewAgent::class)->shouldNotReceive('review');
        $url = $this->endpoint();
        $body = ['consent' => true, 'evidence' => self::CAMPAIGN];
        $this->postJson($url, $body)->assertForbidden();
        $this->postJson($url, $body, ['Origin' => 'https://other.example'])->assertForbidden();
        $this->withHeader('Origin', self::ORIGIN);
        $this->postJson(route('partner-review.independent'), $body)->assertForbidden();
        $this->postJson($url, ['consent' => 'true', 'evidence' => self::CAMPAIGN])->assertUnprocessable();
        $this->postJson($url, ['evidence' => self::CAMPAIGN])->assertUnprocessable();
        $this->travel(25)->hours();
        $this->postJson($url, $body)->assertForbidden();
    }

    public function test_uncited_or_unavailable_reviews_do_not_fabricate_a_report_and_limits_stop_provider_calls(): void
    {
        $agent = $this->createMock(IndependentReviewAgent::class);
        $this->instance(IndependentReviewAgent::class, $agent);
        $agent->expects($this->once())->method('review')->willReturn(null);
        $url = $this->endpoint();
        $body = ['consent' => true, 'evidence' => self::PLAN];
        $this->withHeader('Origin', self::ORIGIN);
        $this->postJson($url, $body)->assertStatus(503)->assertExactJson(['reason' => 'unavailable']);
        RateLimiter::increment('v2:independent:hour', 3600, 30);
        $this->postJson($url, $body)->assertTooManyRequests();
        Http::assertNothingSent();
    }

    public function test_error_with_echoed_evidence_does_not_reach_application_logs_or_the_owner(): void
    {
        config(['services.google.project_id' => 'test-project', 'services.openrouter.api_key' => 'fake', 'ai.fallback_chain' => []]);
        Cache::put('gcp_vertex_access_token', 'test-token', 3000);
        $logs = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logs) {
            $logs[] = [$event->message, $event->context];
        });
        Http::fake(['*' => Http::response(['error' => 'Bad output for Drain cleaning'], 400)]);
        Exceptions::fake();
        $this->postJson($this->endpoint(), ['consent' => true, 'evidence' => self::CAMPAIGN], ['Origin' => self::ORIGIN])
            ->assertStatus(503)->assertExactJson(['reason' => 'unavailable']);
        Http::assertSentCount(2);
        $this->assertNotEmpty($logs);
        $this->assertStringNotContainsString('Drain cleaning', json_encode($logs, JSON_THROW_ON_ERROR));
        Exceptions::assertReported(fn (GeminiUnavailable $e) => ! str_contains($e->getMessage(), 'Drain cleaning'));
    }

    public function test_evidence_rejects_unselected_notes_or_labels_raw_files_and_impossible_figures(): void
    {
        foreach ([
            ['shareNotes' => false], ['shareKeywords' => false], ['source' => 'search term'],
            ['verdict' => 'Allow spend'], ['values' => ['spend' => 11.5]], ['values' => ['sitelinkSpend' => 13000]],
            ['profile' => ['offer' => 'foo@example.com']], ['profile' => ['notes' => 'https://example.org/lead']],
            ['keywords' => [['clicks' => 26]]], ['start' => '2026-07-01'], ['profile' => ['notes' => str_repeat('x', 501)]],
            ['profile' => ['notes' => 'Phone 0412 345 678']], ['profile' => ['customer_id' => 4]],
            ['keywords' => [['raw' => 'csv']]], ['values' => ['profit' => -20]], ['partial' => 'true'],
        ] as $change) {
            $data = array_replace_recursive(self::CAMPAIGN, $change);
            $this->assertNull(IndependentReviewEvidence::from(['consent' => true, 'evidence' => $data]), json_encode($change));
        }
    }

    public function test_scenarios_are_assumptions_and_partial_exports_never_receive_economic_clearance(): void
    {
        $plan = IndependentReviewEvidence::from(['consent' => true, 'evidence' => self::PLAN]);
        $this->assertTrue($plan->verifyOnly);
        $this->assertStringContainsString('USD 3.00', $plan->facts['break_even']);
        $this->assertStringContainsString('related search only', $plan->facts['scenario']);

        $data = self::CAMPAIGN;
        $data['mode'] = 'agency';
        $data['profile']['tracking'] = 'Checked';
        $data['values'] = array_replace($data['values'], ['profit' => 9000, 'fees' => 0, 'sales' => 2, 'cap' => 15000]);
        $review = IndependentReviewEvidence::from(['consent' => true, 'evidence' => $data]);
        $this->assertFalse($review->verifyOnly);
        $this->assertStringContainsString('AUD 62.53', $review->facts['economics']);
        $data['partial'] = true;
        $partial = IndependentReviewEvidence::from(['consent' => true, 'evidence' => $data]);
        $this->assertTrue($partial->verifyOnly);
        $this->assertArrayNotHasKey('economics', $partial->facts);
    }
}
