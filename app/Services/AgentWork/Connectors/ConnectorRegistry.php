<?php

namespace App\Services\AgentWork\Connectors;

use App\Models\AgentToolGrant;
use Carbon\CarbonImmutable;

/**
 * Reporting grants have one owner, one resource selection and explicit assignment IDs.
 * Provider tokens stay with the existing OAuth/private-token handlers. No write adapters here.
 */
final class ConnectorRegistry
{
    public const FEEDS = 'business_feeds';

    public const FEED_ROLES = ['crm_lifecycle_manager', 'paid_media_manager', 'reporting_analyst', 'conversion_manager'];

    public const LIVE = ['ga4', 'search_console', 'gtm', 'clarity', 'hubspot', 'google_ads', 'microsoft_ads'];

    public const TOOLS = [
        'ga4' => ['Google Analytics', 'Read sessions, users and key events for one GA4 property.', ['seo_auditor', 'tag_manager', 'conversion_manager', 'reporting_analyst', 'paid_media_manager']],
        'search_console' => ['Google Search Console', 'See clicks, impressions and search position for one site.', ['seo_auditor']],
        'gtm' => ['Google Tag Manager', 'Inspect the published tags and triggers in one container.', ['tag_manager', 'conversion_manager']],
        'clarity' => ['Microsoft Clarity', 'Read aggregate session counts from the past 72 hours.', ['conversion_manager']],
        'google_ads' => ['Google Ads', 'Read daily spend, clicks and conversions from one ad account.', ['reporting_analyst', 'paid_media_manager', 'ad_creative_producer']],
        'microsoft_ads' => ['Microsoft Advertising', 'Read daily spend, clicks and conversions from one ad account.', ['reporting_analyst', 'paid_media_manager', 'ad_creative_producer']],
        'performance' => ['Ad performance export', 'Share a daily report if you prefer to upload your figures.', ['reporting_analyst', 'paid_media_manager', 'ad_creative_producer']],
        'hubspot' => ['HubSpot', 'Read won deal totals. CRM & Lifecycle Manager can also check open deals, missing next activities and deal age. Reports exclude contact details.', ['conversion_manager', 'reporting_analyst', 'crm_lifecycle_manager']],
        'events' => ['Bookings or CRM export', 'Compare anonymous booking or sale references with website events.', ['conversion_manager']],
        'competitor' => ['Competitor website', 'Choose a public page to compare with your site.', ['competitor_analyst']],
        'brief' => ['Creative brief', 'Describe your offer, brand and audience for the first draft.', ['ad_creative_producer']],
        'budget' => ['Daily budget', 'Set the daily target for spend checks in the same currency as your ad account.', ['paid_media_manager']],
    ];

    public static function refreshable(string $key): bool
    {
        return $key === self::FEEDS || in_array($key, self::LIVE, true);
    }

    /** A read can be served from the short-lived shared cache. It is not an observation date. */
    public static function record(AgentToolGrant $grant, CarbonImmutable $started, ?string $issue = null, ?array $coverage = null): void
    {
        if (! self::refreshable($grant->tool) && $grant->tool !== 'performance') {
            return;
        }
        // Ignore a late result after reconnection or a more recent read. Never persist provider text.
        $time = $started->utc()->format('Y-m-d H:i:s.u');
        $observed = $grant->tool === 'clarity' && isset($coverage['collected_at'])
            ? CarbonImmutable::parse($coverage['collected_at'])->utc()->format('Y-m-d H:i:s.u') : $time;
        AgentToolGrant::forCustomer($grant->customer_id)->whereKey($grant->id)
            ->where(fn ($q) => $q->whereNull('checked_at')->orWhere('checked_at', '<=', $time))
            ->toBase()->update(['checked_at' => $time, 'read_issue' => $issue]
                + ($coverage ? ['read_coverage' => json_encode($coverage, JSON_THROW_ON_ERROR)] : [])
                + ($issue === null ? ['last_read_at' => $observed] : []));
    }

    public static function status(?AgentToolGrant $grant, ?string $timezone = null): ?array
    {
        if (! $grant || (! self::refreshable($grant->tool) && $grant->tool !== 'performance')) {
            return null;
        }
        $last = $grant->last_read_at;

        $coverage = $grant->read_coverage;
        $state = $grant->read_issue ?? (! $last ? 'waiting' : ($last->lt(now()->subDays(8)) ? 'stale' : 'ready'));
        $availability = null;
        if ($timezone && $grant->tool === self::FEEDS) {
            $availability = SourceCoverage::feeds($grant, CarbonImmutable::today($timezone));
            if ($state === 'ready') {
                if ($availability['missing']) {
                    $state = 'partial';
                } elseif (($coverage['end'] ?? null) !== $availability['end']) {
                    $state = 'stale';
                }
            }
        }

        return ['checked' => $grant->checked_at?->toIso8601String(), 'lastRead' => $last?->toIso8601String(),
            'state' => $state, 'coverage' => $coverage, 'availability' => $availability];
    }
}
