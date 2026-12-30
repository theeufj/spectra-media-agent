<?php

namespace App\Services\AgentWork\Execution;

use App\Models\Customer;
use App\Rules\SafePublicUrl;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/** Only the operator can bind a host and page. An approval covers one exact published revision. */
final class WordPressPage implements ExecutionChannel
{
    public const INPUT_RULES = [
        'title' => 'sometimes|required|string|max:160',
        'excerpt' => 'sometimes|required|string|max:500',
        'landing_copy' => 'sometimes|required|string|max:1000',
        'cta_label' => 'sometimes|required|string|max:80',
        'cta_path' => 'sometimes|required|string|max:240',
        'experiment_goal' => 'sometimes|required|string|max:240',
        'restore_uuid' => 'sometimes|required|uuid',
    ];

    private const LIMITS = ['title' => 160, 'excerpt' => 500];

    private const RESPONSE_LIMIT = 131072;

    public function prepare(Customer $business, #[\SensitiveParameter] array $binding, array $input): array
    {
        $target = $this->target($business, $binding);
        $landing = (bool) array_diff_key($input, self::LIMITS);
        $changes = $landing ? WordPressLanding::validate($binding, $input) : $this->changes($input);
        $page = $this->read($target, $binding, $landing);
        $preview = [
            'Published WordPress page' => '#'.$target['page_id'].' · '.$page['link'],
            'Last modified (UTC)' => $page['modified_gmt'],
        ];
        if ($landing) {
            $edit = WordPressLanding::plan($business, $target, $page, $changes);

            return ['preview' => $preview + $edit['preview'], 'payload' => $target + [
                // Only the new visible text is copy for the existing marketing plan checks.
                'changes' => array_intersect_key($changes, ['landing_copy' => true, 'cta_label' => true]),
                'experiment' => array_diff_key($changes, ['landing_copy' => true, 'cta_label' => true]),
                'snapshot' => $this->snapshot($business, $target, $page, $changes),
            ]];
        }
        foreach ($changes as $name => $text) {
            $previous = $page[$name];
            if (! is_string($previous) || mb_strlen($previous) > 1000 || $this->hasMarkup($previous)) {
                throw new ExecutionBlocked("This page does not expose a short, plain-text {$name} for review. Check it in WordPress.");
            }
            if ($previous === $text) {
                throw new ExecutionBlocked("The {$name} is unchanged. Only include fields you want to change.");
            }
            $preview["Current {$name}"] = $previous === '' ? '(empty)' : $previous;
            $preview["New {$name}"] = $text;
        }
        $preview['Effect'] = 'Updates the published page immediately. The theme controls where these fields appear.';
        $preview['Undo'] = 'Restore the previous field values shown here in the WordPress editor. Check for later changes first.';

        return ['preview' => $preview, 'payload' => $target + [
            'changes' => $changes, 'snapshot' => $this->snapshot($business, $target, $page, $changes),
        ]];
    }

    public function execute(Customer $business, #[\SensitiveParameter] array $binding, array $payload, \Closure $beforeWrite): array
    {
        $target = $this->target($business, $binding);
        if (($payload['host'] ?? null) !== $target['host'] || ($payload['page_id'] ?? null) !== $target['page_id']
            || ! is_string($payload['snapshot'] ?? null) || ! is_array($payload['changes'] ?? null)
            || ! is_array($payload['experiment'] ?? [])
            || array_diff(array_keys($payload), ['host', 'page_id', 'snapshot', 'changes', 'experiment'])) {
            throw new ExecutionBlocked('The WordPress destination changed. Request a new preview.');
        }
        $landing = isset($payload['experiment']);
        $changes = $landing
            ? WordPressLanding::validate($binding, $payload['changes'] + $payload['experiment'])
            : $this->changes($payload['changes']);
        $page = $this->read($target, $binding, $landing);
        if (! hash_equals($this->snapshot($business, $target, $page, $changes), $payload['snapshot'])) {
            throw new ExecutionBlocked('The page or proposed edit changed after review. Request a new preview.');
        }

        if ($landing) {
            $edit = WordPressLanding::plan($business, $target, $page, $changes);
            $changes = ['content' => $edit['body']];
        }

        // WordPress may ignore conditional headers. Check the approved state above regardless.
        $request = $this->client($target, $binding)->withHeaders([
            'If-Unmodified-Since' => (new DateTimeImmutable($page['modified_gmt'], new DateTimeZone('UTC')))->format(DATE_RFC7231),
        ]);
        $beforeWrite();
        try {
            $response = $request->post($this->endpoint($target).'?_fields=id', $changes);
            if (! $response->ok() || $response->json('id') !== $target['page_id']) {
                throw new RuntimeException;
            }
            $actual = $this->read($target, $binding, $landing);
            if ($actual['link'] !== $page['link'] || $actual['modified_gmt'] < $page['modified_gmt']
                || ($landing && $actual['content'] !== $changes['content'])
                || $actual['title'] !== ($changes['title'] ?? $page['title'])
                || $actual['excerpt'] !== ($changes['excerpt'] ?? $page['excerpt'])) {
                throw new RuntimeException;
            }
        } catch (Throwable) {
            // A request may have reached WordPress. Never retry or expose raw HTTP exceptions and credentials.
            throw new RuntimeException('The WordPress update could not be verified. Check the page and revision history before trying again.');
        }

        return [
            'reference' => 'WordPress page #'.$target['page_id'].' · '.$actual['modified_gmt'].' UTC',
            'summary' => 'Updated and verified the published page’s '.implode(' and ', array_keys($changes)).' in WordPress. Review the public page and clear its cache if needed.',
        ];
    }

    private function target(Customer $business, #[\SensitiveParameter] array $binding): array
    {
        $host = $binding['host'] ?? null;
        $id = $binding['page_id'] ?? null;
        $user = $binding['username'] ?? null;
        $password = $binding['application_password'] ?? null;
        if (! is_string($host) || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! preg_match('/^[a-z0-9.-]+[a-z0-9]$/iD', $host) || ! $this->sameOrigin((string) $business->website, $host)
            || ! is_int($id) || $id < 1
            || ! is_string($user) || trim($user) === '' || strlen($user) > 150 || preg_match('/[:\x00-\x1f\x7f]/', $user)
            || ! is_string($password) || trim($password) === '' || strlen($password) > 256 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
            throw new ExecutionBlocked('Check the WordPress connection, page ID and exact HTTPS business host.');
        }

        return ['host' => strtolower($host), 'page_id' => $id];
    }

    private function sameOrigin(string $url, string $host): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https'
            && strcasecmp($parts['host'] ?? '', $host) === 0 && ($parts['port'] ?? 443) === 443
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! str_contains($url, '\\')
            && ! preg_match('/[\x00-\x20\x7f]/', $url);
    }

    private function changes(array $input): array
    {
        if (! $input || array_diff_key($input, self::LIMITS)) {
            throw new ExecutionBlocked('Provide only a page title, excerpt or both.');
        }
        $changes = [];
        foreach (self::LIMITS as $name => $limit) {
            if (! array_key_exists($name, $input)) {
                continue;
            }
            $value = $input[$name];
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $limit || $this->hasMarkup($value)) {
                throw new ExecutionBlocked("Use a plain-text {$name} of up to {$limit} characters without HTML or shortcodes.");
            }
            $changes[$name] = trim($value);
        }

        return $changes;
    }

    private function hasMarkup(string $text): bool
    {
        return ! mb_check_encoding($text, 'UTF-8')
            || preg_match('/[<>\[\]\p{C}]/u', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== 0;
    }

    private function snapshot(Customer $business, array $target, array $page, array $changes): string
    {
        // Also catch same-second edits to either field, even if only one will be replaced.
        return hash('sha256', json_encode([$business->getKey(), $target, $page, $changes], JSON_THROW_ON_ERROR));
    }

    private function read(array $target, #[\SensitiveParameter] array $binding, bool $landing): array
    {
        try {
            $response = $this->client($target, $binding)->get($this->endpoint($target), [
                'context' => 'edit',
                '_fields' => 'id,type,status,password,link,modified_gmt,title.raw,excerpt.raw'.($landing ? ',content.raw' : ''),
            ]);
            $page = $response->ok() ? $response->json() : null;
        } catch (Throwable) {
            throw new ExecutionBlocked('Cannot read the approved page securely. Check the connection and page permissions.');
        }
        $date = $page['modified_gmt'] ?? null;
        $timestamp = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}T\d\d:\d\d:\d\d$/D', $date)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $date, new DateTimeZone('UTC')) : false;
        $link = $page['link'] ?? null;
        if (($page['id'] ?? null) !== $target['page_id'] || ($page['type'] ?? null) !== 'page'
            || ($page['status'] ?? null) !== 'publish' || ($page['password'] ?? null) !== ''
            || ! $timestamp || $timestamp->format('Y-m-d\TH:i:s') !== $date
            || ! is_string($link) || strlen($link) > 1024 || ! $this->sameOrigin($link, $target['host'])
            || str_contains($link, '#') || ! in_array(parse_url($link, PHP_URL_QUERY), [null, 'page_id='.$target['page_id']], true)
            || ($landing && ! is_string($page['content']['raw'] ?? null))
            || ! is_string($page['title']['raw'] ?? null) || (isset($page['excerpt']) && ! is_string($page['excerpt']['raw'] ?? null))) {
            throw new ExecutionBlocked('WordPress must return the selected public, unprotected page on the approved host with editable fields.');
        }

        return ['link' => $link, 'modified_gmt' => $date, 'title' => $page['title']['raw'], 'excerpt' => $page['excerpt']['raw'] ?? null]
            + ($landing ? ['content' => $page['content']['raw']] : []);
    }

    private function endpoint(array $target): string
    {
        return 'https://'.$target['host'].'/wp-json/wp/v2/pages/'.$target['page_id'];
    }

    private function client(array $target, #[\SensitiveParameter] array $binding): PendingRequest
    {
        $addresses = SafePublicUrl::publicAddresses($this->endpoint($target));
        if (! $addresses || ! extension_loaded('curl')) {
            throw new ExecutionBlocked('The approved WordPress host is unavailable.');
        }

        $address = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];

        return Http::acceptJson()->withBasicAuth($binding['username'], $binding['application_password'])
            ->withHeaders(['Cache-Control' => 'no-cache, no-store', 'Accept-Encoding' => 'identity'])
            ->timeout(10)->connectTimeout(3)->withoutRedirecting()->withOptions([
                'proxy' => '', 'verify' => true, 'decode_content' => false,
                'curl' => [
                    CURLOPT_RESOLVE => [$target['host'].':443:'.$address],
                    CURLOPT_FRESH_CONNECT => true, // A pooled socket can bypass this request's DNS pin.
                    CURLOPT_FORBID_REUSE => true,
                ],
                'on_headers' => static function ($response) {
                    if ((int) $response->getHeaderLine('Content-Length') > self::RESPONSE_LIMIT) {
                        throw new RuntimeException;
                    }
                },
                'progress' => static function ($total, $downloaded) {
                    if ($downloaded > self::RESPONSE_LIMIT) {
                        throw new RuntimeException;
                    }
                },
            ]);
    }
}
