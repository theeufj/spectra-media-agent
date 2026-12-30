<?php

namespace App\Services\AgentWork\Pages;

use App\Jobs\DiscoverNavigationUrls;
use App\Rules\SafePublicUrl;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Crawling\PublicWebsiteFetcher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Symfony\Component\DomCrawler\Crawler;

/** A validated HTML response. The default fetch is always source-only. */
final readonly class PublicPage
{
    private function __construct(public string $html, public string $url, public string $robots) {}

    public static function rules(): array
    {
        return ['bail', 'required', 'string', 'max:2048', 'url:http,https', new SafePublicUrl];
    }

    public static function fetch(string $url, string $label = 'page'): self
    {
        try {
            $response = app(PublicWebsiteFetcher::class)->getForAgent($url);
        } catch (\InvalidArgumentException) {
            throw new WorkUnavailable('page_scope', "Check the approved {$label} address. Use its final public URL after any redirects.");
        } catch (ConnectionException) {
            throw new WorkUnavailable('page_unavailable', "Could not reach the {$label}. Try again later.", temporaryRead: true);
        } catch (\RuntimeException) {
            throw new WorkUnavailable('page_unavailable', "Could not read the {$label}. Check its public address and try again.");
        }

        return self::fromResponse($response, $url, $label);
    }

    public static function fromResponse(Response $response, string $url, string $label = 'page'): self
    {
        if (! $response->ok()) {
            throw new WorkUnavailable('page_unavailable', "The {$label} returned HTTP {$response->status()}. Check the URL and retry.",
                temporaryRead: in_array($response->status(), [502, 503, 504], true) && $response->header('Retry-After') === '');
        }

        $html = $response->body();
        $type = strtolower(trim(explode(';', $response->header('Content-Type'))[0]));
        if (! in_array($type, ['', 'text/html', 'application/xhtml+xml'], true)) {
            throw new WorkUnavailable('page_unreadable', "The {$label} did not return usable public HTML. Check for an access challenge or a file download.");
        }

        return self::fromHtml($html, (string) ($response->effectiveUri() ?? $url), $response->header('X-Robots-Tag'), $label);
    }

    public static function fromHtml(string $html, string $url, string $robots = '', string $label = 'page'): self
    {
        if (strlen($html) > PublicWebsiteFetcher::AGENT_PAGE_LIMIT || str_contains($html, "\0")
            || ! preg_match('/<[a-z][^>]*>/i', $html) || DiscoverNavigationUrls::looksBlocked($html)) {
            throw new WorkUnavailable('page_unreadable', "The {$label} did not return usable public HTML. Check for an access challenge or a file download.");
        }

        return new self($html, $url, $robots);
    }

    /** Empty JavaScript shells are not evidence of missing page content. */
    public function readableDocument(): Crawler
    {
        $document = new Crawler($this->html);
        foreach ($document->filter('script, style, noscript, template, svg') as $node) {
            $node->parentNode?->removeChild($node);
        }
        if ($document->filter('body')->text('') === '') {
            throw new WorkUnavailable('page_unreadable', 'No readable page content was available. Choose a public page that serves content without running JavaScript.');
        }

        return $document;
    }
}
