<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use App\Services\GoogleAds\AgentAdPerformance;
use App\Services\MicrosoftAds\AgentAdPerformance as MicrosoftAdPerformance;
use Carbon\CarbonImmutable;

/** Resolve the specific resources approved for a hire; never persist raw responses in work history. */
final class ToolReport
{
    public function __construct(private AgentTools $tools, private GoogleToolReader $google, private ToolInsights $insights) {}

    public function run(RunnableAgent $role, AgentHire $hire, AgentWorkItem $item): array
    {
        $business = $hire->customer;
        if (! $business instanceof Customer) {
            throw new WorkUnavailable('missing_business', 'This workspace is no longer available.');
        }
        $grants = $this->tools->forHire($hire, $business);
        if (array_map(fn ($grant) => $grant->id, $grants) != $hire->settings['tool_ids']) {
            throw new WorkUnavailable('access_changed', 'Tool access changed. Review your sharing settings.');
        }
        $today = CarbonImmutable::today($hire->timezone);
        $start = $today->subWeek()->toDateString();
        $end = $today->subDay()->toDateString();
        $findings = $metrics = [];
        $inputs = [];
        $metric = static function (string $label, string|int|float $value) use (&$metrics) {
            $metrics[] = ['label' => $label, 'value' => (string) $value];
        };
        foreach ($grants as $tool => $grant) {
            try {
                if (! $grant->newQuery()->forCustomer($business)->whereKey($grant->id)->exists()) {
                    throw new WorkUnavailable('revoked', 'Access has been removed.');
                }
                switch ($tool) {
                    case 'ga4':
                        $traffic = $this->google->ga4($grant, $start, $end);
                        $metric('GA4 sessions', $traffic['sessions']);
                        $metric('GA4 users', $traffic['users']);
                        $metric('GA4 key events', $traffic['key_events']);
                        if ($traffic['sessions'] > 0 && $traffic['key_events'] == 0) {
                            $findings[] = ['severity' => 'warning', 'title' => 'Traffic without key events',
                                'detail' => 'GA4 reported sessions but no key events during the period.',
                                'recommendation' => 'Check key event definitions and consent before interpreting this as lost sales.'];
                        }
                        break;
                    case 'search_console':
                        $search = $this->google->searchConsole($grant, $start, $end);
                        $metric('Search clicks', $search['clicks']);
                        $metric('Search impressions', $search['impressions']);
                        $metric('Search click rate', $search['ctr_percent'].'%');
                        $metric('Average position', $search['average_position']);
                        break;
                    case 'gtm':
                        $gtm = $this->google->gtm($grant);
                        if (isset($gtm['public_id'])) {
                            $inputs['container_id'] = $gtm['public_id'];
                        }
                        $metric('Live GTM version', $gtm['version']);
                        $metric('GTM tags', $gtm['tags']);
                        $metric('Paused tags', $gtm['paused_tags']);
                        $metric('GTM triggers', $gtm['triggers']);
                        break;
                    case 'clarity':
                        $metric('Clarity sessions (72h)', $this->insights->clarity($grant->credentials['token']));
                        break;
                    case 'hubspot':
                        $metric('HubSpot won deals', $this->insights->hubspot(app(HubSpotAccess::class)->token($grant), $hire->timezone));
                        break;
                    case 'microsoft_ads':
                    case 'google_ads':
                        // Fetch from exactly one managed source. An old CSV must not
                        // silently replace a failing live import or change currency.
                        $inputs['performance_csv'] = $tool === 'microsoft_ads'
                            ? (new MicrosoftAdPerformance($business))->export($grant)
                            : (new AgentAdPerformance($business))->export($grant);
                        $inputs['performance_source'] = $tool;
                        break;
                    case 'performance':
                        if (! isset($grants['google_ads']) && ! isset($grants['microsoft_ads'])) {
                            $inputs += $grant->credentials;
                        }
                        break;
                    case 'events':
                    case 'brief':
                    case 'budget':
                        $inputs += $grant->credentials;
                        break;
                }
            } catch (WorkUnavailable $e) {
                $findings[] = ['severity' => 'warning', 'title' => 'Could not read '.$grant->resource_name,
                    'detail' => $e->getMessage(), 'recommendation' => 'Check the selected resource and renew access if needed.'];
            }
        }

        // Reuse the original export validators, reconciliation, spend analysis
        // and draft generator without placing sensitive inputs in hire settings.
        $context = clone $hire;
        $context->settings = $hire->settings + $inputs;
        $analyticsOnly = match ($hire->role) {
            'reporting_analyst' => ! isset($inputs['performance_csv']),
            'conversion_manager' => ! isset($inputs['events_csv']),
            default => false,
        };
        if ($hire->role === 'paid_media_manager' && ! isset($inputs['performance_csv'])) {
            throw new WorkUnavailable('missing_spend', 'Ad performance is unavailable. Check the linked account and refresh the import.');
        }
        if ($analyticsOnly) {
            if (! $metrics) {
                throw new WorkUnavailable('missing_metrics', 'No connected data was available. Check your tool permissions and retry.');
            }
            $report = ['title' => $hire->role === 'conversion_manager' ? 'Conversion signals' : 'Weekly performance report',
                'summary' => $hire->role === 'conversion_manager'
                    ? 'These totals are separate signals. Sessions alone do not establish conversions. Anonymous event references are optional for matching individual bookings.'
                    : 'Each tool counts activity independently. Ad spend and cost per conversion require a managed account or performance export.',
                'metrics' => [], 'findings' => []];
        } else {
            $report = $role->run($context, $item);
        }
        if ($hire->role === 'ad_creative_producer' && isset($inputs['performance_csv'])) {
            $window = PerformanceWindow::forHire($context);
            $metric('Ad clicks ('.$window->period.')', array_sum(array_column($window->days, 'clicks')));
            $metric('Ad conversions', array_sum(array_column($window->days, 'conversions')));
        }
        if (isset($grants['events']) && (isset($grants['hubspot']) || isset($grants['ga4']) || isset($grants['clarity']))) {
            $report['summary'] .= ' Individual reference matches use the saved export only. Live totals are separate signals.';
        }
        if (isset($traffic) || isset($search) || isset($grants['hubspot'])) {
            $report['summary'] .= " Analytics, search and CRM totals cover {$start} to {$end} where available.";
        }
        if (isset($gtm)) {
            $report['summary'] .= ' Tag counts reflect the latest live version.';
        }
        $report['metrics'] = [...$report['metrics'], ...$metrics];
        $report['findings'] = [...$report['findings'], ...$findings];

        // These reports can be built entirely from aggregate tool data, without
        // calling the CSV role. Compare goals only after all metrics are present.
        if (in_array($hire->role, ['reporting_analyst', 'conversion_manager', 'paid_media_manager'], true)) {
            return app(ReportKnowledge::class)->apply($hire, $report);
        }

        return $report;
    }
}
