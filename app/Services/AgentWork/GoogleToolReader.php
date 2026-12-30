<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentToolGrant;
use App\Models\Customer;
use App\Services\Learn\HubSearchAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Separate from sign-in, the platform GTM credential and the advertising manager. */
final class GoogleToolReader
{
    private const GTM = 'https://tagmanager.googleapis.com/tagmanager/v2';

    private const SITES = 'https://www.googleapis.com/webmasters/v3/sites';

    private const HUB_PAGE = '^https://sitetospend\.com/learn/(faqs|service-faqs|glossary|how-to|use-cases)/[a-z0-9]+(-[a-z0-9]+)*$';

    private const SCOPES = [
        'ga4' => GoogleReportingAccess::SCOPES['ga4'],
        'gtm' => GoogleReportingAccess::SCOPES['gtm'],
        'search_console' => GoogleReportingAccess::SCOPES['search_console'],
    ];

    public function consentUrl(string $tool, string $state, #[\SensitiveParameter] string $verifier): string
    {
        abort_unless(isset(self::SCOPES[$tool]), 404);

        return GoogleReportingAccess::url(AgentGoogleClient::tools()['client_id'], route('google.callback'), [self::SCOPES[$tool]], $state, $verifier);
    }

    /** The refresh token is kept only if the owner chooses a listed resource. */
    public function discover(string $tool, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        $token = $this->token($tool, [
            'grant_type' => 'authorization_code',
            'redirect_uri' => route('google.callback'),
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
        if (! is_string($token['refresh_token'] ?? null) || $token['refresh_token'] === '') {
            throw new WorkUnavailable('google_access', 'Google did not grant ongoing read access. Please try again.');
        }

        $resources = $this->resources($tool, $token['access_token']);
        if (! $resources) {
            throw new WorkUnavailable('google_access', 'No accessible resources found. Choose a Google account with access to this tool.');
        }

        return ['resources' => $resources, 'credentials' => [
            'scope' => self::SCOPES[$tool], 'refresh_token' => $token['refresh_token'],
            ...(($id = AgentGoogleClient::portalId()) !== null ? ['portal_id' => $id] : []),
        ]];
    }

    public static function currentClient(AgentToolGrant $grant): bool
    {
        if ($grant->google_authorization_id !== null) {
            $credentials = $grant->credentials;

            return isset(GoogleReportingAccess::SCOPES[$grant->tool]) && is_bool($credentials['ads_client'] ?? null)
                && GoogleReportingAccess::matches($credentials['ads_client'], $grant->user_id, $credentials['client_id'] ?? null);
        }

        return ! isset(self::SCOPES[$grant->tool]) || AgentGoogleClient::matches($grant->credentials['portal_id'] ?? null);
    }

    private function token(string $tool, #[\SensitiveParameter] array $parameters, int $seconds = 7): array
    {
        abort_unless(isset(self::SCOPES[$tool]), 404);

        return GoogleReportingAccess::exchange(AgentGoogleClient::tools(), [$tool => self::SCOPES[$tool]], $parameters, $seconds);
    }

    /** Aggregate counts only. No event-level fields, search queries or GTM definitions enter the report. */
    public function ga4(AgentToolGrant $grant, string $start, string $end): array
    {
        $expanded = ($grant->credentials['insights'] ?? false) === true;
        $ranges = $expanded ? GoogleFunnel::periods($start, $end) : [['startDate' => $start, 'endDate' => $end]];
        $result = $this->read($grant, 'ga4', [
            'dateRanges' => $ranges,
            'metrics' => [['name' => 'sessions'], ['name' => 'totalUsers'], ['name' => 'keyEvents']],
        ]);
        $totals = [];
        foreach ($result['rows'] ?? [] as $row) {
            $period = $expanded ? ($row['dimensionValues'][0]['value'] ?? null) : 'current';
            $metrics = $row['metricValues'] ?? [];
            if (! in_array($period, ['current', 'previous'], true) || isset($totals[$period])
                || ! is_numeric($metrics[0]['value'] ?? null) || ! is_numeric($metrics[1]['value'] ?? null)
                || ! is_numeric($metrics[2]['value'] ?? null)) {
                throw new WorkUnavailable('google_access', 'Google Analytics returned inconsistent totals for this period.');
            }
            $totals[$period] = ['sessions' => (int) $metrics[0]['value'], 'users' => (int) $metrics[1]['value'], 'key_events' => (float) $metrics[2]['value']];
        }
        if (! isset($totals['current'])) {
            throw new WorkUnavailable('google_access', 'Google Analytics returned no usable totals for this period.');
        }

        return $totals['current'] + (isset($totals['previous']) ? ['prior' => $totals['previous']] : []);
    }

    /** Only fixed channel and device buckets. Never request referrers, campaign names, page lists or query strings. */
    public function trafficMix(AgentToolGrant $grant, string $start, string $end, bool $landingOnly = false): array
    {
        if (! config('agent_work.enabled') || ($grant->credentials['insights'] ?? null) !== true) {
            throw new WorkUnavailable('ga4_access', 'Expanded Analytics access is required for traffic comparisons.');
        }

        $request = [
            'dateRanges' => GoogleFunnel::periods($start, $end),
            'dimensions' => [['name' => 'sessionDefaultChannelGroup'], ['name' => 'deviceCategory']],
            'metrics' => [['name' => 'sessions'], ['name' => 'keyEvents']],
            'limit' => 512,
        ];
        if ($landingOnly) {
            $url = (string) Customer::whereKey($grant->customer_id)->value('website');
            $host = parse_url($url, PHP_URL_HOST);
            if (! $host) {
                throw new WorkUnavailable('ga4_access', 'No business website was configured.');
            }
            $request['dimensionFilter'] = ['andGroup' => ['expressions' => [
                ['filter' => ['fieldName' => 'hostName', 'stringFilter' => ['matchType' => 'EXACT', 'value' => $host]]],
                ['filter' => ['fieldName' => 'landingPage', 'stringFilter' => ['matchType' => 'EXACT',
                    'value' => parse_url($url, PHP_URL_PATH) ?: '/', 'caseSensitive' => true]]],
            ]]];
        }
        $data = $this->read($grant, 'ga4', $request);
        $rows = $data['rows'] ?? [];
        $headers = is_array($data['dimensionHeaders'] ?? null) ? array_column($data['dimensionHeaders'], 'name') : [];
        $invalid = new WorkUnavailable('ga4_mix', 'Analytics returned missing or incomplete segment data.');
        if (! $rows || ! is_array($rows) || count($rows) > 512 || ($data['rowCount'] ?? count($rows)) !== count($rows)
            || ! is_array($data['metricHeaders'] ?? null) || array_column($data['metricHeaders'], 'name') !== ['sessions', 'keyEvents']
            || count($headers) !== 3 || ! array_all($headers, static fn ($value) => is_string($value)) || array_diff(['sessionDefaultChannelGroup', 'deviceCategory', 'dateRange'], $headers)
            || ! empty($data['metadata']['samplingMetadatas']) || ! empty($data['metadata']['subjectToThresholding'])
            || ! empty($data['metadata']['dataLossFromOtherRow'])) {
            throw $invalid;
        }
        $channels = ['Direct', 'Organic Search', 'Organic Social', 'Organic Video', 'Organic Shopping', 'Paid Search',
            'Paid Social', 'Paid Video', 'Paid Shopping', 'Paid Other', 'Cross-network', 'Display', 'Email', 'Affiliates',
            'Referral', 'Audio', 'SMS', 'Mobile Push Notifications', 'Unassigned'];
        $buckets = $seen = [];
        foreach ($rows as $row) {
            $dimensions = is_array($row['dimensionValues'] ?? null) ? array_column($row['dimensionValues'], 'value') : [];
            $sessions = $row['metricValues'][0]['value'] ?? null;
            $events = $row['metricValues'][1]['value'] ?? null;
            if (count($dimensions) !== 3 || ! array_all($dimensions, static fn ($value) => is_string($value))
                || ! is_string($sessions) || ! preg_match('/^\d{1,15}$/D', $sessions)
                || ! is_numeric($events) || $events < 0 || $events > 1e15 || ! is_finite((float) $events)) {
                throw $invalid;
            }
            $labels = array_combine($headers, $dimensions);
            $period = $labels['dateRange'];
            if (! in_array($period, ['current', 'previous'], true) || isset($seen[$period][$labels['sessionDefaultChannelGroup']][$labels['deviceCategory']])) {
                throw $invalid;
            }
            $seen[$period][$labels['sessionDefaultChannelGroup']][$labels['deviceCategory']] = true;
            $channel = in_array($labels['sessionDefaultChannelGroup'], $channels, true) ? $labels['sessionDefaultChannelGroup'] : 'Other channel';
            $device = in_array($labels['deviceCategory'], ['desktop', 'mobile', 'tablet', 'smart tv'], true) ? $labels['deviceCategory'] : 'other device';
            $bucket = $channel.' / '.$device;
            $buckets[$bucket][$period] ??= ['sessions' => 0, 'events' => 0.0];
            $buckets[$bucket][$period]['sessions'] += (int) $sessions;
            $buckets[$bucket][$period]['events'] += (float) $events;
        }

        return $buckets;
    }

    /** A closed funnel is a separate opt-in from the GA4 totals, even on the same property. */
    public function conversionReport(AgentToolGrant $grant, string $start, string $end, string $funnel, ?AgentHire $hire = null): array
    {
        $credentials = $grant->credentials;
        $approved = $funnel === 'onboarding'
            ? $hire && GoogleFunnel::canReadOnboarding($hire, $grant)
            : ($credentials['insights'] ?? null) === true && ($credentials['funnel'] ?? null) === $funnel;
        if (! config('agent_work.enabled') || ! $approved || ! isset(GoogleFunnel::STEPS[$funnel])) {
            throw new WorkUnavailable('funnel_access', 'Choose a funnel and approve its read-only Analytics access.');
        }

        $report = new GoogleFunnel($funnel, $start, $end);

        return $report->report($this->read($grant, 'ga4', $report->request()));
    }

    public function searchConsole(AgentToolGrant $grant, string $start, string $end, ?string $page = null): array
    {
        $request = ['startDate' => $start, 'endDate' => $end];
        if ($page !== null) {
            if (! config('agent_work.enabled') || parse_url($page, PHP_URL_USER) !== null
                || strpbrk($page, '?#') !== false || Customer::whereKey($grant->customer_id)->value('website') !== $page) {
                throw new WorkUnavailable('google_access', 'Check the approved business page before requesting page totals.');
            }
            $request['dimensionFilterGroups'] = [['filters' => [
                ['dimension' => 'page', 'operator' => 'equals', 'expression' => $page],
            ]]];
        }
        $result = $this->read($grant, 'search_console', $request);
        $row = $result['rows'][0] ?? [];
        foreach (['clicks', 'impressions', 'ctr', 'position'] as $key) {
            if (! is_numeric($row[$key] ?? null)) {
                throw new WorkUnavailable('google_access', 'Search Console returned no usable totals for this period.');
            }
        }

        return ['clicks' => (int) $row['clicks'], 'impressions' => (int) $row['impressions'],
            'ctr_percent' => round(100 * $row['ctr'], 2), 'average_position' => round($row['position'], 2)];
    }

    private function requireHubAccess(AgentToolGrant $grant): void
    {
        if (! app(HubSearchAccess::class)->allows($grant)) {
            throw new WorkUnavailable('hub_access', 'Check the Knowledge Hub reporting connection.');
        }
    }

    /** The Knowledge Hub monitor supplies its approved publication list. Never accept hosts, queries or customer pages. */
    private function hubPages(AgentToolGrant $grant, array $urls, int $limit = 1000): array
    {
        $this->requireHubAccess($grant);
        if (! $urls || count($urls) > $limit) {
            throw new WorkUnavailable('hub_access', 'Check the Knowledge Hub reporting connection.');
        }

        $pages = [];
        foreach ($urls as $url) {
            if (! is_string($url) || strlen($url) > 256 || ! preg_match('~'.self::HUB_PAGE.'~D', $url) || isset($pages[$url])) {
                throw new WorkUnavailable('hub_access', 'Check the Knowledge Hub article addresses.');
            }
            $pages[$url] = substr($url, strlen(HubSearchAccess::SITE));
        }

        return $pages;
    }

    /** @return array<string, array{clicks:int,impressions:int,position:float|null}> */
    public function hubSearch(AgentToolGrant $grant, string $start, string $end, array $urls): array
    {
        $pages = $this->hubPages($grant, $urls);
        $data = $this->read($grant, 'search_console', [
            'startDate' => $start, 'endDate' => $end, 'type' => 'web', 'dataState' => 'final',
            'dimensions' => ['page'], 'aggregationType' => 'byPage', 'rowLimit' => 2500,
            'dimensionFilterGroups' => [['filters' => [[
                'dimension' => 'page', 'operator' => 'includingRegex', 'expression' => self::HUB_PAGE,
            ]]]],
        ], hub: true);
        $invalid = new WorkUnavailable('hub_search', 'Search Console returned incomplete article metrics.');
        $rows = $data['rows'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) >= 2500 || ($data['responseAggregationType'] ?? 'byPage') !== 'byPage'
            || (! isset($data['rows']) && ! isset($data['responseAggregationType']))) {
            throw $invalid;
        }

        $totals = [];
        foreach ($rows as $row) {
            $url = $row['keys'][0] ?? null;
            if (! is_string($url) || ($row['keys'] ?? null) !== [$url] || isset($totals[$url])) {
                throw $invalid;
            }
            if (! isset($pages[$url])) {
                continue;
            }
            $clicks = $row['clicks'] ?? null;
            $impressions = $row['impressions'] ?? null;
            $position = $row['position'] ?? null;
            if (! is_numeric($clicks) || $clicks < 0 || (int) $clicks != $clicks
                || ! is_numeric($impressions) || $impressions < 0 || (int) $impressions != $impressions
                || ($position !== null && (! is_numeric($position) || ! is_finite((float) $position) || $position < 0))) {
                throw $invalid;
            }
            $totals[$url] = ['clicks' => (int) $clicks, 'impressions' => (int) $impressions,
                'position' => $impressions > 0 && $position > 0 ? (float) $position : null];
        }

        return $totals;
    }

    /**
     * Organic sessions by first page, without query strings or visitor identifiers.
     *
     * @return array<string,int>
     */
    public function hubOrganic(AgentToolGrant $grant, string $start, string $end, array $urls): array
    {
        $pages = $this->hubPages($grant, $urls);
        $data = $this->read($grant, 'ga4', [
            'dateRanges' => [['startDate' => $start, 'endDate' => $end]],
            'dimensions' => [['name' => 'landingPage']], 'metrics' => [['name' => 'sessions']], 'limit' => count($pages),
            'dimensionFilter' => ['andGroup' => ['expressions' => [
                ['filter' => ['fieldName' => 'hostName', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'sitetospend.com']]],
                ['filter' => ['fieldName' => 'sessionDefaultChannelGroup', 'stringFilter' => ['matchType' => 'EXACT', 'value' => 'Organic Search']]],
                ['filter' => ['fieldName' => 'landingPage', 'inListFilter' => ['values' => array_values($pages), 'caseSensitive' => true]]],
            ]]],
        ], hub: true);
        $invalid = new WorkUnavailable('hub_organic', 'Google Analytics returned incomplete organic landing data.');
        $rows = $data['rows'] ?? [];
        if (! is_array($rows) || ! array_is_list($rows) || ($data['rowCount'] ?? count($rows)) !== count($rows) || count($rows) > count($pages)
            || ! is_array($data['dimensionHeaders'] ?? null) || array_column($data['dimensionHeaders'], 'name') !== ['landingPage']
            || ! is_array($data['metricHeaders'] ?? null) || array_column($data['metricHeaders'], 'name') !== ['sessions']
            || ! empty($data['metadata']['samplingMetadatas']) || ! empty($data['metadata']['subjectToThresholding'])
            || ! empty($data['metadata']['dataLossFromOtherRow'])) {
            throw $invalid;
        }

        $totals = [];
        foreach ($rows as $row) {
            $path = $row['dimensionValues'][0]['value'] ?? null;
            $sessions = $row['metricValues'][0]['value'] ?? null;
            if (! is_string($path) || ! isset($pages[HubSearchAccess::SITE.$path]) || isset($totals[HubSearchAccess::SITE.$path])
                || ! is_string($sessions) || ! preg_match('/^\d{1,15}$/D', $sessions)) {
                throw $invalid;
            }
            $totals[HubSearchAccess::SITE.$path] = (int) $sessions;
        }

        return $totals;
    }

    /** @return array<string, array{indexing:string,reason:?string,crawled:?string}> */
    public function hubInspections(AgentToolGrant $grant, array $urls): array
    {
        $pages = $this->hubPages($grant, $urls, 8);
        $token = $this->access($grant, 'search_console', 5);
        $this->requireHubAccess($grant);
        $results = [];
        foreach (array_keys($pages) as $url) {
            try {
                $response = $this->request($token, 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect', [
                    'siteUrl' => $grant->resource_id, 'inspectionUrl' => $url, 'languageCode' => 'en-US',
                ], 15);
                $status = $response['inspectionResult']['indexStatusResult'] ?? null;
                $reason = $status['coverageState'] ?? null;
                $crawl = $status['lastCrawlTime'] ?? null;
                $results[$url] = [
                    'indexing' => match ($status['verdict'] ?? null) {
                        'PASS' => 'indexed',
                        'FAIL', 'NEUTRAL' => 'excluded',
                        default => is_array($status) ? 'unknown' : 'error',
                    },
                    'reason' => is_string($reason) && preg_match('/^[\pL\pN ,.–:()’\x27"\-]{1,160}$/uD', $reason) ? $reason : null,
                    'crawled' => is_string($crawl) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z$/D', $crawl) ? $crawl : null,
                ];
            } catch (WorkUnavailable) {
                $results[$url] = ['indexing' => 'error', 'reason' => null, 'crawled' => null];
            }
            // Revocation invalidates the entire chunk, including earlier responses.
            $this->requireCurrent($grant, 'search_console');
            $this->requireHubAccess($grant);
        }

        return $results;
    }

    public function gtm(AgentToolGrant $grant): array
    {
        $result = $this->read($grant, 'gtm');
        $version = $result['containerVersionId'] ?? null;
        $tags = $result['tag'] ?? [];
        $triggers = $result['trigger'] ?? [];
        if (($result['container']['path'] ?? null) !== $grant->resource_id || ! is_string($version)
            || ! ctype_digit($version) || ! is_array($tags) || ! is_array($triggers)) {
            throw new WorkUnavailable('google_access', 'The live Tag Manager container could not be verified.');
        }

        $summary = ['version' => $version, 'tags' => count($tags), 'triggers' => count($triggers),
            'paused_tags' => count(array_filter($tags, fn ($tag) => ($tag['paused'] ?? false) === true))];
        $publicId = $result['container']['publicId'] ?? null;
        if (is_string($publicId) && preg_match('/^GTM-[A-Z0-9]{1,36}$/D', $publicId)) {
            $summary['public_id'] = $publicId;
        }

        return $summary;
    }

    /**
     * Check the selected property's websites and whether app activity can contribute to its totals. Never follow a returned URI.
     *
     * @return array{urls: list<string|null>, has_apps: bool}
     */
    public function analyticsStreams(AgentToolGrant $grant): array
    {
        $access = $this->access($grant, 'ga4', 3);
        $url = 'https://analyticsadmin.googleapis.com/v1beta/'.$grant->resource_id.'/dataStreams?fields=dataStreams(type,webStreamData(defaultUri)),nextPageToken';
        $uris = [];
        $hasApps = false;
        foreach ($this->listing($access, $url, 'dataStreams', microtime(true) + 3) as $stream) {
            if (is_array($stream) && in_array($stream['type'] ?? null, ['ANDROID_APP_DATA_STREAM', 'IOS_APP_DATA_STREAM'], true)) {
                $hasApps = true;

                continue;
            }
            $uri = $stream['webStreamData']['defaultUri'] ?? null;
            $uris[] = is_string($uri) ? $uri : null;
        }
        $this->requireCurrent($grant, 'ga4');

        return ['urls' => $uris, 'has_apps' => $hasApps];
    }

    /** No bearer or HTTP client is exposed outside the fixed read operations. */
    private function access(AgentToolGrant $grant, string $tool, int $seconds): string
    {
        $this->requireCurrent($grant, $tool);
        $access = $grant->google_authorization_id !== null
            ? GoogleReportingAccess::refresh($grant, $seconds)
            : $this->token($tool, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $grant->credentials['refresh_token'],
            ], $seconds)['access_token'];
        $this->requireCurrent($grant, $tool);

        return $access;
    }

