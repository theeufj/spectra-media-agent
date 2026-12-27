<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Marketing\CreativeFollowUp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CreativeFollowUpTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/offer';

    private function followUp(string $key, array $lines, string $url = self::URL): array
    {
        $hire = (new AgentHire)->forceFill(['role' => 'ad_creative_producer', 'settings' => [
            'url' => $url, 'brief' => "Bicycle service\nCosts $49. Internal note hidden-brief.",
        ]]);
        $item = new AgentWorkItem(['action' => 'draft', 'target' => $url]);
        $report = ['findings' => []];
        foreach ($lines + ['Visual concept 1' => 'hidden-concept', 'Could not read workspace' => 'hidden-tool'] as $title => $detail) {
            $report['findings'][] = compact('title', 'detail');
        }
        $result = app(CreativeFollowUp::class)->run($hire, $item, $key, $report);
        $this->assertStringNotContainsString('hidden-', json_encode($result, JSON_THROW_ON_ERROR));

        return $result;
    }

    public function test_only_the_expected_creative_tasks_are_offered(): void
    {
        $service = app(CreativeFollowUp::class);
        $this->assertNotNull($service->describe('ad_creative_producer', 'review_draft'));
        $this->assertNotNull($service->describe('ad_creative_producer', 'test_headlines'));
        $this->assertNull($service->describe('ad_creative_producer', 'publish'));
        $this->assertNull($service->describe('reporting_analyst', 'review_draft'));
    }

    public function test_offer_review_compares_a_public_destination_without_clicking_or_generating(): void
    {
        Http::fake([self::URL => Http::response('<p>Bicycle service $49. hidden-page</p><a href="/book">Book now</a>')]);
        $result = $this->followUp('review_draft', [
            'Headline 1' => 'Bicycle service $49', 'Description 1' => 'Book your bicycle service today.',
        ]);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('mobile', $result['next_step']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->url() === self::URL);
    }

    public function test_review_identifies_unsupported_claims_prices_fee_waivers_and_missing_cta(): void
    {
        Http::fake([self::URL => Http::response('<p>Bicycle service $59. Monthly hosting fees are paid separately.</p><script>Free $49</script><div hidden>Free $49</div><button disabled>Book</button>')]);
        $result = $this->followUp('review_draft', [
            'Headline 1' => 'Bicycle service $49', 'Headline 2' => 'Free repair',
            'Description 1' => 'No monthly fees. Book a time today.',
        ]);
        $this->assertSame('needs_input', $result['status']);
        $evidence = implode(' ', $result['evidence']);
        $this->assertStringContainsString('brief for Headline 2', $evidence);
        $this->assertStringContainsString('page for Headline 1, Headline 2', $evidence);
        $this->assertStringContainsString('fee waiver', $evidence);
        $this->assertStringContainsString('call-to-action', $evidence);
    }

    public function test_review_never_follows_account_action_links(): void
    {
        $result = $this->followUp('review_draft', ['Headline 1' => 'Bicycle service', 'Description 1' => 'Book now.'], self::URL.'/delete?token=hidden-token');
        $this->assertSame('needs_input', $result['status']);
        Http::assertNothingSent();
    }

    public function test_an_unreadable_page_never_satisfies_an_offer_review(): void
    {
        Http::fake([self::URL => Http::response('<script>Buy now</script>')]);
        $result = $this->followUp('review_draft', ['Headline 1' => 'Bicycle service', 'Description 1' => 'Buy now for $49.']);
        $this->assertSame('needs_input', $result['status']);
    }

    public function test_experiment_pairs_existing_offer_and_action_headlines_and_sets_a_metric(): void
    {
        $result = $this->followUp('test_headlines', [
            'Headline 1' => 'Bicycle service', 'Headline 2' => 'Brake and gear checks',
            'Headline 3' => 'Book a service', 'Headline 4' => 'GTM-hidden-marker',
        ]);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('Bicycle service', $result['evidence'][0]);
        $this->assertStringContainsString('Book a service', $result['evidence'][1]);
        $this->assertStringContainsString('confirmed outcomes divided by clicks', implode(' ', $result['evidence']));
        Http::assertNothingSent();
    }

    public function test_experiment_rejects_duplicates_and_unsafe_copy(): void
    {
        $result = $this->followUp('test_headlines', [
            'Headline 1' => 'Bicycle service', 'Headline 2' => 'BICYCLE SERVICE.',
            'Headline 3' => 'https://hidden-link', 'Headline 4' => 'GTM-hidden-tag',
        ]);
        $this->assertSame('needs_input', $result['status']);
        Http::assertNothingSent();
    }
}
