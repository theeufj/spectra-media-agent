<?php

namespace App\Services\AgentWork;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Services\AgentWork\Analysis\ManagedAdSignals;
use App\Services\AgentWork\Analysis\PerformanceWindow;
use App\Services\AgentWork\Connectors\ConnectorRegistry;
use App\Services\AgentWork\Connectors\HubSpotPipeline;
use App\Services\AgentWork\Connectors\SourceCoverage;
use App\Services\AgentWork\Connectors\WebsiteCheck;
use App\Services\AgentWork\Knowledge\ReportKnowledge;
use Carbon\CarbonImmutable;

/** Resolve the specific resources approved for a hire; never persist raw responses in work history. */
final class ToolReport
{
    public function __construct(private AgentTools $tools, private GoogleToolReader $google, private ToolInsights $insights, private SharedToolRead $shared, private ManagedAdRead $ads, private DirectAdAccess $directAds, private WebsiteCheck $websites) {}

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
        $adSources = array_intersect_key(['google_ads' => 'Google Ads', 'microsoft_ads' => 'Microsoft Advertising'], $grants);
        $bothAccounts = count($adSources) === 2;
        $inactive = [];
        $reviewGrant = null;
        $spendRole = in_array($hire->role, ['reporting_analyst', 'paid_media_manager'], true);
        $hasSpend = $hasClarity = false;
        // Read the role's primary source first on a cold cache. Preserve the
        // existing order for standard grants and the identity check above.
        $onboarding = isset($grants['ga4']) && GoogleFunnel::canReadOnboarding($hire, $grants['ga4']);
        if ($onboarding || $hire->role === 'crm_lifecycle_manager' || array_any($grants, fn ($grant) => ($grant->credentials['insights'] ?? false) === true)) {
            $priority = match ($hire->role) {
                'paid_media_manager', 'reporting_analyst' => ['google_ads', 'microsoft_ads', 'ga4', 'hubspot', 'clarity'],
                'crm_lifecycle_manager' => ['hubspot', ConnectorRegistry::FEEDS],
                'tag_manager' => ['gtm', 'ga4'],
                'seo_auditor' => ['search_console', 'ga4'],
                default => ['ga4', 'clarity', 'hubspot'],
            };
            $grants = array_replace(array_intersect_key(array_flip($priority), $grants), $grants);
        }
        $period = $end.':'.$hire->timezone;
        $merge = static function (array $signals) use (&$metrics, &$findings): void {
            array_push($metrics, ...$signals['metrics']);
            array_push($findings, ...$signals['findings']);
        };
        $metric = static function (string $label, string|int|float $value) use (&$metrics) {
            $metrics[] = ['label' => $label, 'value' => (string) $value];
        };
        $coverageByTool = $websiteWarnings = [];
        $excluded = [];
        $temporaryRead = false;
        foreach ($grants as $tool => $grant) {
            $coverage = SourceCoverage::snapshot($tool, $today);
            $readStarted = CarbonImmutable::now();
            $readIssue = null;
            try {
                if (! GoogleToolReader::currentClient($grant) || ! $grant->newQuery()->forCustomer($business)->whereKey($grant->id)->exists()) {
                    throw new WorkUnavailable('revoked', 'Access has been removed.');
                }
                $expanded = ($grant->credentials['insights'] ?? false) === true;
                if ($item->started_at && self::outOfTime($hire->role, $tool, now()->diffInSeconds($item->started_at, absolute: true))) {
                    ConnectorRegistry::record($grant, $readStarted, 'deferred');
                    $findings[] = ['severity' => 'warning', 'title' => 'Import deferred · '.str_replace('_', ' ', $tool),
                        'detail' => 'Earlier imports took longer than expected. This source is missing from the report.',
                        'recommendation' => 'Refresh the source to request another report.'];

                    continue;
                }
                $check = $this->websites->inspect($business, $grant);
                if ($check) {
                    $coverage['website_status'] = $check['status'];
                    if ($check['status'] !== 'matched') {
                        $websiteWarnings[] = WebsiteCheck::warning($tool, $check['status']);
                    }
                    if ($check['status'] === 'mismatch') {
                        $excluded[] = ConnectorRegistry::TOOLS[$tool][0];
                        $coverageByTool[$tool] = $coverage + ['complete' => false];
                        ConnectorRegistry::record($grant, $readStarted, 'partial', $coverage);

                        continue;
                    }
                }
                switch ($tool) {
                    case 'ga4':
                        $funnel = $onboarding ? 'onboarding' : ($grant->credentials['funnel'] ?? null);
                        if ($onboarding) {
                            $metric('GA4 funnel', 'onboarding');
                        }
                        if ($onboarding && ($check['status'] ?? null) !== 'matched') {
                            $readIssue = 'partial';
                            $findings[] = ['severity' => 'warning', 'title' => 'GA4 funnel unavailable',
                                'detail' => 'Onboarding needs a verified match between the property and the business website. No loss was inferred.',
                                'recommendation' => 'Verify the website and Analytics web streams, then refresh the report.'];
                        } elseif ($onboarding || ($expanded && $funnel)) {
                            try {
                                // An assignment-specific read must never enter the shared team cache.
                                $journey = $onboarding
                                    ? $this->google->conversionReport($grant, $start, $end, 'onboarding', $hire)
                                    : $this->shared->read($grant, $period.':'.$funnel,
                                        fn () => $this->google->conversionReport($grant, $start, $end, $funnel));
                                $merge($journey);
                            } catch (WorkUnavailable) {
                                $readIssue = 'partial';
                                $findings[] = ['severity' => 'warning', 'title' => 'GA4 funnel unavailable',
                                    'detail' => 'The ordered funnel could not be read. No drop-off was inferred.',
                                    'recommendation' => 'Check access to GA4 funnel reports and retry.'];
                            }
                        }
                        $traffic = $this->shared->read($grant, $period, fn () => $this->google->ga4($grant, $start, $end));
                        $metric('GA4 sessions', $traffic['sessions']);
                        $metric('GA4 users', $traffic['users']);
                        $metric('GA4 key events', $traffic['key_events']);
                        if (! $onboarding && $traffic['sessions'] > 0 && $traffic['key_events'] == 0) {
                            $findings[] = ['severity' => 'warning', 'title' => 'Traffic without key events',
                                'detail' => 'GA4 reported sessions but no key events during the period.',
                                'recommendation' => 'Check key event definitions and consent before interpreting this as lost sales.'];
                        }
                        if (isset($traffic['prior'])) {
                            $findings[] = self::trafficChange($traffic);
                        }
                        break;
                    case 'search_console':
                        $search = $this->shared->read($grant, $period, fn () => $this->google->searchConsole($grant, $start, $end));
                        $metric('Search clicks', $search['clicks']);
                        $metric('Search impressions', $search['impressions']);
                        $metric('Search click rate', $search['ctr_percent'].'%');
                        $metric('Average position', $search['average_position']);
                        break;
                    case 'gtm':
                        $gtm = $this->shared->read($grant, $period, fn () => $this->google->gtm($grant));
                        if ($hire->role === 'tag_manager' && isset($gtm['public_id'])) {
                            $inputs['container_id'] = $gtm['public_id'];
                        }
                        $metric('Live GTM version', $gtm['version']);
                        $metric('GTM tags', $gtm['tags']);
                        $metric('Paused tags', $gtm['paused_tags']);
                        $metric('GTM triggers', $gtm['triggers']);
                        break;
                    case 'clarity':
                        $export = app(ClarityExport::class)->read($grant);
                        $merge($export);
                        if (isset($export['retry_at'])) {
                            $readIssue = 'deferred';
                            $coverage['retry_at'] = $export['retry_at'];
                            $coverage['label'] = 'Clarity export limit reached. Retry after '.$export['retry_at'];
                            break;
                        }
                        $clarity = $export;
                        $coverage['collected_at'] = $export['collected_at'];
                        $coverage['label'] = 'Rolling 72 hours ending '.$export['collected_at'];
                        $findings[] = ['title' => 'Clarity reporting window', 'severity' => 'info',
                            'detail' => 'The project totals cover the 72 hours ending '.$export['collected_at'].'. Authorised agents can reuse this summary for six hours.',
                            'recommendation' => 'Compare non-overlapping windows before drawing conclusions about changes.'];
                        $hasClarity = true;
                        break;
                    case ConnectorRegistry::FEEDS:
                        $ledger = app(RevenueAttribution::class)->report($business, $grant->credentials['source_uuids'], $start, $end, $item);
                        $coverage = SourceCoverage::feeds($grant, $today);
                        if (! $ledger['complete'] || $coverage['missing']) {
                            $readIssue = 'partial';
                        }
                        if ($hire->role === 'crm_lifecycle_manager') {
                            $inputs['ledger_snapshot'] = $ledger;
                        } else {
                            $merge($ledger);
                        }
                        break;
                    case 'hubspot':
                        if ($hire->role === 'crm_lifecycle_manager') {
                            $inputs['pipeline_snapshot'] = $this->shared->read($grant, $period.':pipeline',
                                fn () => app(HubSpotPipeline::class)->read($hire, $grant));
                        }
                        $won = $this->shared->read($grant, $period, fn () => $this->insights->hubspot(app(HubSpotAccess::class)->agentToken($hire, $grant), $hire->timezone));
                        $metric('HubSpot won deals', $won);
                        break;
                    case 'microsoft_ads':
                    case 'google_ads':
                        $csv = isset($grant->credentials['direct'])
                            ? $this->directAds->export($business, $hire, $grant, $period)
                            : $this->ads->export($business, $grant, $period);
                        $coverage = SourceCoverage::advertising($tool, $today, $csv);
                        if ($coverage['missing'] || $coverage['openDay']) {
                            $readIssue = 'partial';
                        }
                        // An account-specific budget cannot be applied to two accounts,
                        // even if one provider is temporarily unavailable.
                        if ($bothAccounts || ($expanded && ! $spendRole)) {
                            $merge(ManagedAdSignals::forHire($hire, $tool, $csv));
                        } else {
                            $inputs['performance_csv'] = $csv;
                            $inputs['performance_source'] = $tool;
                        }
                        if (DirectAdAccess::canReviewCampaigns($hire, $grant)) {
                            $reviewGrant = $grant;
                        }
                        $hasSpend = true;
                        break;
                    case 'performance':
                        if (! isset($grants['google_ads']) && ! isset($grants['microsoft_ads'])) {
                            $inputs += $grant->credentials;
                            $coverage = SourceCoverage::advertising($tool, $today, $inputs['performance_csv']);
                            if ($coverage['missing'] || $coverage['openDay']) {
                                $readIssue = 'partial';
                            }
                        } else {
                            continue 2;
                        }
                        break;
                    case 'events':
                    case 'brief':
                    case 'budget':
                        $inputs += $grant->credentials;
                        break;
                }
                $coverageByTool[$tool] = $coverage + ['complete' => ! $readIssue && empty($coverage['missing'])];
                ConnectorRegistry::record($grant, $readStarted, $readIssue, $coverage);
            } catch (WorkUnavailable $e) {
                // Only a successful provider response with no daily rows confirms inactivity.
                $priorWindow = $tool === 'microsoft_ads' && $e->issueCode === 'microsoft_ads_empty_prior';
                if (isset($adSources[$tool]) && ($priorWindow || $e->issueCode === $tool.'_empty')) {
                    $coverage = SourceCoverage::advertising($tool, $today, null, $priorWindow);
                    $coverageByTool[$tool] = $coverage + ['complete' => ! $priorWindow];
                    ConnectorRegistry::record($grant, $readStarted, $priorWindow ? 'partial' : null, $coverage);
                    $provider = $adSources[$tool];
                    if ($priorWindow) {
                        $earlierMicrosoft = $e->getMessage();
                    }
                    $inactive[] = $provider;
                    $metric($provider.' activity', 'No recorded activity');
                    $findings[] = ['severity' => 'warning', 'title' => $provider.' · No recorded activity',
                        'detail' => $priorWindow ? $e->getMessage() : $provider.' returned no daily totals for the last 14 completed days.',
                        'recommendation' => 'Confirm the selected account and dates. If you expected ads to run, check campaign status, ad eligibility and billing.'];

                    continue;
                }
                // A mixed report may also have a throttled or permanently denied source.
                $temporaryRead = count($grants) === 1 && $readIssue === null && ! $websiteWarnings && $e->temporaryRead;
                ConnectorRegistry::record($grant, $readStarted, 'error');
                $findings[] = ['severity' => 'warning', 'title' => 'Could not read '.$grant->resource_name,
                    'detail' => $e->getMessage(), 'recommendation' => 'Check the selected resource and renew access if needed.'];
            }
        }

