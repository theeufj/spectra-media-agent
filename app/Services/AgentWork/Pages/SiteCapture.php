<?php

namespace App\Services\AgentWork\Pages;

use App\Models\AgentHire;
use App\Services\AgentWork\SeoAuditor;
use App\Services\AgentWork\TagManager;
use App\Services\AgentWork\WorkUnavailable;
use App\Services\Crawling\OutsidePageRedirect;
use App\Services\Crawling\PublicWebsiteFetcher;
use App\Services\Crawling\WebsiteRenderer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/** One bounded capture per job. Persist observations, never page bodies or browser traces. */
final readonly class SiteCapture
{
    public function __construct(private PublicWebsiteFetcher $fetcher, private WebsiteRenderer $renderer) {}

    public function inspect(AgentHire $hire, string $url): array
    {
        $seo = $hire->role === 'seo_auditor';
        $observed = ['url' => $url, 'mode' => 'Source HTML', 'status' => null, 'links' => [], 'checked_at' => now()->toIso8601String()];
        try {
            $response = $this->fetcher->getForAgent($url);
        } catch (OutsidePageRedirect) {
            return $this->unavailable($observed, 'redirect', 'Unexpected redirect', 'This URL redirects outside its approved page. The destination was not fetched.',
                'Review the redirect, update links to the intended final page and recheck.');
        } catch (ConnectionException|\InvalidArgumentException|\RuntimeException) {
            return $this->unavailable($observed, 'reachability', 'Page unavailable', 'The public page could not be reached safely.',
                'Check public access, DNS and the server response before trying again.');
        }

        $observed['status'] = $response->status();
        if (! $response->ok()) {
            return $this->unavailable($observed, 'reachability', 'Page unavailable', "The destination returned HTTP {$response->status()}.",
                'Check the referring links. Restore the intended page or update the links and retest.');
        }
        try {
            $page = PublicPage::fromResponse($response, $url);
            if ($seo && $hire->settings['rendered']) {
                try {
                    $rendered = PublicPage::fromHtml($this->renderer->agentHtml($page->url), $page->url, $page->robots);
                    $rendered->readableDocument();
                    $page = $rendered;
                    $observed['mode'] = 'Rendered HTML';
                } catch (ConnectionException|RequestException|\RuntimeException|\InvalidArgumentException) {
                    $observed['mode'] = 'Source only · rendering unavailable';
                }
            }
            $observed['links'] = MonitorSettings::links($page, $hire->settings);
            $result = $seo ? app(SeoAuditor::class)->inspectPage($hire, $page) : app(TagManager::class)->inspectPage($hire, $page, $url);
            if ($seo && $hire->settings['rendered']) {
                if ($observed['mode'] !== 'Rendered HTML') {
                    // A source fallback can identify a problem but cannot prove
                    // that the corresponding rendered defect has disappeared.
                    $result['checks'] = array_values(array_intersect($result['checks'], ['google_indexed', 'google_canonical']));
                    $result['issues'][] = [
                        'code' => 'rendering', 'title' => 'Rendered check unavailable', 'severity' => 'warning',
                        'detail' => 'Only the source was available. Previous rendered findings remain unverified.',
                        'recommendation' => 'Check the isolated renderer and run the audit again.',
                    ];
                }
                $result['checks'][] = 'rendering';
            }
            array_push($result['checks'], 'reachability', 'redirect', 'readability');

            return $observed + $result + ['available' => true];
        } catch (WorkUnavailable $e) {
            return $this->unavailable($observed, 'readability', 'Page could not be assessed', $e->getMessage(),
                'Check for a JavaScript shell, access challenge or invalid page response. Retest after the page is readable.');
        }
    }

    private function unavailable(array $observed, string $code, string $title, string $detail, string $recommendation): array
    {
        return array_replace($observed, [
            'mode' => 'Not assessed', 'available' => false, 'checks' => [$code],
            'issues' => [compact('code', 'title', 'detail', 'recommendation') + ['severity' => 'critical']],
        ]);
    }
}
