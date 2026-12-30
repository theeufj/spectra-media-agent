<?php

namespace Tests\Feature;

use App\Models\LearnArticle;
use App\Models\User;
use App\Services\Commercial\Website;
use App\Services\Learn\HubEditorial;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Request;
use Tests\TestCase;

class CommercialWebsiteTest extends TestCase
{
    use DatabaseTransactions;

    private const ORIGIN = 'https://sitetospend.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::fake();
    }

    public function test_guests_can_reach_every_service_and_agent_without_javascript_or_access_to_the_portal(): void
    {
        $home = $this->publicPage('/', 'Agents/Discover', 'WebSite');
        foreach (['/login', '/privacy-policy', '/learn', '/services', '/meet-our-agents', '/book-a-consultation'] as $path) {
            $this->assertLink($home, $path);
        }
        foreach (['invitation only', 'read-only', 'Google Analytics', 'Search Console', 'Tag Manager'] as $text) {
            $this->assertStringContainsString($text, $home->evaluate('string(//main)'));
        }

        $listing = $this->publicPage('/services', 'Commercial/Services', 'CollectionPage');
        $agents = $this->publicPage('/meet-our-agents', 'Commercial/Agents', 'CollectionPage');
        $this->assertCount(11, $agents->query('//main//h3'));
        $this->assertStringContainsString('Marketing Manager', $agents->evaluate('string(//main)'));
        $this->assertCount(7, Website::SERVICES);
        $this->assertEqualsCanonicalizing(LearnArticle::where('section', 'service-faqs')->pluck('slug')->all(), array_keys(Website::SERVICES));
        foreach (Website::SERVICES as $slug => $service) {
            $path = '/services/'.$slug;
            $this->assertLink($home, $path);
            $this->assertLink($listing, $path);
            $detail = $this->publicPage($path, 'Commercial/Service', 'Service');
            $this->assertStringContainsString($service['example'], $detail->evaluate('string(//main)'));
            $this->assertLink($detail, '/book-a-consultation?service='.$slug);
            foreach ($service['related'] as $related) {
                $this->assertArrayHasKey($related, Website::SERVICES);
                $this->assertLink($detail, '/services/'.$related);
            }
        }
        $this->get(self::ORIGIN.'/services/unknown')->assertNotFound();
        $this->get(self::ORIGIN.'/register')->assertNotFound();
        $this->get(self::ORIGIN.'/dashboard')->assertRedirect(self::ORIGIN.'/login');
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_consultation_links_only_preselect_known_services_and_keep_a_single_canonical_url(): void
    {
        $path = '/book-a-consultation';
        $this->assertLink($this->publicPage($path, 'Commercial/Consultation', 'ContactPage'), 'mailto:support@sitetospend.com');
        foreach (array_keys(Website::SERVICES) as $slug) {
            $this->get(self::ORIGIN.$path.'?service='.$slug)->assertOk()->assertInertia(fn (Assert $page) => $page
                ->where('interest', $slug)->where('meta.canonical', self::ORIGIN.$path));
        }
        foreach (['', '?service=unknown', '?service[]=paid-advertising'] as $query) {
            $this->get(self::ORIGIN.$path.$query)->assertOk()->assertInertia(fn (Assert $page) => $page->where('interest', ''));
        }
    }

    public function test_services_follow_the_live_faq_revision_without_exposing_drafts_or_linking_to_withdrawn_pages(): void
    {
        $article = LearnArticle::where('section', 'service-faqs')->where('slug', 'paid-advertising')->sole();
        $editor = app(HubEditorial::class);
        $servicePath = '/services/'.$article->slug;
        $path = self::ORIGIN.$servicePath;
        $editor->update($article, ['action' => 'publish', 'version' => $article->version]);
        $draft = $article->published;
        $answer = $draft['sections'][0][1];
        $revision = 'Review the revised budget with your team before changing any campaigns.';
        $draft['sections'][0][1] = $revision;
        $editor->update($article, ['action' => 'save', 'draft' => $draft, 'version' => $article->version]);
        $live = $this->html($this->get($path)->assertOk()->assertDontSee($revision));
        $this->assertLink($live, $article->path());
        $faq = $this->get(self::ORIGIN.$article->path())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('servicePage.url', $servicePath)->has('websiteServices', 7));
        $this->assertLink($this->html($faq), $servicePath);
        $this->assertStringContainsString($answer, $live->evaluate('string(//main)'));

        $editor->update($article, ['action' => 'publish', 'version' => $article->version]);
        $updated = $this->html($this->get($path)->assertOk());
        $this->assertStringContainsString($revision, $updated->evaluate('string(//main)'));
        $editor->update($article, ['action' => 'withdraw', 'version' => $article->version]);
        $this->get($path)->assertOk()->assertDontSee($revision)->assertDontSee('href="'.$article->path().'"', false)
            ->assertInertia(fn (Assert $page) => $page->where('service.faqs', [])->where('service.faqUrl', null));
    }

    public function test_only_canonical_public_urls_are_advertised_and_other_tenants_cannot_serve_the_pages(): void
    {
        $sitemap = $this->get(self::ORIGIN.'/sitemap.xml')->assertOk()->getContent();
        $paths = ['/services', '/meet-our-agents', '/book-a-consultation'];
        foreach (array_keys(Website::SERVICES) as $slug) {
            $paths[] = '/services/'.$slug;
        }
        foreach ($paths as $path) {
            $this->assertSame(1, substr_count($sitemap, '<loc>'.self::ORIGIN.$path.'</loc>'), $path);
            $this->get('https://realpropertyads.com'.$path)->assertNotFound();
        }
        foreach (['?service=', '/login', '/dashboard', '/register'] as $private) {
            $this->assertStringNotContainsString($private, $sitemap);
        }
        $this->get('https://realpropertyads.com/')->assertOk()->assertInertia(fn (Assert $page) => $page->missing('commercial'));
    }

    public function test_replay_stays_off_consultation_and_signed_in_pages_and_the_workspace_home_is_preserved(): void
    {
        // Laravel resets the middleware after a test, but Symfony keeps the production host list.
        $this->beforeApplicationDestroyed(fn () => Request::setTrustedHosts([]));
        $this->app->detectEnvironment(fn () => 'production');
        config(['services.portal_analytics.clarity_project_id' => 'abc123demo']);
        $this->get(self::ORIGIN.'/')->assertOk()->assertSee('window.portalClarityId', false);
        foreach (Website::paths() as $path) {
            $this->get(self::ORIGIN.$path)->assertOk()->assertDontSee('window.portalClarityId', false)
                ->assertSee('name="csrf-token"', false);
        }
        $this->actingAs(User::factory()->create())->get(self::ORIGIN.'/')->assertOk()
            ->assertDontSee('window.portalClarityId', false)->assertInertia(fn (Assert $page) => $page
            ->component('Agents/Discover')->where('inviteOnly', true)->missing('commercial')->missing('services'));
        $this->get(self::ORIGIN.'/meet-our-agents')->assertOk()->assertDontSee('window.portalClarityId', false)
            ->assertSee('href="'.self::ORIGIN.'/dashboard"', false);
    }

    private function publicPage(string $path, string $component, string $type): DOMXPath
    {
        $canonical = self::ORIGIN.rtrim($path, '/');
        $response = $this->get(self::ORIGIN.$path.'?utm_source=test')->assertOk()->assertHeaderMissing('X-Robots-Tag')
            ->assertInertia(fn (Assert $page) => $page->component($component)->where('commercial', true)->where('inviteOnly', true));
        $html = $this->html($response);
        $this->assertCount(1, $html->query('//body//h1'));
        $this->assertSame($response->inertiaProps('heading'), trim($html->evaluate('string(//main//h1)')));
        $this->assertSame($response->inertiaProps('intro'), $html->evaluate('string(//meta[@name="description"]/@content)'));
        $this->assertSame($canonical, $html->evaluate('string(//link[@rel="canonical"]/@href)'));
        $this->assertSame($canonical, $html->evaluate('string(//meta[@property="og:url"]/@content)'));
        $this->assertStringNotContainsString('noindex', $html->evaluate('string(//meta[@name="robots"]/@content)'));
        $schema = json_decode($html->evaluate('string(//script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($type, $schema['@type']);
        $this->assertSame($canonical, $schema['url']);

        return $html;
    }

    private function html(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);

        return new DOMXPath($document);
    }

    private function assertLink(DOMXPath $html, string $path): void
    {
        $this->assertGreaterThan(0, $html->query("//body//a[@href='{$path}' or @href='".self::ORIGIN.$path."']")->length, $path);
    }
}