        $item->setAttribute('input_coverage', $coverageByTool);
        // Reuse the original export validators, reconciliation, spend analysis
        // and draft generator without placing sensitive inputs in hire settings.
        $context = clone $hire;
        $context->settings = $hire->settings + $inputs;
        $analyticsOnly = match ($hire->role) {
            'reporting_analyst' => ! isset($inputs['performance_csv']),
            'conversion_manager' => ! isset($inputs['events_csv']),
            default => false,
        };
        $feedReport = isset($ledger) && ! $hasSpend && ! isset($inputs['performance_csv'])
            && ($analyticsOnly || $hire->role === 'paid_media_manager');
        if ($feedReport) {
            $report = ['title' => $ledger['title'], 'summary' => $ledger['summary'], 'metrics' => [], 'findings' => []];
        } elseif ($spendRole && $inactive && count($inactive) === count($adSources)) {
            $activity = isset($earlierMicrosoft)
                ? ($bothAccounts ? 'No recorded activity in Google Ads for the last 14 completed days. ' : '').$earlierMicrosoft
                : 'No recorded activity in '.implode(' or ', $inactive).' for the last 14 completed days.';
            $paid = $hire->role === 'paid_media_manager';
            $report = ['title' => $paid ? 'Paid media performance review' : 'Weekly performance report',
                'summary' => $activity.($paid
                    ? ' Check whether delivery was expected. Without daily figures, we can’t calculate spend, budget pacing or cost per conversion.'
                    : ' Ad totals are unavailable. Keep other business results separate and check the reporting dates before attributing any traffic to ads.'),
                'metrics' => [], 'findings' => []];
        } elseif ($hire->role === 'paid_media_manager' && ! $hasSpend && ! isset($inputs['performance_csv'])) {
            throw new WorkUnavailable('missing_spend', 'Ad performance is unavailable. Check the linked account and refresh the import.');
        } elseif ($bothAccounts && $spendRole && $hasSpend) {
            $report = ['title' => $hire->role === 'paid_media_manager' ? 'Paid media performance review' : 'Weekly performance report',
                'summary' => 'Ad accounts are shown separately. Currencies and reporting days may differ, and both providers can claim the same conversion. A single budget cannot measure pacing across two accounts.',
                'metrics' => [], 'findings' => []];
        } elseif ($analyticsOnly) {
            if (! $hasSpend && ! $hasClarity && ! isset($traffic) && ! isset($won) && empty($journey['metrics'])) {
                if ($excluded) {
                    throw new WorkUnavailable('website_mismatch', implode(' and ', $excluded).' excluded because the property does not cover this website. Select the correct property in Manage tool access and retry.');
                }
                if (isset($coverageByTool['clarity']['retry_at'])) {
                    throw new WorkUnavailable('missing_metrics', 'Clarity reached its export limit and no other primary data was available. Retry after '.$coverageByTool['clarity']['retry_at'].'.');
                }
                throw new WorkUnavailable('missing_metrics', 'No connected data was available. Check your tool permissions and retry.', $temporaryRead);
            }
            $report = ['title' => $hire->role === 'conversion_manager' ? 'Conversion signals' : 'Weekly performance report',
                'summary' => $hire->role === 'conversion_manager'
                    ? 'These totals are separate signals. Sessions alone do not establish conversions. Anonymous event references are optional for matching individual bookings.'
                    : 'Each tool counts activity independently. Ad spend and cost per conversion require a connected ad account or performance export.',
                'metrics' => [], 'findings' => []];
        } elseif ($hire->monitored()) {
            // The monitor has already inspected every approved page. Append the
            // existing tool signals without making a second single-page request.
            $report = ['summary' => '', 'metrics' => [], 'findings' => []];
        } else {
            $report = $role->run($context, $item);
        }
        if ($onboarding) {
            $overview = $journey['summary'] ?? 'GA4 could not establish an onboarding completion or drop-off rate for this period.';
            if ($analyticsOnly && ! $feedReport) {
                $report['title'] = 'Onboarding funnel';
                $report['summary'] = $overview;
            } else {
                $report['summary'] = $overview.' '.$report['summary'];
            }
        }
        if ($hire->role === 'ad_creative_producer' && isset($inputs['performance_csv'])) {
            $window = PerformanceWindow::forHire($context);
            $metric('Ad clicks ('.$window->period.')', array_sum(array_column($window->days, 'clicks')));
            $metric('Ad conversions', array_sum(array_column($window->days, 'conversions')));
        }
        if (isset($grants['events']) && (isset($grants['hubspot']) || isset($grants['ga4']) || isset($grants['clarity']))) {
            $report['summary'] .= ' Individual reference matches use the saved export only. Live totals are separate signals.';
        }
        if (isset($ledger) && ! $feedReport && $hire->role !== 'crm_lifecycle_manager') {
            $report['summary'] .= ' '.$ledger['summary'].' Keep feed results separate from account totals to avoid counting the same spend twice.';
        }
        if (isset($traffic) || isset($search) || isset($won)) {
            $report['summary'] .= " Analytics, search and CRM totals cover {$start} to {$end} where available.";
        }
        if (isset($gtm)) {
            $report['summary'] .= ' Tag counts reflect the latest live version.';
        }
        $priority = $onboarding ? null : self::nextCheck($hire->role, $journey ?? [], $clarity ?? []);
        if ($priority) {
            array_unshift($findings, $priority);
        }
        // Account imports take priority. Partial campaign data never invalidates proven totals.
        if ($reviewGrant) {
            try {
                if ($item->started_at && self::outOfTime($hire->role, 'google_campaigns', now()->diffInSeconds($item->started_at, absolute: true))) {
                    throw new WorkUnavailable('deferred', 'Campaign review deferred.');
                }
                array_push($findings, ...$this->directAds->campaignReview($business, $hire, $reviewGrant));
            } catch (WorkUnavailable $e) {
                $findings[] = ['severity' => 'warning', 'title' => 'Import deferred · Google Ads campaign review unavailable',
                    'detail' => $e->issueCode === 'deferred' ? 'Earlier imports took longer than expected.' : 'Campaign results could not be verified. Account totals are shown separately.',
                    'recommendation' => 'Refresh Google Ads to retry before making campaign decisions.'];
            }
        }
        $report['metrics'] = [...$report['metrics'], ...$metrics];
        $report['findings'] = [...$websiteWarnings, ...$report['findings'], ...$findings];
        if ($excluded) {
            $report['summary'] .= ' Website mismatch. Excluded '.implode(' and ', $excluded).' from this report.';
        }

