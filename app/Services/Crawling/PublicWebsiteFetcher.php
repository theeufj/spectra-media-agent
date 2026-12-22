<?php

namespace App\Services\Crawling;

use App\Rules\SafePublicUrl;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Validate every hop, then pin the connection to that validated DNS answer. */
class PublicWebsiteFetcher
{
    public const AGENT_PAGE_LIMIT = 2_000_000;

    public function get(string $url): Response
    {
        return $this->fetch($url, 'Mozilla/5.0 (compatible; SiteToSpend/1.0)', 30, 10);
    }

    /** Interactive lookups share one time budget across redirect hops. */
    public function getForInsights(string $url, float $seconds): Response
    {
        return $this->fetch($url, 'Mozilla/5.0 (compatible; SiteToSpend/1.0)', min(8.0, $seconds), 3, true);
    }

    /** Website ownership must be proven on the exact original HTTPS origin. */
    public function getWithoutRedirects(string $url): Response
    {
        return $this->fetch($url, 'SiteToSpend-Verification/1.0', 8, 3, true, false);
    }

    /** A preliminary desktop crawl check; Google uses its own network and IPs. */
    public function getForAd(string $url): Response
    {
        return $this->fetch($url, 'AdsBot-Google (+http://www.google.com/adsbot.html)', 12, 5, true);
    }

    /** A hire approves one public page. Do not follow a redirect to another page. */
    public function getForAgent(string $url): Response
    {
        return $this->fetch($url, 'Mozilla/5.0 (compatible; SiteToSpend/1.0)', 15, 5, boundTotal: true, singlePage: true);
    }

    private function fetch(string $url, string $userAgent, float $timeout, float $connectTimeout, bool $boundTotal = false, bool $followRedirects = true, bool $singlePage = false): Response
    {
        $limit = $singlePage ? self::AGENT_PAGE_LIMIT : 10_000_000;
        $deadline = microtime(true) + $timeout;
        for ($hop = 0; $hop < 6; $hop++) {
            $addresses = $this->addresses($url);
            $host = parse_url($url, PHP_URL_HOST);
            $port = parse_url($url, PHP_URL_PORT) ?: (str_starts_with(strtolower($url), 'https:') ? 443 : 80);
            $address = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];
            $remaining = $boundTotal ? $deadline - microtime(true) : $timeout;
            if ($remaining <= 0) {
                throw new \RuntimeException('Destination check timed out while following redirects.');
            }
            $headers = ['User-Agent' => $userAgent, 'Accept-Encoding' => 'identity'];
            // Inspecting our own markup must never create a visitor in the signup funnel.
            // Re-evaluate the host on every redirect. A prefetch does not execute scripts.
            if (in_array(strtolower($host), ['sitetospend.com', 'www.sitetospend.com'], true)) {
                $headers['Purpose'] = 'prefetch';
            }
            $response = Http::withHeaders($headers)
                ->timeout($remaining)->connectTimeout(min($connectTimeout, $remaining))->withOptions([
                    'allow_redirects' => false,
                    'proxy' => '',
                    'decode_content' => false,
                    'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"]],
                    'on_headers' => function ($response) use ($limit) {
                        if ((int) $response->getHeaderLine('Content-Length') > $limit) {
                            throw new \RuntimeException('Website response exceeds the crawl limit.');
                        }
                    },
                    'progress' => function ($total, $downloaded) use ($limit) {
                        if ($downloaded > $limit) {
                            throw new \RuntimeException('Website response exceeds the crawl limit.');
                        }
                    },
                ])->get($url);
            if (! $followRedirects || ! in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $location = $response->header('Location');
            if (! $location) {
                throw new \RuntimeException('Website returned a redirect without a destination.');
            }
            $from = new Uri($url);
            $to = UriResolver::resolve($from, new Uri($location));
            // Permit HTTPS upgrades and a canonical trailing slash, keeping the
            // host, query and actual path fixed. Recheck DNS on the next hop.
            if ($singlePage && ($from->getHost() !== $to->getHost()
                || $from->getPort() !== $to->getPort()
                || ($from->getScheme() !== $to->getScheme() && $to->getScheme() !== 'https')
                || $from->getQuery() !== $to->getQuery()
                || rtrim($from->getPath(), '/') !== rtrim($to->getPath(), '/'))) {
                throw new OutsidePageRedirect('Redirect outside the approved page.');
            }
            $url = (string) $to;
        }
        throw new \RuntimeException('Website exceeded the redirect limit.');
    }

    /** @return non-empty-list<string> */
    protected function addresses(string $url): array
    {
        $addresses = SafePublicUrl::publicAddresses($url);
        if ($addresses === []) {
            throw new \InvalidArgumentException('Crawler may only fetch public HTTP(S) websites on ports 80 and 443.');
        }

        return $addresses;
    }
}
