<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use SensitiveParameter;

final class OneDrive implements CloudProvider
{
    private const AUTH = 'https://login.microsoftonline.com/common/oauth2/v2.0/';

    private const DRIVE = 'https://graph.microsoft.com/v1.0/me/drive/';

    private const SCOPES = 'https://graph.microsoft.com/Files.Read offline_access';

    private const FIELDS = 'id,name,file,folder,deleted,remoteItem';

    private const FILES = ['pdf', 'txt', 'md', 'csv'];

    private const OFFICE = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

    private const RECONNECT = 'Reconnect OneDrive with read-only file access.';

    public function configured(): bool
    {
        return filled(config('knowledge_cloud.onedrive.client_id'))
            && filled(config('knowledge_cloud.onedrive.client_secret'))
            && filled(config('knowledge_cloud.onedrive.redirect_uri'));
    }

    public function authorize(string $state, #[SensitiveParameter] string $verifier): string
    {
        return self::AUTH.'authorize?'.http_build_query([
            'client_id' => config('knowledge_cloud.onedrive.client_id'),
            'response_type' => 'code', 'response_mode' => 'query',
            'redirect_uri' => config('knowledge_cloud.onedrive.redirect_uri'),
            'scope' => self::SCOPES, 'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function exchange(#[SensitiveParameter] string $code, #[SensitiveParameter] string $verifier): array
    {
        return $this->token([
            'grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $verifier,
            'redirect_uri' => config('knowledge_cloud.onedrive.redirect_uri'),
        ]);
    }

    public function renew(#[SensitiveParameter] array $credentials): array
    {
        if (($credentials['client_id'] ?? null) !== config('knowledge_cloud.onedrive.client_id')) {
            throw new CloudFailure(self::RECONNECT, true);
        }
        if ($credentials['expires_at'] > now()->addMinute()->timestamp) {
            return $credentials;
        }

        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $credentials['refresh_token']]);
    }

    private function token(#[SensitiveParameter] array $params): array
    {
        $client = config('knowledge_cloud.onedrive.client_id');
        $start = now()->timestamp;
        $response = ProviderHttp::post(self::AUTH.'token', $params + [
            'client_id' => $client, 'client_secret' => config('knowledge_cloud.onedrive.client_secret'),
            'scope' => self::SCOPES,
        ], form: true);

        if ($response->status() === 400 && in_array($response->json('error'), ['invalid_grant', 'interaction_required'], true)) {
            throw new CloudFailure(self::RECONNECT, true);
        }
        $data = ProviderHttp::json($response);
        $scopes = is_string($data['scope'] ?? null) ? preg_split('/\s+/', trim(strtolower($data['scope']))) : [];
        $scopes = array_map(static fn ($scope) => preg_replace('~^https://graph\.microsoft\.com/~', '', $scope), $scopes);
        $refresh = $data['refresh_token'] ?? $params['refresh_token'] ?? null;
        if (! in_array('files.read', $scopes, true) || array_diff($scopes, ['files.read', 'offline_access'])
            || ! is_string($data['token_type'] ?? null) || strtolower($data['token_type']) !== 'bearer'
            || ! is_int($data['expires_in'] ?? null) || $data['expires_in'] <= 60
            || ! is_string($data['access_token'] ?? null) || ! preg_match('/^[!-~]+$/D', $data['access_token'])
            || ! is_string($refresh) || ! preg_match('/^[!-~]+$/D', $refresh)) {
            throw new CloudFailure(self::RECONNECT, true);
        }

        return [
            'client_id' => $client, 'access_token' => $data['access_token'], 'refresh_token' => $refresh,
            'expires_at' => $start + $data['expires_in'],
        ];
    }

    public function browse(#[SensitiveParameter] array $credentials, string $query, ?string $folder, #[SensitiveParameter] ?string $cursor): array
    {
        $root = $folder === null ? 'root' : $this->path($folder);
        $path = $query === '' ? 'children' : "search(q='".rawurlencode(str_replace("'", "''", $query))."')";
        $params = ['$select' => self::FIELDS, '$top' => 40];
        if ($cursor !== null) {
            $params['$skiptoken'] = $cursor;
        }

        $page = ProviderHttp::json(ProviderHttp::get(self::DRIVE.$root.'/'.$path, $credentials['access_token'], $params));
        if (! is_array($page['value'] ?? null)) {
            throw new CloudFailure('OneDrive could not list documents. Please try again.');
        }
        $items = [];
        foreach ($page['value'] as $row) {
            if (! is_array($row) || ! $this->supported($row)) {
                continue;
            }
            $items[] = ['id' => $row['id'], 'title' => $row['name'], 'folder' => isset($row['folder'])];
        }

        // Send the continuation value only to the current Graph endpoint. Never follow or return a nextLink.
        $next = $page['@odata.nextLink'] ?? null;
        $cursor = null;
        if (is_string($next)) {
            if (! preg_match('/[?&](?:\$|%24)?skipToken=([^&#]+)/i', $next, $match) || strlen($match[1]) > 8192) {
                throw new CloudFailure('OneDrive could not load more results. Try a narrower search.');
            }
            $cursor = rawurldecode($match[1]);
        }

        return compact('items', 'cursor');
    }

    private function supported(array $row): bool
    {
        if (isset($row['deleted']) || isset($row['remoteItem']) || ! is_string($row['name'] ?? null)
            || ! is_string($row['id'] ?? null) || ! $this->validId($row['id'])) {
            return false;
        }

        return isset($row['folder']) || (isset($row['file']) && in_array(
            strtolower(pathinfo($row['name'], PATHINFO_EXTENSION)), [...self::FILES, ...self::OFFICE], true
        ));
    }

    private function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9!_-]{1,255}$/D', $id);
    }

    private function path(string $id): string
    {
        if (! $this->validId($id)) {
            throw new CloudFailure('Choose a valid OneDrive item.');
        }

        return 'items/'.rawurlencode($id);
    }

    public function download(#[SensitiveParameter] array $credentials, string $id): array
    {
        $url = self::DRIVE.$this->path($id);
        $token = $credentials['access_token'];
        $file = ProviderHttp::json(ProviderHttp::get($url, $token, ['$select' => self::FIELDS]));
        if (($file['id'] ?? null) !== $id || ! $this->supported($file) || isset($file['folder'])) {
            throw new CloudFailure('This OneDrive file is no longer available in a supported format.', true);
        }

        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $convert = in_array($extension, self::OFFICE, true);
        $name = preg_replace('/[\/\\\\\x00-\x1f\x7f]/', '_', pathinfo($file['name'], PATHINFO_FILENAME));
        $filename = mb_strcut($name ?: 'Document', 0, 245).'.'.($convert ? 'pdf' : $extension);
        $response = ProviderHttp::get($url.'/content', $token, $convert ? ['format' => 'pdf'] : []);
        if ($response->status() === 302) {
            // The temporary URL is already authorised. Do not forward the Graph bearer token.
            $location = $response->header('Location');
            $personal = preg_match('~^https://my\.microsoftpersonalcontent\.com/[^\s\\\\]+$~iD', $location);
            if (! $personal && ! preg_match('~^https://(?:[a-z0-9-]+\.)*(?:[a-z0-9-]+\.sharepoint\.com|files\.1drv\.com|storage\.live\.com|onedrive\.live\.com|officeapps\.live\.com)/[^\s\\\\]+$~iD', $location)) {
                throw new CloudFailure('OneDrive returned an unrecognised download address.');
            }
            $response = ProviderHttp::get($location);
        }

        $bytes = ProviderHttp::bytes($response);
        if (preg_match('~^(?:text/html|application/(?:json|xhtml\+xml))\b~i', $response->header('Content-Type'))) {
            throw new CloudFailure('OneDrive returned a web page instead of the requested document. Please check sharing.');
        }

        return compact('filename', 'bytes');
    }
}
