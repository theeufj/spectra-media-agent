<?php

namespace Tests\Feature;

use App\Support\HelpArticles;
use App\Support\PublicContentModifiedAt;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\LegacyTestCase;

class PublicContentDiscoveryTest extends LegacyTestCase
{
    use DatabaseTransactions;

    private function document(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    public function test_blog_pagination_exposes_articles_and_following_pages_without_javascript(): void
    {
        $html = $this->get('/blog?page=2')->assertOk()->getContent();
        $dom = $this->document($html);

        $this->assertSame(1, $dom->query('//*[@id="app"]//h1')->length);
        $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//a[@href="/blog?page=3"]')->length);
        $this->assertSame(9, $dom->query('//*[@id="app"]//main//article')->length);
        $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//a[@href="/blog/why-your-google-ads-stop-working"]')->length);
        $this->assertSame('https://sitetospend.com/blog?page=2', $dom->evaluate('string(//link[@rel="canonical"]/@href)'));
    }

    public function test_every_guide_is_linked_directly_on_the_first_page_before_and_after_hydration(): void
    {
        $response = $this->get('https://sitetospend.com/blog')->assertOk();
        $dom = $this->document($response->getContent());
        $props = $response->viewData('page')['props'];
        $links = array_column([...$props['articles'], ...$props['moreGuides']], 'href');
        $this->assertCount(count(HelpArticles::index()), $links);
        foreach (HelpArticles::index() as $guide) {
            $path = '/blog/'.$guide['slug'];
            $this->assertContains($path, $links);
            $this->assertSame(1, $dom->query("//main//a[@href='{$path}']")->length, $path);
        }
        foreach (['page=2', 'category=Google+Ads'] as $query) {
            $this->get('https://sitetospend.com/blog?'.$query)->assertOk()->assertDontSee('More advertising guides');
        }
    }

    public function test_links_to_the_moved_guide_go_directly_to_its_publisher(): void
    {
        $url = 'https://sitetospend.com/blog/understanding-roas';
        foreach (['', '?page=2', '/what-is-smart-bidding', '/how-conversion-tracking-works'] as $suffix) {
            $response = $this->get('https://realpropertyads.com/blog'.$suffix)->assertOk();
            $dom = $this->document($response->getContent());
            $this->assertGreaterThan(0, $dom->query("//main//a[@href='{$url}']")->length, $suffix);
            $this->assertSame(0, $dom->query('//main//a[@href="/blog/understanding-roas"]')->length, $suffix);
        }
    }

    public function test_the_sitemap_uses_editorial_dates_when_the_release_has_no_history(): void
    {
        $this->mock(PublicContentModifiedAt::class, fn ($mock) => $mock->shouldReceive('forSources')->andReturnNull());
        DB::table('plans')->where('slug', 'starter')->update(['updated_at' => '2026-11-20 00:00:00']);
        $xml = simplexml_load_string($this->get('https://sitetospend.com/sitemap.xml')->assertOk()->getContent());
        $dates = [];
        foreach ($xml->url as $url) {
            $dates[(string) $url->loc] = (string) $url->lastmod;
        }
        foreach (['/', '/features', '/google-ads-management', '/blog', '/blog/what-is-smart-bidding'] as $path) {
            $this->assertNotEmpty($dates['https://sitetospend.com'.$path], $path);
        }
        $this->assertSame(HelpArticles::find('what-is-smart-bidding')['modified'], $dates['https://sitetospend.com/blog/what-is-smart-bidding']);
        $this->assertSame('2026-12-22', $dates['https://sitetospend.com/privacy-policy']);
        $this->assertSame('', $dates['https://sitetospend.com/terms-of-service']);
    }

    public function test_category_and_page_are_normalised_for_the_rendered_listing(): void
    {
        $response = $this->get('/blog?page=999&category=Unknown')->assertOk();
        $props = $response->viewData('page')['props'];

        $this->assertSame(3, $props['pagination']['current_page']);
        $this->assertNull($props['activeCategory']);
        $this->assertSame('https://sitetospend.com/blog?page=3', $props['meta']['canonical']);
        $this->assertSame(array_column(array_slice(HelpArticles::index(), 18), 'slug'), array_column($props['articles'], 'slug'));
    }

    public function test_article_serves_the_same_body_and_relevant_links_before_javascript(): void
    {
        $html = $this->get('/blog/how-conversion-tracking-works')->assertOk()->getContent();
        $dom = $this->document($html);

        $this->assertSame(1, $dom->query('//*[@id="app"]//h1')->length);
        $this->assertStringContainsString('quote_request_success', $dom->query('//*[@id="app"]//article')->item(0)->textContent);
        $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//a[@href="/google-ads-management"]')->length);
        $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//aside//a[@href="/blog/what-is-smart-bidding"]')->length);
        $this->assertStringContainsString('Hypothetical', $dom->query('//*[@id="app"]//article')->item(0)->textContent);
    }

    public function test_commercial_pages_have_unique_server_visible_copy_and_the_configured_setup_price(): void
    {
        config(['services.stripe.setup_fee_usd_cents' => 123456]);
        $headings = [];
        foreach (['/google-ads-management', '/ai-ads-management', '/google-ads-setup'] as $url) {
            $dom = $this->document($this->get(($url === '/google-ads-setup' ? 'https://realpropertyads.com' : 'https://sitetospend.com').$url)->assertOk()->getContent());
            $this->assertSame(1, $dom->query('//*[@id="app"]//h1')->length);
            $this->assertGreaterThanOrEqual(5, $dom->query('//*[@id="app"]//main//article/h2')->length);
            $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//a[@href="/blog/how-conversion-tracking-works"]')->length);
            $headings[] = $dom->query('//*[@id="app"]//h1')->item(0)->textContent;
            if ($url === '/google-ads-setup') {
                $this->assertStringContainsString('US$1,234.56', $headings[2]);
                $this->assertStringContainsString('handed over paused', $dom->query('//*[@id="app"]//main//article')->item(0)->textContent);
            }
        }
        $this->assertCount(3, array_unique($headings));
    }

    public function test_authored_guide_links_point_to_existing_guides(): void
    {
        foreach (HelpArticles::all() as $article) {
            preg_match_all('#href="(/blog/([^"]+))"#', $article['content'], $matches);
            foreach ($matches[2] as $slug) {
                $this->assertNotNull(HelpArticles::find($slug), $article['slug'].' links to a missing guide: '.$slug);
            }
        }
    }

    public function test_every_guide_has_a_readable_body_and_valid_search_metadata(): void
    {
        foreach (HelpArticles::all() as $article) {
            $response = $this->get('/blog/'.$article['slug'])->assertOk();
            $dom = $this->document($response->getContent());
            $props = $response->viewData('page')['props'];
            $this->assertSame(1, $dom->query('//*[@id="app"]//h1')->length, $article['slug']);
            $this->assertSame($article['title'], $dom->evaluate('string(//*[@id="app"]//h1)'));
            $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//main//article//ol | //*[@id="app"]//main//article//ul')->length);
            $this->assertGreaterThan(0, $dom->query('//*[@id="app"]//main//article//a[starts-with(@href, "/blog/")]')->length);
            $this->assertLessThanOrEqual(60, mb_strlen($props['meta']['title']), $article['slug']);
            $this->assertLessThanOrEqual(155, mb_strlen($props['meta']['description']), $article['slug']);
            $this->assertSame('https://sitetospend.com/blog/'.$article['slug'], $props['meta']['canonical']);
        }
    }

    public function test_invitation_only_home_explains_google_access_and_links_to_the_public_disclosures_without_javascript(): void
    {
        config(['agent_work.enabled' => true]);
        $home = $this->get('https://sitetospend.com/')->assertOk()->assertDontSee('googletagmanager.com');
        $dom = $this->document($home->getContent());
        $main = $dom->query('//*[@id="app"]//main')->item(0);
        $this->assertNotNull($main);
        $this->assertStringContainsString('SiteToSpend', $main->textContent);
        $this->assertStringContainsString('read-only', $main->textContent);
        $this->assertSame(1, $dom->query('//main//a[@href="https://sitetospend.com/privacy-policy"]')->length);
        $this->assertSame(0, $dom->query('//main//a[contains(@href,"/register")]')->length);

        $privacy = $this->document($this->get('https://sitetospend.com/privacy-policy')->assertOk()->getContent());
        $this->assertSame(1, $privacy->query('//article//*[@id="google-data"]')->length);
        $copy = $privacy->query('//article')->item(0)->textContent;
        foreach (['analytics.readonly', 'webmasters.readonly', 'tagmanager.readonly', 'Manage tool access',
            'Confirm removal', 'Limited Use', 'support@sitetospend.com'] as $disclosure) {
            $this->assertStringContainsString($disclosure, $copy);
        }
    }

    public function test_legal_pages_serve_existing_contract_copy_before_javascript(): void
    {
        foreach (['/terms-of-service' => 'terms', '/privacy-policy' => 'privacy'] as $url => $source) {
            $dom = $this->document($this->get($url)->assertOk()->getContent());
            $this->assertSame(1, $dom->query('//*[@id="app"]//h1')->length);
            $this->assertStringContainsString('Contact Us', $dom->query('//*[@id="app"]//article')->item(0)->textContent);
            $this->assertStringContainsString('Last updated:', file_get_contents(resource_path('legal/'.$source.'.html')));
        }
    }
}
