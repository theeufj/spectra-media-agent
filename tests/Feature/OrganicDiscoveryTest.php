<?php

namespace Tests\Feature;

use App\Support\HelpArticles;
use App\Support\PublicSeo;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\LegacyTestCase;

class OrganicDiscoveryTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function html(string $page): DOMXPath
    {
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$page, LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($doc);
    }

    public function test_unpublished_campaign_results_are_unavailable_and_absent_from_public_content(): void
    {
        $slug = 'google-ads-small-budget-test';
        $this->assertNull(HelpArticles::find($slug));

        foreach (['https://sitetospend.com', 'https://realpropertyads.com'] as $host) {
            $this->get($host.'/blog/'.$slug)->assertNotFound()->assertDontSee('A$3.95');
            $this->get($host.'/sitemap.xml')->assertOk()->assertDontSee($slug);
        }

        foreach (['/', '/about', '/google-ads-management', '/blog'] as $path) {
            $this->get('https://sitetospend.com'.$path)->assertOk()
                ->assertDontSee($slug)->assertDontSee('A$3.95')->assertDontSee('our seven-day Search test');
        }
        foreach (HelpArticles::all() as $guide) {
            $this->assertStringNotContainsString($slug, $guide['content']);
        }
        foreach (['llms.txt', 'llms-full.txt'] as $file) {
            $export = file_get_contents(public_path($file));
            $this->assertStringNotContainsString($slug, $export);
            $this->assertStringNotContainsString('A$3.95', $export);
        }
    }

    public function test_the_generator_is_the_verified_homepage_only_on_the_flagship_domain(): void
    {
        $home = $this->get('https://sitetospend.com/')->assertOk();
        $dom = $this->html($home->getContent());
        $this->assertStringContainsString('Free Google Ads Generator', $dom->evaluate('string(//title)'));
        $this->assertSame(1, $dom->query('//head/meta[@name="msvalidate.01"]')->length);
        foreach (['https://realpropertyads.com/', 'https://sitetospend.com/pricing', 'https://'.config('tenants.forge_domain').'/'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('msvalidate.01');
        }
    }

    public function test_every_guide_connects_to_the_preview_without_a_registration_wall(): void
    {
        $summary = file_get_contents(public_path('llms-full.txt'));
        $paths = ['/blog'];
        foreach (HelpArticles::index() as $article) {
            $path = '/blog/'.$article['slug'];
            $this->assertStringContainsString('](https://sitetospend.com'.$path.')', $summary);
            $paths[] = $path;
        }
        foreach ($paths as $path) {
            $dom = $this->html($this->get('https://sitetospend.com'.$path)->assertOk()->getContent());
            $this->assertNotEmpty($dom->evaluate('normalize-space(//main//a[@href="/#build-my-ads"])'), $path);
            $this->assertSame(0, $dom->query('//*[@id="app"]//a[@href="/register"]')->length, $path);
        }
    }

    public function test_moved_guides_have_one_indexable_destination_and_links_point_to_it(): void
    {
        $host = 'https://realpropertyads.com';
        $links = $this->html($this->get($host.'/blog')->assertOk()->getContent());
        foreach (PublicSeo::guideRedirects(Request::create($host.'/blog')) as $path => $url) {
            $this->assertSame(1, $links->query("//main//a[@href='{$url}']")->length, $path);
            $this->get($host.$path.'?msclkid=campaign&token=private')
                ->assertStatus(301)->assertRedirect($url.'?msclkid=campaign');
            $this->get($url)->assertOk()->assertHeaderMissing('X-Robots-Tag');
        }
    }

    public function test_the_how_to_schema_names_the_same_steps_as_the_visible_page(): void
    {
        $response = $this->get('https://sitetospend.com/how-it-works')->assertOk();
        $dom = $this->html($response->getContent());
        $props = $response->viewData('page')['props'];
        $this->assertCount(3, $props['meta']['schema'][0]['step']);
        foreach ($props['meta']['schema'][0]['step'] as $i => $step) {
            $id = 'step-'.($i + 1);
            $this->assertSame('https://sitetospend.com/how-it-works#'.$id, $step['url']);
            $this->assertSame($step['name'], $dom->evaluate("string(//*[@id='{$id}']/h2)"));
            $this->assertSame($step['text'], $props['publicContent']['sections'][$i]['body']);
        }
    }
}
