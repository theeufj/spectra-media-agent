<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\LegacyTestCase;

class GuideContentTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function guide(string $slug): DOMXPath
    {
        $html = $this->get('https://sitetospend.com/blog/'.$slug)->assertOk()->getContent();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    public function test_tracking_guide_opens_with_the_test_and_expected_form_outcomes(): void
    {
        $guide = $this->guide('how-conversion-tracking-works');
        $steps = '//main/article/ol[count(preceding-sibling::h2) = 1]/li';
        $this->assertSame(6, $guide->query($steps)->length);
        $this->assertStringContainsString('Tag Assistant', $guide->evaluate("string({$steps}[1])"));

        $cases = $guide->query('//main/article/ul[count(preceding-sibling::h2) = 2]/li');
        $this->assertSame(3, $cases->length);
        foreach (['Invalid submission', 'Successful submission', 'Page refresh'] as $index => $case) {
            $this->assertStringContainsString($case, $cases->item($index)->textContent);
        }
    }

    public function test_bidding_guide_compares_four_strategies_in_the_first_section(): void
    {
        $guide = $this->guide('what-is-smart-bidding');
        $comparison = '//main/article/ul[count(preceding-sibling::h2) = 1]/li';
        foreach (['Maximize conversions', 'Target CPA', 'Maximize conversion value', 'Target ROAS'] as $strategy) {
            $this->assertSame(1, $guide->query("{$comparison}[strong='{$strategy}']")->length, $strategy);
        }
        $this->assertStringContainsString('without past conversions', $guide->evaluate("string({$comparison}[strong='Target CPA'])"));
        $this->assertStringContainsString('15 conversions in the past 30 days', $guide->evaluate("string({$comparison}[strong='Target ROAS'])"));
    }

    public function test_guides_link_to_relevant_next_steps_in_the_article_body(): void
    {
        foreach ([
            'what-is-smart-bidding' => 'how-conversion-tracking-works',
            'multi-platform-advertising' => 'facebook-ads-for-small-business',
            'google-ads-campaign-structure-mistakes' => 'why-small-businesses-lose-on-google-ads',
        ] as $source => $target) {
            $guide = $this->guide($source);
            $this->assertNotEmpty($guide->evaluate("normalize-space(//main/article//a[@href='/blog/{$target}'])"), $source);
        }
    }
}
