<?php

namespace Tests\Feature;

use App\Models\LearnArticle;
use App\Services\Learn\HubEditorial;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class KnowledgeHubDiscoveryTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    public function test_every_published_article_is_within_three_links_of_the_homepage_without_javascript(): void
    {
        $this->withoutVite();
        Http::fake();

        // The live Hub also has an editor-created guide beyond the launch catalogue.
        $guide = LearnArticle::live()->where('section', 'how-to')->firstOrFail()->replicate();
        $guide->forceFill(['slug' => 'review-an-agent-recommendation', 'published' => [
            ...$guide->published, 'title' => 'How to check an agent’s recommendation',
        ]])->save();
        $editor = app(HubEditorial::class);
        foreach (LearnArticle::where('section', 'service-faqs')->get() as $category) {
            $editor->update($category, ['action' => 'publish', 'version' => $category->version]);
        }
        LearnArticle::create(['section' => 'how-to', 'slug' => 'private-guide', 'topic' => $guide->topic,
            'draft' => [...$guide->published, 'title' => 'Private guide title']]);

        $expected = LearnArticle::live()->get()->map->path()->all();
        $this->assertCount(163, $expected);

        // Only follow actual anchor tags. Embedded Inertia properties do not count as links.
        $home = $this->links('/');
        $this->assertArrayHasKey('/learn', $home);
        $hub = $this->links('/learn');
        $reachable = $hub;
        for ($page = 2; $page <= 14; $page++) {
            $path = '/learn?page='.$page;
            $this->assertArrayHasKey($path, $hub);
            $this->assertContains((string) $page, $hub[$path]);
            $reachable += $this->links($path);
        }

        $articles = preg_grep('~^/learn/[^/]+/[^/]+$~D', array_keys($reachable));
        $this->assertEqualsCanonicalizing($expected, $articles);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    private function links(string $path): array
    {
        $response = $this->get(self::ORIGIN.$path)->assertOk()->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('private-guide')->assertDontSee('Private guide title');
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $html = new DOMXPath($document);
        $this->assertSame(self::ORIGIN.rtrim($path, '/'), $html->evaluate('string(//head/link[@rel="canonical"]/@href)'));
        $this->assertStringNotContainsString('noindex', $html->evaluate('string(//head/meta[@name="robots"]/@content)'));

        $links = [];
        foreach ($html->query('//body//a[@href and not(contains(@rel, "nofollow"))]') as $link) {
            if (! $link instanceof DOMElement) {
                continue;
            }
            $href = $link->getAttribute('href');
            $url = str_starts_with($href, self::ORIGIN.'/') ? substr($href, strlen(self::ORIGIN)) : $href;
            $links[$url][] = trim($link->textContent);
        }

        return $links;
    }
}
