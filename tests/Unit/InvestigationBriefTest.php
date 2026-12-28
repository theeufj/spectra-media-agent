<?php

namespace Tests\Unit;

use App\Services\AgentWork\Marketing\InvestigationBrief;
use App\Services\AgentWork\Marketing\InvestigationGoals;
use App\Services\AgentWork\Outcomes\Proposal;
use PHPUnit\Framework\TestCase;

final class InvestigationBriefTest extends TestCase
{
    private const PAGE = 'https://private.example/offer';

    private const TRAFFIC = ['GA4 sessions' => '52', 'GA4 key events' => '0'];

    private const INACTIVE = ['Google Ads activity' => 'No recorded activity'];

    public function test_overview_joins_all_seven_specialists_without_adding_shared_traffic_or_disclosing_source_text(): void
    {
        $result = $this->compose('overview', [
            'reporting_analyst' => $this->report(self::TRAFFIC + self::INACTIVE + ['private label' => 'private value']),
            'paid_media_manager' => $this->report(self::TRAFFIC + self::INACTIVE),
            'conversion_manager' => $this->report(self::TRAFFIC),
            'tag_manager' => $this->report(['Tag IDs' => '0']),
            'seo_auditor' => $this->report(['Search impressions' => '24', 'Search clicks' => '0']),
            'competitor_analyst' => $this->report([], ['Offer wording', 'private customer note'], ['target' => self::PAGE.' vs https://other.private.example']),
            'ad_creative_producer' => $this->report(['Headlines' => '5']),
        ]);
        $this->assertStringStartsWith('7 of 7', $result['summary']);
        $this->assertSame([
            'Verify conversion tracking before changing spend',
            'Check delivery before assigning credit',
            'Test a verified version of the offer',
            'Separate organic discovery from site traffic',
        ], array_column($result['findings'], 'title'));
        $this->assertStringContainsString('52 sessions', $result['findings'][0]['detail']);
        $this->assertStringContainsString('no matching tag', $result['findings'][0]['detail']);
        $this->assertEqualsCanonicalizing(InvestigationGoals::teamRoles('overview', []), array_unique(array_merge(...array_column($result['findings'], 'roles'))));
        $this->assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_overview_joins_follow_up_and_editorial_evidence_only_where_authorised(): void
    {
        $reports = [
            'conversion_manager' => $this->report(['Enquiries' => '7']),
            'crm_lifecycle_manager' => $this->report(['Deals without a next activity' => '2']),
            'social_media_manager' => $this->report(['Channels with open days' => '3']),
            'content_marketing_manager' => $this->report(['Contact path detected' => 'No']),
        ];
        $findings = $this->compose('overview', $reports)['findings'];
        $this->assertSame(['Check follow-up before increasing lead volume', 'Verify the destination before filling calendar gaps'], array_column($findings, 'title'));
        $this->assertStringContainsString('These groups may differ', $findings[0]['detail']);
        unset($reports['crm_lifecycle_manager'], $reports['social_media_manager']);
        $this->assertSame([], $this->compose('overview', $reports)['findings']);
    }

    public function test_repeated_reads_of_one_source_are_not_independent_support_for_a_finding(): void
    {
        foreach ([self::TRAFFIC, self::INACTIVE] as $reading) {
            $result = $this->compose('overview', [
                'paid_media_manager' => $this->report($reading),
                'reporting_analyst' => $this->report($reading),
            ]);
            $this->assertSame([], $result['findings']);
        }
    }

    public function test_conflicting_analytics_prevents_assuming_zero_key_events(): void
    {
        $reports = [
            'conversion_manager' => $this->report(self::TRAFFIC),
            'reporting_analyst' => $this->report(['GA4 key events' => '2'] + self::TRAFFIC),
            'tag_manager' => $this->report(['Tag IDs' => '0']),
        ];
        $result = $this->compose('conversion', $reports);
        $this->assertSame(['Reconcile the GA4 reports'], array_column($result['findings'], 'title'));
        $this->assertSame(['conversion_manager', 'reporting_analyst'], $result['findings'][0]['roles']);

        unset($reports['conversion_manager']);
        $reports['reporting_analyst']['metrics'][] = ['label' => 'GA4 key events', 'value' => '0'];
        $this->assertSame([], $this->compose('conversion', $reports)['findings']);
    }

    public function test_onboarding_is_checked_against_consent_and_not_inferred_from_site_traffic_or_won_deals(): void
    {
        $reports = [
            'conversion_manager' => $this->report(self::TRAFFIC + ['GA4 funnel' => 'onboarding'], ['GA4 funnel unavailable']),
            'reporting_analyst' => $this->report(self::TRAFFIC + ['HubSpot won deals' => '3']),
            'tag_manager' => $this->report(['Tag IDs' => '0']),
        ];
        $result = $this->compose('conversion', $reports);
        $this->assertSame(['Verify onboarding measurement with consent'], array_column($result['findings'], 'title'));
        $this->assertSame(['conversion_manager', 'tag_manager'], $result['findings'][0]['roles']);
        $this->assertStringContainsString('invitation acceptance to report view', $result['findings'][0]['detail']);
        unset($reports['tag_manager']);
        $this->assertSame([], $this->compose('conversion', $reports)['findings']);
    }

    public function test_traffic_growth_prompts_a_segmented_funnel_check_with_sampling_disclosed(): void
    {
        $reports = [
            'reporting_analyst' => $this->report(['GA4 sessions' => '1,234', 'GA4 key events' => '8'], ['More sessions without more GA4 key events']),
            'conversion_manager' => $this->report(['GA4 funnel completion' => '35.5%'], ['GA4 sampling']),
        ];
        $result = $this->compose('conversion', $reports);
        $this->assertSame('Check the journey taken by the extra traffic', $result['findings'][0]['title']);
        $this->assertStringContainsString('sampled', $result['findings'][0]['detail']);
        $this->assertStringContainsString('35.5% completion', $result['findings'][0]['detail']);

        $reports['reporting_analyst'] = $this->report(['GA4 sessions' => '52%', 'GA4 key events' => '0']);
        $reports['tag_manager'] = $this->report(['Tag IDs' => '0']);
        $this->assertSame([], $this->compose('conversion', $reports)['findings']);
    }

    public function test_distinct_pages_fixed_periods_and_local_dates_are_never_pooled(): void
    {
        foreach ([
            ['target' => self::PAGE.'-two'],
            ['target' => ''],
            ['timezone' => 'UTC'],
            ['started_at' => '2026-12-23T13:01:00Z'],
            ['period_start' => '2026-11-20', 'period_end' => '2026-11-26'],
            ['period_start' => '2026-11-20'],
        ] as $different) {
            $result = $this->compose('conversion', [
                'tag_manager' => $this->report(['Repeated IDs' => '1']),
                'conversion_manager' => $this->report(['Duplicate rows' => '2'], [], $different),
            ]);
            $this->assertSame(['Check the scope of each report'], array_column($result['findings'], 'title'));
        }
    }

    public function test_cross_check_prompts_a_trace_without_ascribing_duplicates_to_tags(): void
    {
        $result = $this->compose('conversion', [
            'tag_manager' => $this->report(['Repeated IDs' => '1']),
            'conversion_manager' => $this->report(['Extra confirmations' => '2']),
        ]);
        $this->assertSame('Trace one confirmation end to end', $result['findings'][0]['title']);
        $this->assertStringContainsString('separate causes', $result['findings'][0]['detail']);
    }

    public function test_account_conflicts_and_incomplete_ad_periods_prevent_attribution(): void
    {
        $reports = [
            'paid_media_manager' => $this->report(self::INACTIVE),
            'reporting_analyst' => $this->report(self::TRAFFIC + ['Google Ads attributed conversions' => '3']),
        ];
        $result = $this->compose('acquisition', $reports);
        $this->assertSame(['Reconcile the Google Ads account'], array_column($result['findings'], 'title'));

        $reports['paid_media_manager'] = $this->report(['Microsoft Advertising attributed conversions' => '3'], ['Microsoft Advertising · Incomplete week']);
        $result = $this->compose('acquisition', $reports);
        $this->assertSame(['Reconcile reporting dates before comparing channels'], array_column($result['findings'], 'title'));
    }

    public function test_provider_windows_are_checked_before_crediting_any_overlapping_conversions(): void
    {
        $totals = ['Google Ads attributed conversions' => '2', 'Microsoft Advertising attributed conversions' => '1'];
        $reports = [
            'paid_media_manager' => $this->report($totals + ['Google Ads period' => '2026-12-15 to 2026-12-21']),
            'reporting_analyst' => $this->report($totals + ['Google Ads period' => '2026-12-14 to 2026-12-20']),
        ];
        $this->assertSame(['Reconcile the Google Ads account'], array_column($this->compose('acquisition', $reports)['findings'], 'title'));

        $reports['reporting_analyst'] = $reports['paid_media_manager'];
        $result = $this->compose('acquisition', $reports);
        $this->assertSame(['Check where conversion credit overlaps'], array_column($result['findings'], 'title'));
        $this->assertStringNotContainsString('3 conversions', $result['findings'][0]['detail']);
    }

    public function test_message_and_search_questions_compare_their_own_specialists(): void
    {
        $reports = [
            'seo_auditor' => $this->report([], ['Search description']),
            'ad_creative_producer' => $this->report(['Headlines' => '5']),
            'competitor_analyst' => $this->report(['Changed signals' => '2']),
        ];
        $this->assertSame(['Align the search snippet and landing page'], array_column($this->compose('visibility', $reports)['findings'], 'title'));
        $this->assertSame(['Test a verified version of the offer'], array_column($this->compose('creative', $reports)['findings'], 'title'));
    }

    public function test_unavailable_or_superseded_work_cannot_contribute_findings_or_priorities(): void
    {
        $states = ['tag_manager' => 'stale', 'conversion_manager' => 'failed', 'reporting_analyst' => 'partial', 'paid_media_manager' => 'unavailable'];
        $report = $this->report(self::TRAFFIC + self::INACTIVE, [], ['actions' => [$this->action('private obsolete step')]]);
        $result = $this->compose('conversion', array_fill_keys(array_keys($states), $report), $states);
        $this->assertStringStartsWith('0 of 4', $result['summary']);
        $this->assertSame([], $result['priorities']);
        $this->assertSame(['Evidence is still missing'], array_column($result['findings'], 'title'));
        $this->assertSame(array_keys($states), $result['findings'][0]['roles']);
        $this->assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_preserves_owner_focus_and_outcomes_while_surfacing_only_allowlisted_open_steps(): void
    {
        $result = $this->compose('conversion', [
            'paid_media_manager' => $this->report([], [], ['actions' => [
                $this->action('Check spend'),
                $this->action('Dismissed', ['status' => 'dismissed']),
                $this->action('Closed', ['status' => 'closed']),
            ]]),
            'tag_manager' => $this->report([], [], ['actions' => [$this->action('Check tracking')]]),
            'conversion_manager' => $this->report([], [], ['actions' => [
                $this->action('Review change', ['status' => 'implemented', 'outcome' => 'worsened', 'priority' => 2]),
                $this->action('Owner focus', ['status' => 'approved', 'focused' => true, 'priority' => 3]),
            ]]),
        ]);
        $this->assertSame(['Owner focus', 'Review change', 'Check tracking', 'Check spend'], array_column($result['priorities'], 'title'));
        $this->assertSame('conversion_manager', $result['priorities'][0]['role']);
        $this->assertSame('worsened', $result['priorities'][1]['outcome']);
        $this->assertStringContainsString('Start with “Owner focus”', $result['summary']);
        $this->assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    private function compose(string $goal, array $reports, array $states = []): array
    {
        $tasks = array_map(static fn ($role) => [
            'role' => $role, 'status' => $states[$role] ?? 'completed', 'task' => 'private text',
        ], array_keys($reports));

        return (new InvestigationBrief)->compose($goal, $reports, $tasks);
    }

    private function report(array $metrics, array $warnings = [], array $overrides = []): array
    {
        return $overrides + [
            'target' => self::PAGE, 'timezone' => 'Australia/Sydney',
            'started_at' => '2026-12-23T12:59:00Z', 'finished_at' => '2026-12-23T13:02:00Z',
            'metrics' => array_map(static fn ($label, $value) => compact('label', 'value'), array_keys($metrics), $metrics),
            'findings' => array_map(static fn ($title) => ['title' => $title, 'severity' => 'warning', 'detail' => 'private detail'], $warnings),
            'actions' => [], 'summary' => 'private summary',
        ];
    }

    private function action(string $title, array $overrides = []): array
    {
        return $overrides + (array) new Proposal('private-key', $title, 'Observed', 'Check', 'Verify', 'high', 1) + [
            'status' => 'proposed', 'focused' => false, 'outcome' => null, 'due_at' => '2026-12-24T13:00:00Z',
            'current' => 'private data', 'role' => 'private role', 'baseline' => 'private raw value',
        ];
    }
}
