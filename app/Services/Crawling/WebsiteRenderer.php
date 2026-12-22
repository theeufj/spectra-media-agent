<?php

namespace App\Services\Crawling;

use Illuminate\Support\Facades\Http;

/** Untrusted JavaScript runs only in the isolated renderer, never in a queue worker. */
class WebsiteRenderer
{
    public function __construct(private PublicWebsiteFetcher $fetcher) {}

    public function html(string $url): string
    {
        if (! config('browsershot.renderer_url')) {
            return $this->fetcher->get($url)->throw()->body();
        }

        return $this->render($url, 'html');
    }

    public function screenshot(string $url): string
    {
        return $this->render($url, 'screenshot');
    }

    /** Agent checks must never fall back to the unconstrained legacy renderer. */
    public function agentHtml(string $url): string
    {
        $html = $this->render($url, 'agent_html');
        if (strlen($html) > PublicWebsiteFetcher::AGENT_PAGE_LIMIT) {
            throw new \RuntimeException('Rendered page exceeds the limit.');
        }

        return $html;
    }

    public function tagJourney(string $url, array $settings): array
    {
        $journey = array_intersect_key($settings, array_flip([
            'event_name', 'container_id', 'destination', 'required_fields', 'value_cents',
        ]));
        $result = $this->request($url, 'tag_journey', ['journey' => $journey]);
        if (! is_array($result)) {
            throw new \RuntimeException('Invalid tag renderer response.');
        }

        return $result;
    }

    private function render(string $url, string $action): string
    {
        $result = $this->request($url, $action);
        if (! is_string($result)) {
            throw new \RuntimeException('Invalid website renderer response.');
        }

        return $result;
    }

    private function request(string $url, string $action, array $options = []): mixed
    {
        $endpoint = config('browsershot.renderer_url');
        $token = config('browsershot.renderer_token');
        if (! $endpoint || ! $token) {
            throw new \RuntimeException('The isolated website renderer is not configured.');
        }
        if (! \App\Rules\SafePublicUrl::isSafe($url)) {
            throw new \InvalidArgumentException('The website must resolve to a public address.');
        }
        $agent = in_array($action, ['agent_html', 'tag_journey'], true);
        $response = Http::withToken($token)->timeout($agent ? 32 : 130)->withOptions(['allow_redirects' => false])
            ->post(rtrim($endpoint, '/').'/render', compact('url', 'action') + $options);
        if (! $agent) {
            return $response->throw()->json('result');
        }
        if (! $response->successful()) {
            throw new \RuntimeException('The isolated renderer could not complete the check.');
        }

        return $response->json('result');
    }
}
