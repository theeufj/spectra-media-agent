<?php

namespace Tests\Feature;

use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\Profitability\RivalWebsiteEvidence;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Response;
use Tests\TestCase;

class RivalWebsiteEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private function page(string $html, string $url = 'https://www.example.org/', int $status = 200, string $type = 'text/html'): Response
    {
        $response = new Response(new PsrResponse($status, ['Content-Type' => $type], $html));
        $response->transferStats = new TransferStats(new Request('GET', $url));

        return $response;
    }

    public function test_only_matching_offer_words_returned_prioritising_integrations_with_a_bounded_root_fetch(): void
    {
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->once())->method('getForInsights')->with('https://example.org/', 3.0)
            ->willReturn($this->page('<title>Our AI sales software</title><meta name="description" content="Inbox agents">
                <main><p>Works inside Microsoft Outlook.</p><a href="https://other.test/secret">More</a></main>',
                'https://au.example.org/products'));
        $evidence = new RivalWebsiteEvidence($fetcher);
        $this->assertSame(['Outlook', 'sales', 'AI'], $evidence->terms('www.Example.org', 'AI sales agent for Outlook', 8));
    }

    public function test_suggestions_keep_the_checked_canonical_url_without_tracking_values_or_fragments(): void
    {
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->once())->method('getForInsights')
            ->willReturn($this->page('<h1>Bicycle repairs</h1>', 'https://www.example.org/au/?tracking=hidden#fragment'));

        $this->assertSame(['terms' => ['Bicycle', 'repair'], 'url' => 'https://www.example.org/au/'],
            (new RivalWebsiteEvidence($fetcher))->inspect('example.org', 'Bicycle repair', 2));
    }

    public function test_singular_and_plural_spellings_are_matched_without_reusing_a_previous_response(): void
    {
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->exactly(3))->method('getForInsights')->with('https://example.org/', 0.75)
            ->willReturn(
                $this->page('<main><h1>Choose a comfortable mattress</h1></main>'),
                $this->page('<title>New bedroom furniture</title>'),
                $this->page('<meta name="description" content="Trusted accounting software for small companies">'),
            );
        $evidence = new RivalWebsiteEvidence($fetcher);
        $this->assertSame(['Mattresses'], $evidence->terms('example.org', 'Mattresses', 0.75));
        $this->assertSame([], $evidence->terms('example.org', 'Mattresses', 0.75));
        $this->assertSame(['Accounting', 'software'], $evidence->terms('example.org', 'Accounting software', 0.75));
    }

    public function test_scripts_links_hidden_copy_and_footer_words_are_not_evidence(): void
    {
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->once())->method('getForInsights')->willReturn($this->page(
            '<title>Retailers</title><nav><p>Outlook</p></nav><main><script>AI sales agent</script>
            <h1>Creative agentship</h1><p><a href="/sales">View</a> <span hidden>sales</span></p>
            <p aria-hidden="true">Agent</p><p style="display: none">Outlook</p>
            <p>Join us <time>2026</time> for promotions</p></main><footer><p>Outlook</p></footer>'
        ));
        $this->assertSame([], (new RivalWebsiteEvidence($fetcher))->terms('example.org', 'AI sales agent for Outlook 2026', 2));
    }

    public function test_rejects_cross_site_downgrade_non_html_challenge_and_failed_requests(): void
    {
        $html = '<h1>Accounting</h1>';
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->exactly(6))->method('getForInsights')->willReturn(
            $this->page($html, 'https://fakeexample.org/'),
            $this->page($html, 'https://example.org.other.net/'),
            $this->page($html, 'http://example.org/'),
            $this->page($html, status: 403),
            $this->page($html, type: 'application/json'),
            $this->page('<title>Just a moment...</title>'.$html),
        );
        $evidence = new RivalWebsiteEvidence($fetcher);
        for ($i = 0; $i < 6; $i++) {
            $this->assertSame([], $evidence->terms('example.org', 'Accounting', 2));
        }
    }

    public function test_no_fetch_for_unsafe_inputs_or_expired_budget_and_no_exceptions_for_timeouts(): void
    {
        $fetcher = $this->createMock(PublicWebsiteFetcher::class);
        $fetcher->expects($this->once())->method('getForInsights')->with('https://example.org/', 1.0)
            ->willThrowException(new \RuntimeException('Website unavailable'));
        $evidence = new RivalWebsiteEvidence($fetcher);
        foreach (['127.0.0.1', 'https://example.org/', 'example.org/secret', 'example.org@other.net'] as $domain) {
            $this->assertSame([], $evidence->terms($domain, 'Mattresses', 1));
        }
        $this->assertSame([], $evidence->terms('example.org', 'Mattresses', 0));
        $this->assertSame([], $evidence->terms('example.org', 'Mattresses', 1));
    }
}