        if ($role instanceof SeoAuditor && ! $excluded) {
            $report = $role->withHubPerformance($hire, $report);
        }

        // These reports can be built entirely from aggregate tool data, without
        // calling the CSV role. Compare goals only after all metrics are present.
        if (in_array($hire->role, ['reporting_analyst', 'conversion_manager', 'paid_media_manager'], true)) {
            return app(ReportKnowledge::class)->apply($hire, $report);
        }

        return $report;
    }

    /** Reserve time within the 80-second job for the draft, site checks and persistence. */
    private static function outOfTime(string $role, string $tool, float $elapsed): bool
    {
        $allowance = match ($role) {
            'ad_creative_producer', 'competitor_analyst', 'social_media_manager', 'content_marketing_manager' => 41,
            'seo_auditor', 'tag_manager' => 50,
            default => 65,
        };
        $seconds = match ($tool) {
            'google_ads', 'microsoft_ads' => 35,
            'ga4' => 23,
            'google_campaigns' => 15,
            'hubspot' => $role === 'crm_lifecycle_manager' ? 35 : 15,
            'search_console', 'gtm' => 15,
            'clarity' => 10,
            default => 0,
        };

        return $seconds > 0 && $elapsed + $seconds > $allowance;
    }

    private static function trafficChange(array $traffic): array
    {
        $prior = $traffic['prior'];
        $flat = $traffic['sessions'] > $prior['sessions'] && $traffic['key_events'] <= $prior['key_events'];

        return [
            'severity' => $flat ? 'warning' : 'info',
            'title' => $flat ? 'More sessions without more GA4 key events' : 'GA4 traffic compared with the preceding week',
            'detail' => "Sessions moved from {$prior['sessions']} to {$traffic['sessions']} and key events from {$prior['key_events']} to {$traffic['key_events']}. Key events can repeat within a session.",
            'recommendation' => $flat
                ? 'Verify event tracking and consent first. Compare completion by landing page, device and traffic source before increasing spend.'
                : 'Compare event definitions and confirmed outcomes across both periods before drawing a conclusion about sales.',
        ];
    }

    /** The funnel locates a measured loss. Clarity gives a separate hypothesis to test. */
    private static function nextCheck(string $role, array $journey, array $clarity): ?array
    {
        $step = $journey['loss'] ?? null;
        $friction = $clarity['findings'][0] ?? null;
        if (($friction['severity'] ?? null) !== 'warning') {
            $friction = null;
        }
        if (! $step && ! $friction) {
            return null;
        }
        $detail = $step ? "The largest measured loss was {$step}." : '';
        if ($friction) {
            $detail = trim($detail.' '.$friction['detail']).' This is a site-wide signal. Check the affected pages before linking it to lost conversions.';
        }

        return [
            'title' => 'What to check first', 'severity' => 'info', 'detail' => $detail,
            'recommendation' => match ($role) {
                'seo_auditor' => 'Compare the top organic landing pages with the search intent they serve. Test whether the first screen answers the query and offers a clear next step.',
                'tag_manager' => 'Replay the journey in Tag Assistant and GA4 DebugView with consent enabled. Confirm each step fires once and in order before interpreting a loss.',
                'competitor_analyst' => 'Compare the effort and reassurance around each site’s call to action. Test one change on your site and measure completion. The competitor’s conversion rate is unknown.',
                'ad_creative_producer' => 'Compare the first ad headline with the landing page promise. Test one draft that names the next action explicitly and compare completed outcomes per click.',
                'paid_media_manager' => 'Separate paid landing pages by campaign and device. Check confirmed outcomes and tracking before adjusting spend.',
                'reporting_analyst' => 'Compare traffic mix and completion rates by source across the two weeks. Check confirmed outcomes separately and allow for reporting delays.',
                default => $step ? 'Verify the two events in order. Reproduce this transition on mobile and desktop, then test one change and measure the proportion reaching the next step.'
                    : $friction['recommendation'],
            },
        ];
    }
}
