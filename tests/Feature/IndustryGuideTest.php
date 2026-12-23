<?php

namespace Tests\Feature;

use App\Support\HelpArticles;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\LegacyTestCase;

class IndustryGuideTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function guide(string $slug): DOMXPath
    {
        $response = $this->get('https://sitetospend.com/blog/'.$slug)->assertOk();
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    public function test_commercial_guides_connect_from_relevant_articles_to_the_live_preview_before_javascript(): void
    {
        $sources = [
            'why-small-businesses-lose-on-google-ads' => [
                'google-ads-for-plumbers', 'google-ads-for-electricians', 'google-ads-for-dentists',
            ],
            'how-ai-agents-work' => ['ai-google-ads-manager-vs-agency', 'how-conversion-tracking-works'],
        ];

        foreach ($sources as $slug => $targets) {
            $source = $this->guide($slug);
            foreach ($targets as $target) {
                $this->assertGreaterThan(0, $source->query("//main/article//a[@href='/blog/{$target}']")->length, $target);
                $page = $this->guide($target);
                $this->assertNotEmpty($page->evaluate('normalize-space(//main/article//a[@href="https://sitetospend.com/#build-my-ads"])'), $target);
            }
        }
    }

    public function test_local_guide_connects_service_area_costs_and_call_routing_to_the_industry_guides(): void
    {
        $local = $this->guide('google-ads-for-local-businesses');
        $copy = $local->evaluate('normalize-space(//main/article)');
        foreach (['A$12.50 per enquiry', 'A$2.50 in B', 'callback', 'monitored inbox'] as $phrase) {
            $this->assertStringContainsString($phrase, $copy);
        }
        foreach (['google-ads-for-plumbers', 'google-ads-for-electricians', 'google-ads-for-dentists',
            'why-small-businesses-lose-on-google-ads', 'true-cost-of-managing-google-ads-yourself', 'why-your-google-ads-stop-working'] as $slug) {
            $this->assertNotEmpty($local->evaluate("normalize-space(//main/article//a[@href='/blog/{$slug}'])"), $slug);
        }
        $this->assertNotEmpty($local->evaluate('normalize-space(//main/article//a[@href="https://sitetospend.com/#build-my-ads"])'));
        foreach (['plumbers', 'electricians'] as $trade) {
            $page = $this->guide('google-ads-for-'.$trade);
            $this->assertNotEmpty($page->evaluate('normalize-space(//main/article//a[@href="/blog/google-ads-for-local-businesses"])'));
        }
    }

    public function test_every_example_search_ad_asset_fits_the_platform_limit(): void
    {
        foreach (['plumbers', 'electricians', 'dentists'] as $industry) {
            $guide = HelpArticles::find('google-ads-for-'.$industry);
            foreach (['headline', 'description'] as $type) {
                $pattern = '~<strong>(?:Example )?'.$type.'s?</strong> · ([^<]*)<~i';
                $this->assertSame(1, preg_match($pattern, $guide['content'], $matches), $industry.' '.$type);
                foreach (explode(' · ', $matches[1]) as $asset) {
                    $this->assertLessThanOrEqual(config("platform_rules.google.{$type}_max_length"), mb_strlen($asset), $asset);
                    $this->assertGreaterThanOrEqual(config("platform_rules.google.{$type}_min_length"), mb_strlen($asset), $asset);
                }
            }
        }
    }
}
