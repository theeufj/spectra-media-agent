<?php

namespace App\Services\AgentWork\Connectors;

use App\Models\AgentToolGrant;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Website checks are separate from consent and from the freshness of imported totals. */
final readonly class WebsiteCheck
{
    public function __construct(private GoogleToolReader $google) {}

    /** Onboarding also permits connections without any agent assignment. Never call Google on a page view. */
    public function onboarding(Customer $business): void
    {
        $grant = AgentToolGrant::forCustomer($business)->where('tool', 'ga4')->first();
        if ($grant && $business->website) {
            try {
                $this->inspect($business, $grant);
            } catch (WorkUnavailable) {
                // The owner disconnected or replaced this property during the check.
                // The new selection has its own validation and consent.
            }
        }
    }

    public static function saved(Customer $business, AgentToolGrant $grant): ?array
    {
        if (! $business->website || $business->id !== $grant->customer_id) {
            return null;
        }
        if ($grant->tool === 'search_console') {
            return WebsiteMatch::searchConsole($business->website, $grant->resource_id) + ['checked_at' => null];
        }
        if ($grant->tool !== 'ga4') {
            return null;
        }
        $saved = $grant->website_check;
        if (($saved['site'] ?? null) !== hash('sha256', $business->website)) {
            return WebsiteMatch::ga4($business->website, []) + ['checked_at' => null];
        }

        return $saved['result'] + ['checked_at' => $grant->website_checked_at?->toIso8601String()];
    }

    /** Recheck before any read, including reuse of a cached aggregate. */
    public function inspect(Customer $business, AgentToolGrant $grant): ?array
    {
        $prior = self::saved($business, $grant);
        if ($grant->tool !== 'ga4' || ! $prior || ! WebsiteMatch::canCompare((string) $business->website)) {
            return $prior;
        }

        $started = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        try {
            $streams = $this->google->analyticsStreams($grant);
        } catch (WorkUnavailable) {
            $streams = ['urls' => [], 'has_apps' => false];
        }
        $site = (string) $business->website;
        $result = WebsiteMatch::ga4($site, $streams['urls'], $streams['has_apps']);

        // Onboarding and several workers can check the same property concurrently.
        // Lock only after the network read and compare against the latest stored result.
        return DB::transaction(function () use ($business, $grant, $site, $started, $result) {
            $current = AgentToolGrant::forCustomer($business)->whereKey($grant->id)
                ->where('tool', 'ga4')->where('resource_id', $grant->resource_id)
                ->where('user_id', $grant->user_id)->lockForUpdate()->first();
            if (! $current) {
                throw new WorkUnavailable('access_changed', 'The selected Google property changed. Refresh your sources.');
            }
            $latest = self::saved($business, $current);
            if ($latest && $current->website_checked_at?->gt($started)) {
                return $latest;
            }
            if ($latest && $latest['status'] === 'mismatch' && $result['status'] === 'unverified') {
                return $latest;
            }

            // Persist only the bounded owner-facing result, never raw URIs or provider errors.
            $current->website_check = ['site' => hash('sha256', $site), 'result' => $result];
            AgentToolGrant::forCustomer($business)->whereKey($current->id)->toBase()->update([
                'website_checked_at' => $started, 'website_check' => $current->getAttributes()['website_check'],
            ]);

            return $result;
        });
    }

    /** Only enum values can leave the workspace with the report, even for a failed run. */
    public static function flags(AgentWorkItem $item): array
    {
        $flags = [];
        foreach (['ga4', 'search_console'] as $tool) {
            $state = $item->input_coverage[$tool]['website_status'] ?? null;
            if (in_array($state, ['mismatch', 'mixed', 'unverified'], true)) {
                $flags[$tool] = $state;
            }
        }

        return $flags ? ['website_warnings' => $flags] : [];
    }

    /** Fixed text only. Reports may be shared with an AI app that cannot see connection details. */
    public static function warning(string $tool, string $status): array
    {
        $name = $tool === 'ga4' ? 'Google Analytics' : 'Search Console';
        [$title, $detail] = match ($status) {
            'mismatch' => ["$name website mismatch", 'The selected property does not cover the workspace website. Its figures were excluded.'],
            'mixed' => ["$name combines multiple data streams", 'Property totals may include other websites or apps. Keep them separate from site-specific outcomes.'],
            default => ["$name website unverified", 'The property website could not be confirmed. These totals cannot establish performance for this website.'],
        };

        return ['severity' => 'warning', 'title' => $title, 'detail' => $detail,
            'recommendation' => "Check the $name property in Manage tool access and select one for this website before comparing results."];
    }
}
