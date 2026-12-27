<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Services\AgentWork\Marketing\BrandRules;
use App\Services\AgentWork\Marketing\FollowUpTasks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class MarketingBrandRulesTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://1.1.1.1/repair';

    private const RULES = ['required_terms' => ['City Bikes'], 'blocked_terms' => ['guaranteed']];

    public function test_unicode_phrases_are_literal_and_an_invisible_character_cannot_hide_a_blocked_claim(): void
    {
        $rules = ['required_terms' => ['Café', 'A/B (bike)+'], 'blocked_terms' => ['free trial', '.*']];
        $this->assertTrue(BrandRules::allows("CAFE\u{301}\nA/B (Bike)+", $rules));
        $this->assertFalse(BrandRules::allows('Café A/B bike', $rules));
        $this->assertFalse(BrandRules::allows('Café A/B (bike)+ .*', $rules));
        $this->assertFalse(BrandRules::allows("Café A/B (bike)+ Ｆｒ\u{200B}ｅｅ　\nTrial", $rules));
        $this->assertFalse(BrandRules::allows('City Bikeshed', self::RULES));
        $this->assertFalse(BrandRules::allows("\xffCity Bikes", self::RULES));
    }

    #[TestWith([['blocked_terms' => 'guaranteed']])]
    #[TestWith([['required_terms' => [null]]])]
    #[TestWith([['required_terms' => ['key' => 'City Bikes']]])]
    #[TestWith([['blocked_terms' => ["\u{200B}   "]]])]
    #[TestWith([['blocked_terms' => ['bikes'], 'required_terms' => ['City Bikes']]])]
    public function test_bad_or_contradictory_rules_fail_closed(array $rules): void
    {
        $this->assertFalse(BrandRules::valid($rules));
        $this->assertFalse(BrandRules::allows('City Bikes', $rules));
    }

    public function test_search_snippet_must_match_the_rules_without_using_surrounding_evidence(): void
    {
        Http::fake([self::URL => Http::response('<h1>City Bikes</h1><p>Book a repair.</p>')]);
        $hire = (new AgentHire)->forceFill(['status' => 'active', 'role' => 'seo_auditor', 'settings' => ['url' => self::URL]]);
        $item = new AgentWorkItem(['action' => 'audit', 'target' => self::URL, 'scope_version' => $hire->scope_version]);
        $tasks = app(FollowUpTasks::class);
        [$status, $result] = $tasks->perform($hire, $item, 'search_snippet', [], self::RULES);
        $this->assertSame('completed', $status);
        $this->assertContains('Draft title — City Bikes', $result['evidence']);

        // "Indexing" is present in the checks but is absent from the candidate snippet.
        foreach ([['required_terms' => ['indexing']], ['blocked_terms' => ['book a repair']]] as $rules) {
            [$status, $result] = $tasks->perform($hire, $item, 'search_snippet', [], $rules);
            $this->assertSame('needs_input', $status);
            $this->assertStringContainsString('brand rules', $result['summary']);
            $this->assertStringNotContainsString('City Bikes', implode(' ', $result['evidence']));
            $this->assertStringNotContainsString('Book a repair', implode(' ', $result['evidence']));
        }
    }

    public function test_headline_experiment_selects_two_eligible_arms_or_withholds_both(): void
    {
        $lines = ['City Bikes guaranteed', 'Book a repair', 'City Bikes service'];
        [$status, $result] = $this->creative('test_headlines', $lines);
        $this->assertSame('needs_input', $status);
        $this->assertStringContainsString('brand rules', $result['summary']);
        $this->assertSame([], $result['evidence']);

        [$status, $result] = $this->creative('test_headlines', [...$lines, 'Book City Bikes']);
        $this->assertSame('completed', $status);
        $this->assertStringContainsString('City Bikes service', $result['evidence'][0]);
        $this->assertStringContainsString('Book City Bikes', $result['evidence'][1]);
        $this->assertStringNotContainsString('guaranteed', implode(' ', $result['evidence']));
        Http::assertNothingSent();
    }

    public function test_approved_terms_cannot_authorise_unapproved_prices_and_the_review_flags_blocked_copy(): void
    {
        [$status, $result] = $this->creative('test_headlines', ['City Bikes service', 'Book City Bikes $999']);
        $this->assertSame('needs_input', $status);
        $this->assertSame([], $result['evidence']);
        [$status, $result] = $this->creative('review_draft', ['City Bikes GUARANTEED']);
        $this->assertSame('needs_input', $status);
        $this->assertStringContainsString('brand rules', $result['summary']);
        $this->assertSame([], $result['evidence']);
        Http::assertNothingSent();
    }

    private function creative(string $key, array $lines): array
    {
        $hire = (new AgentHire)->forceFill(['role' => 'ad_creative_producer', 'settings' => [
            'url' => self::URL, 'brief' => 'City Bikes repairs',
        ]]);
        $item = new AgentWorkItem(['action' => 'draft', 'target' => self::URL]);
        $findings = [['title' => 'Description 1', 'detail' => 'Book a repair.']];
        foreach ($lines as $index => $text) {
            $findings[] = ['title' => 'Headline '.($index + 1), 'detail' => $text];
        }

        return app(FollowUpTasks::class)->perform($hire, $item, $key, compact('findings'), self::RULES);
    }
}