    private function read(AgentToolGrant $grant, string $tool, array $parameters = [], bool $hub = false): array
    {
        $funnel = $tool === 'ga4' && isset($parameters['funnel']);
        $access = $this->access($grant, $tool, $funnel ? 4 : 7);
        if ($hub) {
            $this->requireHubAccess($grant);
        }
        $resource = $grant->resource_id;
        $url = match ($tool) {
            'ga4' => $funnel
                ? 'https://analyticsdata.googleapis.com/v1alpha/'.$resource.':runFunnelReport'
                : 'https://analyticsdata.googleapis.com/v1beta/'.$resource.':runReport',
            'gtm' => self::GTM.'/'.$resource.'/versions:live',
            'search_console' => self::SITES.'/'.rawurlencode($resource).'/searchAnalytics/query',
            default => throw new WorkUnavailable('google_access', 'This Google tool is not supported.'),
        };
        $data = $this->request($access, $url, $tool === 'gtm' ? null : $parameters, $funnel ? 5 : 7);
        $this->requireCurrent($grant, $tool);
        if ($hub) {
            $this->requireHubAccess($grant);
        }

        return $data;
    }

    /** Fail closed on a queued snapshot that has since been replaced or revoked. */
    private function requireCurrent(AgentToolGrant $grant, string $tool): void
    {
        $credentials = $grant->credentials;
        if ($grant->tool !== $tool || ! self::currentClient($grant) || ! $this->validId($tool, $grant->resource_id)
            || ($credentials['scope'] ?? null) !== self::SCOPES[$tool]
            || ($grant->google_authorization_id === null && (! is_string($credentials['refresh_token'] ?? null) || $credentials['refresh_token'] === ''))
            || $grant->isDirty(['customer_id', 'tool', 'resource_id', 'user_id', 'credentials', 'google_authorization_id'])
            || ! AgentToolGrant::forCustomer($grant->customer_id)->whereKey($grant->getKey())
                ->where('tool', $tool)->where('resource_id', $grant->resource_id)->where('user_id', $grant->user_id)
                ->where('google_authorization_id', $grant->google_authorization_id)
                ->where('credentials', $grant->getRawOriginal('credentials'))->exists()
            || ! Customer::whereKey($grant->customer_id)->where('agent_invite_only', true)
                ->where('advertising_enabled', false)->where('is_sandbox', false)->first()?->users()
                ->whereKey($grant->user_id)->wherePivot('role', 'owner')->whereNotNull('email_verified_at')->whereNull('banned_at')->exists()) {
            throw new WorkUnavailable('google_access', 'The selected Google resource is no longer connected.');
        }
    }

