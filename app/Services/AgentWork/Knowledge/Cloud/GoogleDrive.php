<?php

namespace App\Services\AgentWork\Knowledge\Cloud;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\FetchAuthTokenInterface;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/** A different reader for each business. No Drive permission is added to Google sign-in. */
final readonly class GoogleDrive implements CloudProvider
{
    private const FILES = 'https://www.googleapis.com/drive/v3/files';

    private const FIELDS = 'id,name,mimeType,size,trashed,sharedWithMeTime,capabilities(canEdit,canComment,canDownload)';

    private const FORMATS = [
        'application/vnd.google-apps.document' => 'pdf',
        'application/vnd.google-apps.spreadsheet' => 'pdf',
        'application/vnd.google-apps.presentation' => 'pdf',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/markdown' => 'md',
        'text/x-markdown' => 'md',
        'text/csv' => 'csv',
        'application/csv' => 'csv',
    ];

    public function __construct(private ?FetchAuthTokenInterface $runtime = null) {}

    public function configured(): bool
    {
        return $this->viewers() !== [];
    }

    public function viewer(string $businessUuid): ?string
    {
        return $this->viewers()[$businessUuid] ?? null;
    }

    /** @return array<string,string> Only accept explicit one-to-one assignments. */
    private function viewers(): array
    {
        $viewers = array_map(static fn ($email) => is_string($email) ? strtolower(trim($email)) : '',
            (array) config('knowledge_cloud.google.viewers'));
        $counts = array_count_values($viewers);

        return array_filter($viewers, static fn ($email, $uuid) => is_string($uuid) && Str::isUuid($uuid)
            && $counts[$email] === 1 && preg_match('/^[a-z][a-z0-9-]{4,28}[a-z0-9]@[a-z][a-z0-9-]{4,28}[a-z0-9]\.iam\.gserviceaccount\.com$/D', $email),
            ARRAY_FILTER_USE_BOTH);
    }

    public function authorize(string $state, #[\SensitiveParameter] string $verifier): string
    {
        throw new LogicException('Use a dedicated Google Drive viewer.');
    }

    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        throw new LogicException('Use a dedicated Google Drive viewer.');
    }

    public function renew(#[\SensitiveParameter] array $credentials): array
    {
        $viewer = $credentials['viewer'] ?? null;
        if (! is_string($viewer) || ! in_array($viewer, $this->viewers(), true)) {
            throw new CloudFailure('The Google Drive viewer is no longer assigned.', true);
        }
        if (is_string($credentials['access_token'] ?? null) && preg_match('/^[!-~]+$/D', $credentials['access_token'])
            && is_int($credentials['expires_at'] ?? null) && $credentials['expires_at'] > time() + 90) {
            return $credentials;
        }

        // The runtime credential is for IAM only. Drive receives a short-lived
        // token for the business viewer, with no delegation to a Workspace user.
        $url = 'https://iamcredentials.googleapis.com/v1/projects/-/serviceAccounts/'.$viewer.':generateAccessToken';
        $response = ProviderHttp::post($url, [
            'scope' => ['https://www.googleapis.com/auth/drive.readonly'],
            'lifetime' => '3600s',
        ], $this->runtimeToken());
        if (! $response->successful()) {
            throw new CloudFailure('Could not authenticate the Google Drive viewer. Check its Google Cloud setup.', $response->forbidden());
        }
        $grant = ProviderHttp::json($response);
        $expires = is_string($grant['expireTime'] ?? null) ? strtotime($grant['expireTime']) : false;
        if (! $expires || $expires <= time() + 90 || $expires > time() + 3660
            || ! is_string($grant['accessToken'] ?? null) || ! preg_match('/^[!-~]+$/D', $grant['accessToken'])) {
            throw new CloudFailure('Google did not issue a valid Drive token.');
        }

        return ['viewer' => $viewer, 'access_token' => $grant['accessToken'], 'expires_at' => $expires];
    }

    private function runtimeToken(): string
    {
        // ADC can call the metadata server outside Laravel's HTTP client.
        if (! $this->runtime && app()->runningUnitTests()) {
            throw new CloudFailure('Provide test credentials for Google Drive.');
        }
        try {
            $http = HttpHandlerFactory::build(new Client([
                'connect_timeout' => 3, 'timeout' => 8, 'allow_redirects' => false,
            ]), false);
            $runtime = $this->runtime ?? ApplicationDefaultCredentials::getCredentials(
                'https://www.googleapis.com/auth/cloud-platform', $http
            );
            $token = $runtime->fetchAuthToken($http)['access_token'] ?? null;
        } catch (Throwable) {
            // Never log hints, credentials or responses from the auth library.
            $token = null;
        }
        if (! is_string($token) || $token === '') {
            throw new CloudFailure('Google Drive authentication is unavailable. Check the service configuration.');
        }

        return $token;
    }

    public function browse(#[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $query, ?string $folder, #[\SensitiveParameter] ?string $cursor): array
    {
        if ($folder !== null) {
            throw new CloudFailure('Share individual files with the Google Drive viewer.');
        }
        $filter = 'sharedWithMe = true and trashed = false';
        if ($query !== '') {
            $filter .= " and name contains '".addcslashes($query, "\\'")."'";
        }
        $token = $this->renew($credentials)['access_token'];
        $result = ProviderHttp::json($this->read($token, '', [
            'q' => $filter, 'corpora' => 'user', 'spaces' => 'drive',
            'fields' => 'nextPageToken,files('.self::FIELDS.')',
            'pageSize' => 50, 'orderBy' => 'modifiedTime desc',
            'includeItemsFromAllDrives' => 'true',
            ...($cursor !== null ? ['pageToken' => $cursor] : []),
        ]));
        if (! is_array($result['files'] ?? [])) {
            throw new CloudFailure('Google Drive could not list documents. Please try again.');
        }
        $items = [];
        foreach ($result['files'] ?? [] as $file) {
            if (is_array($file) && $this->readable($file)) {
                $items[] = ['id' => $file['id'], 'title' => $file['name'], 'folder' => false];
            }
        }

        return ['items' => $items, 'cursor' => is_string($result['nextPageToken'] ?? null) ? $result['nextPageToken'] : null];
    }

    public function download(#[\SensitiveParameter] array $credentials, #[\SensitiveParameter] string $id): array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $id)) {
            throw new CloudFailure('Choose a file from Google Drive.');
        }
        // Re-check direct sharing on every sync. A public file can sometimes be
        // read by ID even after the owner has removed the viewer.
        $token = $this->renew($credentials)['access_token'];
        $file = ProviderHttp::json($this->read($token, '/'.$id, ['fields' => self::FIELDS]));
        if (($file['id'] ?? null) !== $id || ! $this->readable($file)) {
            throw new CloudFailure('Share this file directly as Viewer, with downloading allowed. Choose a supported file up to 5 MB.', true);
        }

        $mime = $file['mimeType'];
        $native = str_starts_with($mime, 'application/vnd.google-apps.');
        // A CSV spreadsheet export would silently drop every tab after the first.
        $response = $native
            ? $this->read($token, '/'.$id.'/export', ['mimeType' => 'application/pdf'], false)
            : $this->read($token, '/'.$id, ['alt' => 'media']);
        $extension = self::FORMATS[$mime];
        $name = preg_replace('/[\/\\\\\x00-\x1f\x7f]/', '_', $file['name']);
        $base = preg_replace('/\.(pdf|md|txt|csv)$/iD', '', $name);
        $filename = mb_strcut($base ?: 'Document', 0, 245).'.'.$extension;

        return ['filename' => $filename, 'bytes' => ProviderHttp::bytes($response)];
    }

    private function readable(array $file): bool
    {
        $mime = $file['mimeType'] ?? null;
        $capabilities = $file['capabilities'] ?? [];

        return is_string($file['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $file['id'])
            && is_string($file['name'] ?? null) && trim($file['name']) !== ''
            && is_string($file['sharedWithMeTime'] ?? null) && $file['sharedWithMeTime'] !== ''
            && ($file['trashed'] ?? null) === false
            && ($capabilities['canDownload'] ?? null) === true
            && ($capabilities['canEdit'] ?? null) === false && ($capabilities['canComment'] ?? null) === false
            && is_string($mime) && isset(self::FORMATS[$mime])
            && (str_starts_with($mime, 'application/vnd.google-apps.') || ($file['size'] ?? 0) <= 5 * 1024 * 1024);
    }

    private function read(#[\SensitiveParameter] string $token, #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $query, bool $supportsAllDrives = true): Response
    {
        if ($supportsAllDrives) {
            $query['supportsAllDrives'] = 'true';
        }
        $response = ProviderHttp::get(self::FILES.$path, $token, $query);
        // The Drive API also reports usage limits as 403s. Do not treat a
        // quota failure as an instruction to disconnect the source.
        if ($response->forbidden()) {
            $reason = $response->json('error.errors.0.reason');
            if (in_array($reason, ['rateLimitExceeded', 'userRateLimitExceeded', 'dailyLimitExceeded', 'downloadQuotaExceeded'], true)) {
                throw new CloudFailure('Google Drive has reached a usage limit. Retry later.');
            }
        }

        return $response;
    }
}
