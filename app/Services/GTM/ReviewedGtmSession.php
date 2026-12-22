<?php

namespace App\Services\GTM;

use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Short lived, one managed container per session. An uncertain write is never
 * replayed. No raw container responses or access tokens go into work records.
 */
final readonly class ReviewedGtmSession
{
    public function __construct(
        private string $baseUrl,
        private string $container,
        #[\SensitiveParameter] private string $token,
        private float $deadline,
    ) {}

    public function verifyContainer(string $publicId, string $host): void
    {
        $data = $this->request('GET', '');
        $this->verifyOwnership($data, $publicId, $host);
    }

    private function verifyOwnership(array $data, string $publicId, string $host): void
    {
        $domains = $data['domainName'] ?? [];
        if (($data['path'] ?? null) !== $this->container || ($data['publicId'] ?? null) !== $publicId
            || strtolower($data['usageContext'][0] ?? '') !== 'web'
            || ($domains && (count($domains) !== 1 || strtolower(trim($domains[0], '.')) !== $host))) {
            throw new WorkUnavailable('gtm_access', 'The existing managed web container could not be verified for this business.');
        }
    }

    public function live(string $publicId, string $host): array
    {
        $live = $this->request('GET', '/versions:live');
        $this->verifyVersion($live, $publicId);
        $this->verifyOwnership($live['container'], $publicId, $host);

        return $live;
    }

    public function latestId(): string
    {
        $header = $this->request('GET', '/version_headers:latest');
        $id = $header['containerVersionId'] ?? null;
        if (! is_string($id) || ! ctype_digit($id) || ($header['deleted'] ?? false)) {
            throw new WorkUnavailable('gtm_access', 'The GTM version history could not be checked.');
        }

        return $id;
    }

    /**
     * Build an isolated workspace from the known base and verify its entire
     * compiled version. Do not publish any intervening workspace edits.
     */
    public function setPaused(array $live, array $tag, bool $paused, string $host, callable $authorize): array
    {
        $publicId = $live['container']['publicId'];
        if ($this->latestId() !== $live['containerVersionId']) {
            throw $this->conflict();
        }

        $name = 'SiteToSpend tag review '.Str::uuid();
        $authorize();
        $draft = $this->request('POST', '/workspaces', ['name' => $name]);
        $id = $draft['workspaceId'] ?? '';
        $workspace = '/workspaces/'.$id;
        if (! is_string($id) || ! ctype_digit($id) || ($draft['path'] ?? null) !== $this->container.$workspace
            || ($draft['name'] ?? null) !== $name) {
            throw $this->conflict();
        }

        $path = $workspace.'/tags/'.$tag['tagId'];
        $copy = $this->request('GET', $path);
        if (($copy['path'] ?? null) !== $this->container.$path || ! $this->fingerprint($copy)
            || self::canonical(self::entity($copy)) !== self::canonical(self::entity($tag))) {
            throw $this->conflict();
        }
        $copy['paused'] = $paused;
        $authorize();
        $changed = $this->request('PUT', $path.'?fingerprint='.rawurlencode($copy['fingerprint']), $copy);
        if (self::canonical(self::entity($changed)) !== self::canonical(self::entity($copy))) {
            throw $this->conflict();
        }
        $status = $this->request('GET', $workspace.'/status');
        $changes = $status['workspaceChange'] ?? [];
        if (! empty($status['mergeConflict']) || count($changes) !== 1 || ($changes[0]['tag']['tagId'] ?? null) !== $tag['tagId']) {
            throw $this->conflict();
        }

        $authorize();
        $compiled = $this->request('POST', $workspace.':create_version', ['name' => $name]);
        $version = $compiled['containerVersion'] ?? [];
        $this->verifyVersion($version, $publicId);
        $expected = $live;
        foreach ($expected['tag'] as $i => $entity) {
            if ($entity['tagId'] === $tag['tagId']) {
                $expected['tag'][$i]['paused'] = $paused;
            }
        }
        if (($compiled['compilerError'] ?? false) || ($compiled['syncStatus']['mergeConflict'] ?? false)
            || ($compiled['syncStatus']['syncError'] ?? false)
            || $version['path'] === $live['path'] || $this->content($version) !== $this->content($expected)
            || $this->latestId() !== $version['containerVersionId']) {
            throw $this->conflict();
        }

        // GTM fingerprints guard the candidate, not the live pointer. Check the
        // published base again immediately before asking GTM to switch versions.
        $base = $this->live($publicId, $host);
        if (! $this->sameVersion($base, $live)) {
            throw $this->conflict();
        }
        $authorize();
        $candidate = '/versions/'.$version['containerVersionId'].':publish?fingerprint='.rawurlencode($version['fingerprint']);
        try {
            $published = $this->request('POST', $candidate);
            if (($published['compilerError'] ?? false) || ($published['containerVersion']['path'] ?? null) !== $version['path']) {
                throw $this->conflict();
            }
        } catch (WorkUnavailable) {
            // The response may have been lost after the change took effect.
            // Check live once below. Do not publish another version.
        }

        try {
            $after = $this->live($publicId, $host);
            if ($this->sameVersion($after, $version)) {
                return $after;
            }
        } catch (WorkUnavailable) {
            // All uncertain outcomes require reconciliation before another write.
        }

        throw new WorkUnavailable('gtm_unverified', 'The GTM publish result is uncertain. Check the live container and its version history before requesting any further change.');
    }

    private function verifyVersion(array $version, string $publicId): void
    {
        $id = $version['containerVersionId'] ?? '';
        if (! is_string($id) || ! ctype_digit($id) || ($version['path'] ?? null) !== $this->container.'/versions/'.$id
            || ($version['deleted'] ?? false) || ($version['container']['publicId'] ?? null) !== $publicId
            || ! $this->fingerprint($version) || ! is_array($version['tag'] ?? [])) {
            throw new WorkUnavailable('gtm_access', 'The GTM version could not be verified for this container.');
        }
    }

    private function fingerprint(array $resource): bool
    {
        return is_string($resource['fingerprint'] ?? null) && $resource['fingerprint'] !== '';
    }

    private function sameVersion(array $actual, array $expected): bool
    {
        return $actual['path'] === $expected['path'] && $actual['fingerprint'] === $expected['fingerprint']
            && $this->content($actual) === $this->content($expected);
    }

    /** Workspace-specific metadata may change when a version is compiled. */
    public static function entity(array $entity): array
    {
        unset($entity['path'], $entity['tagManagerUrl'], $entity['workspaceId'], $entity['fingerprint']);
        if (($entity['paused'] ?? null) === false) {
            unset($entity['paused']);
        }

        return $entity;
    }

    /** Include every entity collection, even if Google later adds another type. */
    private function content(array $version): string
    {
        unset($version['path'], $version['containerVersionId'], $version['fingerprint'], $version['name'],
            $version['description'], $version['tagManagerUrl'], $version['deleted']);
        foreach ($version as $field => $value) {
            if (is_array($value) && array_is_list($value)) {
                $items = array_map(static fn ($entity) => self::canonical(self::entity($entity)), $value);
                sort($items, SORT_STRING);
                $version[$field] = $items;
            }
        }

        return self::canonical($version);
    }

    /** Object key ordering has no semantic meaning. Preserve array order and scalar types. */
    public static function canonical(array $value): string
    {
        $sort = static function (array $object) use (&$sort): array {
            if (! array_is_list($object)) {
                ksort($object);
            }
            foreach ($object as $key => $nested) {
                if (is_array($nested)) {
                    $object[$key] = $sort($nested);
                }
            }

            return $object;
        };

        return json_encode($sort($value), JSON_THROW_ON_ERROR);
    }

    private function conflict(): WorkUnavailable
    {
        return new WorkUnavailable('gtm_conflict', 'The GTM version or workspace changed. Review any unpublished draft in GTM and inspect the live version again.');
    }

    private function request(string $method, string $suffix, array $body = []): array
    {
        $remaining = $this->deadline - hrtime(true) / 1e9;
        if ($remaining < 1) {
            throw new WorkUnavailable('gtm_timeout', 'The GTM review timed out. Check the container and any unfinished draft before trying again.');
        }
        $options = $method === 'GET' ? [] : ($body ? ['json' => $body] : ['body' => '{}']);
        try {
            $response = Http::withToken($this->token)->asJson()->timeout(min(8.0, $remaining))
                ->connectTimeout(min(4.0, $remaining))->withoutRedirecting()
                ->send($method, $this->baseUrl.'/'.$this->container.$suffix, $options);
        } catch (ConnectionException) {
            throw new WorkUnavailable('gtm_access', 'GTM was unavailable. Check the container and any unfinished draft before retrying.');
        }
        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            if (in_array($response->status(), [409, 412], true)) {
                throw $this->conflict();
            }
            throw new WorkUnavailable('gtm_access', 'GTM could not complete the request. Check managed access and any unfinished workspace.');
        }

        return $data;
    }
}