    private function validId(string $tool, mixed $id): bool
    {
        return is_string($id) && strlen($id) <= 2048 && match ($tool) {
            'ga4' => (bool) preg_match('~^properties/[0-9]+$~D', $id),
            'gtm' => (bool) preg_match('~^accounts/[0-9]+/containers/[0-9]+$~D', $id),
            'search_console' => (bool) preg_match('~^(sc-domain:[^/\s]+|https?://\S+)$~D', $id),
            default => false,
        };
    }

    /** @return list<array{id:string, name:string}> */
    public function resources(string $tool, #[\SensitiveParameter] string $access): array
    {
        $resources = [];
        $add = function ($id, $name) use ($tool, &$resources) {
            if ($this->validId($tool, $id)) {
                $resources[$id] = ['id' => $id, 'name' => is_string($name) && trim($name) !== '' ? Str::limit(trim($name), 2048, '') : $id];
            }
        };
        $deadline = microtime(true) + 18;
        if ($tool === 'ga4') {
            foreach ($this->listing($access, 'https://analyticsadmin.googleapis.com/v1beta/accountSummaries', 'accountSummaries', $deadline) as $account) {
                $properties = $account['propertySummaries'] ?? [];
                if (! is_array($properties)) {
                    continue;
                }
                foreach ($properties as $property) {
                    $add($property['property'] ?? null, $property['displayName'] ?? null);
                }
            }
        } elseif ($tool === 'gtm') {
            foreach ($this->listing($access, self::GTM.'/accounts', 'account', $deadline) as $account) {
                $path = $account['path'] ?? '';
                if (! is_string($path) || ! preg_match('~^accounts/[0-9]+$~D', $path)) {
                    continue;
                }
                foreach ($this->listing($access, self::GTM.'/'.$path.'/containers', 'container', $deadline) as $container) {
                    $id = $container['path'] ?? '';
                    if (is_string($id) && str_starts_with($id, $path.'/')) {
                        $name = is_string($container['name'] ?? null) ? $container['name'] : '';
                        $public = is_string($container['publicId'] ?? null) ? $container['publicId'] : '';
                        $add($id, trim($name.' '.$public));
                    }
                }
            }
        } elseif ($tool === 'search_console') {
            foreach ($this->listing($access, self::SITES, 'siteEntry', $deadline) as $site) {
                if (in_array($site['permissionLevel'] ?? '', ['siteOwner', 'siteFullUser', 'siteRestrictedUser'], true)) {
                    $add($site['siteUrl'] ?? null, $site['siteUrl'] ?? null);
                }
            }
        }

        return array_values($resources);
    }

    private function listing(#[\SensitiveParameter] string $token, string $url, string $key, float $deadline): \Generator
    {
        $next = null;
        $seen = [];
        do {
            $seconds = (int) ceil($deadline - microtime(true));
            if ($seconds < 1) {
                throw new WorkUnavailable('google_access', 'Google took too long to list your resources. Please try again.');
            }
            $data = $this->request($token, $next !== null ? $url.(str_contains($url, '?') ? '&' : '?').'pageToken='.rawurlencode($next) : $url, null, min(7, $seconds));
            $rows = $data[$key] ?? [];
            $next = $data['nextPageToken'] ?? '';
            if (! is_array($rows) || ! is_string($next) || isset($seen[$next])) {
                throw new WorkUnavailable('google_access', 'Google returned an incomplete resource list. Please try again.');
            }
            $seen[$next] = true;
            yield from $rows;
        } while ($next !== '');
    }

    private function request(#[\SensitiveParameter] string $token, string $url, ?array $parameters, int $seconds = 7): array
    {
        try {
            $client = Http::withToken($token)->withoutRedirecting()->connectTimeout(3)->timeout($seconds);
            $response = $parameters === null ? $client->get($url) : $client->post($url, $parameters);
        } catch (ConnectionException) {
            throw new WorkUnavailable('google_access', 'Google could not be reached. Try again later.', temporaryRead: true);
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new WorkUnavailable('google_access', 'Google could not read this resource. Check your permissions and try again.',
                temporaryRead: in_array($response->status(), [502, 503, 504], true) && $response->header('Retry-After') === '');
        }

        return $response->json();
    }
}
