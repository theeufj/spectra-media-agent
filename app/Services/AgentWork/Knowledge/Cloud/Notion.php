<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use Illuminate\Support\Str;
use SensitiveParameter;

/** Configure this public connection in Notion with Read content as its only capability. */
final class Notion implements CloudProvider
{
    private const API = 'https://api.notion.com/v1/';

    private const HEADERS = ['Notion-Version' => '2026-12-01'];

    private const RECONNECT = 'Reconnect Notion and choose the pages to share.';

    public function configured(): bool
    {
        return filled(config('knowledge_cloud.notion.client_id'))
            && filled(config('knowledge_cloud.notion.client_secret'))
            && filled(config('knowledge_cloud.notion.redirect_uri'));
    }

    public function authorize(string $state, #[SensitiveParameter] string $verifier): string
    {
        // Notion sets capabilities on the connection. Authorisation chooses the workspace and pages.
        return self::API.'oauth/authorize?'.http_build_query([
            'client_id' => config('knowledge_cloud.notion.client_id'),
            'response_type' => 'code', 'owner' => 'user', 'state' => $state,
            'redirect_uri' => config('knowledge_cloud.notion.redirect_uri'),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        return $this->token([
            'grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => config('knowledge_cloud.notion.redirect_uri'),
        ]);
    }

    public function renew(#[SensitiveParameter] array $credentials): array
    {
        if (($credentials['client_id'] ?? null) !== config('knowledge_cloud.notion.client_id')) {
            throw new CloudFailure(self::RECONNECT, true);
        }
        if (! isset($credentials['expires_at']) || $credentials['expires_at'] > now()->addMinute()->timestamp) {
            return $credentials;
        }
        $fresh = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $credentials['refresh_token']]);
        if ($fresh['workspace_id'] !== $credentials['workspace_id'] || $fresh['bot_id'] !== $credentials['bot_id']) {
            throw new CloudFailure(self::RECONNECT, true);
        }

        return $fresh;
    }

    private function token(#[SensitiveParameter] array $params): array
    {
        $client = config('knowledge_cloud.notion.client_id');
        $basic = base64_encode($client.':'.config('knowledge_cloud.notion.client_secret'));
        $start = now()->timestamp;
        $response = ProviderHttp::post(self::API.'oauth/token', $params, headers: self::HEADERS + ['Authorization' => 'Basic '.$basic]);
        if ($response->status() === 400 && $response->json('error') === 'invalid_grant') {
            throw new CloudFailure(self::RECONNECT, true);
        }
        $data = ProviderHttp::json($response);
        if (! Str::isUuid($data['workspace_id'] ?? '') || ! Str::isUuid($data['bot_id'] ?? '')
            || ! is_string($data['access_token'] ?? null) || ! preg_match('/^[!-~]+$/D', $data['access_token'])
            || ! is_string($data['refresh_token'] ?? null) || ! preg_match('/^[!-~]+$/D', $data['refresh_token'])
            || (isset($data['token_type']) && $data['token_type'] !== 'bearer')
            || (isset($data['scope']) && ! in_array($data['scope'], ['read_content', 'read:content'], true))
            || (isset($data['expires_in']) && (! is_int($data['expires_in']) || $data['expires_in'] <= 60))) {
            throw new CloudFailure(self::RECONNECT, true);
        }

        return [
            'client_id' => $client, 'workspace_id' => $data['workspace_id'], 'bot_id' => $data['bot_id'],
            'access_token' => $data['access_token'], 'refresh_token' => $data['refresh_token'],
            'expires_at' => isset($data['expires_in']) ? $start + $data['expires_in'] : null,
        ];
    }

    public function browse(#[SensitiveParameter] array $credentials, string $query, ?string $folder, #[SensitiveParameter] ?string $cursor): array
    {
        if ($folder !== null || ($cursor !== null && strlen($cursor) > 8192)) {
            throw new CloudFailure('Please restart the Notion search.');
        }
        $search = ['filter' => ['property' => 'object', 'value' => 'page'], 'page_size' => 40];
        if ($query !== '') {
            $search['query'] = $query;
        }
        if ($cursor !== null) {
            $search['start_cursor'] = $cursor;
        }
        // Search is a read operation in the Notion API, even though it requires POST.
        $page = ProviderHttp::json(ProviderHttp::post(self::API.'search', $search, $credentials['access_token'], self::HEADERS));
        if (! is_array($page['results'] ?? null)) {
            throw new CloudFailure('Notion could not list pages. Please try again.');
        }
        $items = [];
        foreach ($page['results'] as $row) {
            if (is_array($row) && $this->available($row)) {
                $items[] = ['id' => $row['id'], 'title' => $this->title($row), 'folder' => false];
            }
        }
        $cursor = ($page['has_more'] ?? false) ? ($page['next_cursor'] ?? null) : null;

        return compact('items', 'cursor');
    }

    private function available(array $row): bool
    {
        return ($row['object'] ?? null) === 'page' && Str::isUuid($row['id'] ?? '')
            && empty($row['in_trash']) && empty($row['archived']);
    }

    private function title(array $page): string
    {
        foreach ($page['properties'] ?? [] as $property) {
            if (($property['type'] ?? null) === 'title' && is_array($property['title'] ?? null)) {
                $title = implode('', array_column($property['title'], 'plain_text'));
                if (trim($title) !== '') {
                    return mb_substr($title, 0, 240);
                }
            }
        }

        return 'Untitled page';
    }

    public function download(#[SensitiveParameter] array $credentials, string $id): array
    {
        if (! Str::isUuid($id)) {
            throw new CloudFailure('Choose a valid Notion page.');
        }

        // The Markdown endpoint accepts block IDs too. Require a live page before reading it.
        $url = self::API.'pages/'.$id;
        $token = $credentials['access_token'];
        $page = ProviderHttp::json(ProviderHttp::get($url, $token, headers: self::HEADERS));
        if (($page['id'] ?? null) !== $id || ! $this->available($page)) {
            throw new CloudFailure('This Notion page is no longer available.', true);
        }
        $export = ProviderHttp::json(ProviderHttp::get($url.'/markdown', $token, headers: self::HEADERS));
        $markdown = $export['markdown'] ?? null;
        if (($export['id'] ?? null) !== $id || ($export['truncated'] ?? null) !== false
            || ! empty($export['unknown_block_ids']) || ! empty($export['warnings']) || ! is_string($markdown)
            || trim($markdown) === '' || preg_match('/<unknown\b/i', $markdown)) {
            throw new CloudFailure('Notion could not export this page completely. Check access or choose a smaller page with supported blocks.');
        }

        // Signed attachment URLs can expire and must never be indexed or exposed in reports.
        $bytes = preg_replace('~https?://[^\s<>"\']*\?[^\s<>"\']*~i', '[link]', $markdown);
        if (! is_string($bytes)) {
            throw new CloudFailure('Notion could not export this page. Try a smaller page.');
        }
        $name = preg_replace('/[\/\\\\\x00-\x1f\x7f]/', '_', $this->title($page));

        return ['filename' => mb_strcut($name, 0, 240).'.md', 'bytes' => $bytes];
    }
}
