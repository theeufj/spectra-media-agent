<?php

namespace Tests\Feature;

use App\Models\LearnArticle;
use App\Services\Learn\HubEditorial;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class KnowledgeHubTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    private const COUNTS = ['faqs' => 100, 'how-to' => 15, 'glossary' => 30, 'use-cases' => 10, 'service-faqs' => 7];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake();
        $editor = app(HubEditorial::class);
        foreach (LearnArticle::where('section', 'service-faqs')->get() as $category) {
            $editor->update($category, ['action' => 'publish', 'version' => $category->version]);
        }
    }

    public function test_the_release_catalogue_has_distinct_public_routes_and_complete_searchable_copy(): void
    {
        $live = LearnArticle::live()->get()->keyBy(fn (LearnArticle $entry) => $entry->path());
        $this->assertCount(array_sum(self::COUNTS), $live);
        foreach (self::COUNTS as $section => $count) {
            $entries = require resource_path("learn/{$section}.php");
            $this->assertCount($count, $entries);
            $this->assertCount($count, array_unique(array_column($entries, 2)));
            foreach ($entries as [$slug, $topic, $title, $summary, $sections]) {
                $path = "/learn/{$section}/{$slug}";
                $this->assertMatchesRegularExpression('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug);
                $this->assertArrayHasKey($topic, LearnArticle::TOPICS);
                $this->assertSame($topic, $live->get($path)?->topic, $path);
                $this->assertEquals(compact('title', 'summary', 'sections'), $live[$path]->published, $path);
                $this->assertNotEmpty($sections, $path);
                $this->assertNotContains('', array_map('trim', [$title, $summary, ...array_merge(...$sections)]), $path);
            }
        }
    }

    public function test_guests_can_discover_every_format_without_javascript_or_starting_agent_work(): void
    {
        $home = $this->html($this->get(self::ORIGIN.'/')->assertOk());
        $this->assertGreaterThan(0, $home->query('//body//a[@href="/learn" or @href="https://sitetospend.com/learn"]')->length);

        $hub = $this->get('/learn')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Learn/Index')->has('sections', 5)->has('topics', 13)
            ->where('pagination.total', array_sum(self::COUNTS))->has('items', 12)->where('signInUrl', '/login'));
        $html = $this->html($hub);
        $this->assertEqualsCanonicalizing(array_keys(self::COUNTS), array_unique(array_column($hub->inertiaProps('items'), 'section')));
        foreach ($hub->inertiaProps('sections') as $section) {
            $path = '/learn/'.$section['key'];
            $this->assertSame($path, $section['url']);
            $this->assertSame(self::COUNTS[$section['key']], $section['count']);
            $this->assertGreaterThan(0, $html->query("//body//a[@href='{$path}']")->length);
            $listing = $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Learn/Index')->where('section', $section['key'])->where('pagination.total', $section['count']));
            $first = $listing->inertiaProps('items.0');
            $this->assertSame($section['key'], $first['section']);
            $this->assertStringContainsString($first['title'], $this->html($listing)->evaluate("string(//body//a[@href='{$first['url']}'])"));
        }
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_each_format_renders_the_public_text_metadata_structured_data_and_related_links(): void
    {
        foreach (['faqs' => 'FAQPage', 'how-to' => 'HowTo', 'glossary' => 'DefinedTerm', 'use-cases' => 'Article'] as $section => $type) {
            $entry = LearnArticle::live()->where('section', $section)->oldest('id')->firstOrFail();
            $copy = $entry->published;
            $response = $this->get($entry->path().'?utm_source=test')->assertOk()->assertHeaderMissing('X-Robots-Tag')
                ->assertInertia(fn (Assert $page) => $page->component('Learn/Show')
                    ->where('article.title', $copy['title'])->where('article.sections', $copy['sections'])
                    ->missing('article.draft')->missing('article.brief')->has('related', 3));
            $dom = $this->html($response);
            $this->assertSame(1, $dom->query('//body//h1')->length);
            $this->assertSame($copy['title'], trim($dom->evaluate('string(//body//h1)')));
            $body = $dom->evaluate('string(//body//main)');
            foreach ([$copy['summary'], ...array_merge(...$copy['sections'])] as $text) {
                $this->assertStringContainsString($text, $body);
            }
            $this->assertSame($copy['title'].' | SiteToSpend', $dom->evaluate('string(//head/title)'));
            $this->assertSame($copy['summary'], $dom->evaluate('string(//head/meta[@name="description"]/@content)'));
            $this->assertSame(self::ORIGIN.$entry->path(), $dom->evaluate('string(//head/link[@rel="canonical"]/@href)'));
            $this->assertStringNotContainsString('noindex', $dom->evaluate('string(//head/meta[@name="robots"]/@content)'));
            $schema = json_decode($dom->evaluate('string(//script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($type, $schema['@type']);
            $this->assertSame(self::ORIGIN.$entry->path(), $schema['url']);
            if ($section === 'how-to') {
                $this->assertSame(array_column($copy['sections'], 1), array_column($schema['step'], 'text'));
            } elseif ($section === 'faqs') {
                $this->assertSame($copy['title'], $schema['mainEntity'][0]['name']);
                $this->assertStringContainsString($copy['summary'], $schema['mainEntity'][0]['acceptedAnswer']['text']);
            }
            $related = $response->inertiaProps('related');
            $this->assertEqualsCanonicalizing(array_diff(array_keys(self::COUNTS), [$section, 'service-faqs']), array_column($related, 'section'));
            foreach ($related as $card) {
                $this->assertGreaterThan(0, $dom->query("//body//a[@href='{$card['url']}']")->length);
            }
        }
    }

    public function test_service_categories_link_to_existing_reading_and_describe_every_visible_answer_in_schema(): void
    {
        $editor = app(HubEditorial::class);
        $categories = LearnArticle::live()->where('section', 'service-faqs')->orderBy('id')->get();
        $this->assertSame([8, 8, 8, 8, 7, 8, 6], $categories->map(fn ($entry) => count($entry->published['sections']))->all());
        $livePaths = LearnArticle::live()->where('section', '!=', 'service-faqs')->get()->map->path()->all();
        $questions = [];
        foreach ($categories as $entry) {
            $this->assertTrue($entry->auto_refresh);
            $this->assertNotNull($entry->review_due_at);
            $copy = $editor->validateCopy($entry->section, $entry->published);
            $this->assertNotEmpty($editor->references($copy));
            $this->assertGreaterThanOrEqual(90, $editor->check($entry, $copy)['score'], $entry->slug);
            $page = $this->get($entry->path())->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component('Learn/Show')->where('article.questionCount', count($copy['sections']))->has('related', 3));
            foreach ($page->inertiaProps('related') as $card) {
                $this->assertContains($card['url'], $livePaths);
            }
            $dom = $this->html($page);
            $schema = json_decode($dom->evaluate('string(//head/script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame('FAQPage', $schema['@type']);
            $this->assertSame(self::ORIGIN.$entry->path(), $schema['url']);
            $this->assertCount(count($copy['sections']), $schema['mainEntity']);
            foreach ($copy['sections'] as $i => [$question, $answer]) {
                $questions[] = $question;
                $this->assertSame(['@type' => 'Question', 'name' => $question,
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]], $schema['mainEntity'][$i]);
                $this->assertSame($question, $dom->evaluate('string(//article/h2['.($i + 1).'])'));
                $this->assertSame($answer, $dom->evaluate('string(//article/p['.($i + 2).'])'));
            }
        }
        $this->assertCount(53, array_unique($questions));
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_service_navigation_and_search_only_show_live_content(): void
    {
        $path = '/learn/service-faqs/agentic-commerce';
        foreach (['/learn', '/learn/faqs'] as $url) {
            $hub = $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->has('serviceFaqs', 7));
            $this->assertSame(1, $this->html($hub)->query("//details//a[@href='{$path}']")->length);
        }
        $this->get('/learn/service-faqs?q=Shopify')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)->where('items.0.url', $path)->where('items.0.questionCount', 8)->has('serviceFaqs', 0));
        $this->get('/learn?topic=commerce&q=checkout')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)->where('items.0.url', $path)->has('serviceFaqs', 0));

        $entry = LearnArticle::where('slug', 'agentic-commerce')->sole();
        $entry->forceFill(['draft' => $entry->published, 'published' => null, 'published_at' => null])->save();
        $this->get($path)->assertNotFound();
        foreach (['/learn', '/learn/faqs', '/learn/service-faqs', '/learn?q=Shopify', '/sitemap.xml'] as $url) {
            $this->get($url)->assertOk()->assertDontSee($path)->assertDontSee($entry->draft['title']);
        }
        LearnArticle::where('slug', 'daily-ad-spend')->update(['published' => null]);
        $this->get('/learn/service-faqs/paid-advertising')->assertOk()->assertDontSee('daily-ad-spend');
    }

    public function test_pagination_keeps_filters_and_only_unfiltered_lists_are_indexable(): void
    {
        $page = $this->get('/learn/faqs?page=2')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pagination.page', 2)->where('pagination.last', 9)->where('pagination.total', 100)
            ->where('pagination.next', '/learn/faqs?page=3')->has('items', 12));
        $dom = $this->html($page);
        $this->assertSame(self::ORIGIN.'/learn/faqs?page=2', $dom->evaluate('string(//head/link[@rel="canonical"]/@href)'));
        $this->assertSame('/learn/faqs?page=3', $dom->evaluate('string(//body//a[@rel="next"]/@href)'));
        $this->assertStringNotContainsString('noindex', $dom->evaluate('string(//head/meta[@name="robots"]/@content)'));

        $filtered = $this->get('/learn?topic=agents&q=%20AI%20%20aGeNtS%20')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('query', 'AI aGeNtS')->where('topic', 'agents')->has('items', 12));
        $this->assertSame('noindex, follow', $this->html($filtered)->evaluate('string(//head/meta[@name="robots"]/@content)'));
        $next = $filtered->inertiaProps('pagination.next');
        $this->assertNotNull($next);
        $more = $this->get($next)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('pagination.page', 2)->where('query', 'AI aGeNtS')->where('topic', 'agents'));
        $this->assertSame(['agents'], array_unique(array_column($more->inertiaProps('items'), 'topic')));
        $this->assertEmpty(array_intersect(array_column($filtered->inertiaProps('items'), 'url'), array_column($more->inertiaProps('items'), 'url')));
    }

    public function test_search_finds_words_in_the_body_and_honours_section_and_topic(): void
    {
        $this->get('/learn?q='.urlencode('How do I connect ChatGPT to Google Analytics?'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.0.slug', 'connect-chatgpt-to-google-analytics'));
        $this->get('/learn/faqs?topic=analytics&q=diagnostic%20confirmation')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.0.slug', 'key-events-versus-users')
                ->where('items.0.topic', 'analytics')->where('items.0.section', 'faqs'));
        $this->get('/learn/faqs?topic=hosting&q=diagnostic%20confirmation')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('items', 0)->where('pagination.total', 0));
        $this->get('/learn?q='.urlencode(str_repeat('a', 120)))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('query', str_repeat('a', 100)));
    }

    public function test_private_briefs_drafts_and_future_publications_stay_out_of_search_and_public_pages(): void
    {
        $current = LearnArticle::live()->where('section', 'faqs')->oldest('id')->firstOrFail();
        $draft = [...$current->published, 'title' => 'Unreleasedkeyword and internal changes'];
        $current->update(['draft' => $draft, 'brief' => 'Secretbriefkeyword']);
        LearnArticle::create(['section' => 'faqs', 'slug' => 'new-draft', 'topic' => 'agents', 'draft' => $draft]);
        $future = $current->replicate()->forceFill(['slug' => 'future-edition', 'published' => $draft, 'published_at' => now()->addDay()]);
        $future->save();

        foreach (['/learn/faqs/new-draft', '/learn/faqs/future-edition'] as $path) {
            $this->get($path)->assertNotFound();
        }
        foreach (['unreleasedkeyword', 'secretbriefkeyword'] as $word) {
            $this->get('/learn?q='.$word)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->has('items', 0)->where('pagination.total', 0));
        }
        foreach (['/learn', '/learn/glossary/ai-agent', $current->path(), '/sitemap.xml'] as $path) {
            $this->get($path)->assertOk()->assertDontSee('Unreleasedkeyword')->assertDontSee('Secretbriefkeyword')
                ->assertDontSee('/learn/faqs/new-draft')->assertDontSee('/learn/faqs/future-edition');
        }
        $this->get($current->path())->assertInertia(fn (Assert $page) => $page->where('article.title', $current->published['title']));
    }

    public function test_sitemap_and_robots_only_advertise_public_canonical_locations(): void
    {
        $this->get('/robots.txt')->assertOk()->assertHeaderContains('Content-Type', 'text/plain')
            ->assertSee('User-agent: *')->assertSee('Sitemap: '.self::ORIGIN.'/sitemap.xml');
        $response = $this->get('/sitemap.xml')->assertOk()->assertHeaderContains('Content-Type', 'application/xml');
        $xml = new DOMDocument;
        $this->assertTrue($xml->loadXML($response->getContent()));
        $locations = [];
        foreach ($xml->getElementsByTagNameNS('http://www.sitemaps.org/schemas/sitemap/0.9', 'loc') as $node) {
            $locations[] = $node->textContent;
        }
        $expected = ['/', '/terms-of-service', '/privacy-policy', '/learn'];
        foreach (array_keys(self::COUNTS) as $section) {
            $expected[] = '/learn/'.$section;
        }
        foreach (LearnArticle::live()->get() as $entry) {
            $expected[] = $entry->path();
        }
        $this->assertEqualsCanonicalizing(array_map(fn ($path) => self::ORIGIN.$path, $expected), $locations);
    }

    public function test_unknown_sections_wrong_slug_paths_and_malformed_filters_are_not_found(): void
    {
        foreach ([
            '/learn/drafts', '/learn/FAQS', '/learn/faqs/what-is-mcp/preview', '/learn/glossary/what-is-mcp',
            '/learn/faqs/WHAT-IS-MCP', '/learn/faqs/what_is_mcp', '/learn/faqs/missing',
            '/learn?topic=missing', '/learn?topic[]=agents', '/learn?q[]=text', '/learn?page[]=2',
            '/learn?page=0', '/learn?page=-1', '/learn?page=01', '/learn?page=0.5', '/learn?page=9999999', '/learn/faqs?page=10',
        ] as $url) {
            $this->get($url)->assertNotFound();
        }
    }

    public function test_empty_search_fields_work_without_javascript_and_normalise_to_the_section(): void
    {
        $response = $this->get('/learn/faqs?q=&topic=')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('topic', null)->where('query', '')->where('pagination.total', self::COUNTS['faqs'])
            ->where('pagination.next', '/learn/faqs?page=2'));
        $html = $this->html($response);
        $this->assertSame(self::ORIGIN.'/learn/faqs', $html->evaluate('string(//head/link[@rel="canonical"]/@href)'));
        $this->assertSame(1, $html->query('//form[.//input[@name="q"] and .//select[@name="topic"]]')->length);
    }

    public function test_editorial_copy_is_plain_text_in_the_document_and_preserved_in_structured_data(): void
    {
        $entry = LearnArticle::live()->where('section', 'glossary')->oldest('id')->firstOrFail();
        $summary = 'A page with a <title> element & a closing </script> tag. Keep “quoted text” visible.';
        $entry->forceFill(['published' => [...$entry->published, 'summary' => $summary]])->save();
        $html = $this->html($this->get($entry->path())->assertOk());
        $this->assertStringContainsString($summary, $html->evaluate('string(//body//article)'));
        $this->assertSame($summary, $html->evaluate('string(//head/meta[@property="og:description"]/@content)'));
        $schema = json_decode($html->evaluate('string(//head/script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($summary, $schema['description']);
    }

    private function html(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }
}
