<?php

namespace Tests\Unit;

use App\Services\AgentWork\Outcomes\MonitoringInvestigations;
use PHPUnit\Framework\TestCase;

final class MonitoringInvestigationsTest extends TestCase
{
    private function report(array $metrics, array $warnings = []): array
    {
        $report = ['metrics' => [], 'findings' => [], 'knowledge_guidance' => 'PRIVATE note'];
        foreach ($metrics as $label => $value) {
            $report['metrics'][] = compact('label', 'value');
        }
        foreach ($warnings as $title) {
            $report['findings'][] = ['title' => $title, 'severity' => 'warning', 'detail' => 'PRIVATE raw finding'];
        }

        return $report;
    }

    public function test_seo_restrictions_take_precedence_over_copy_and_prior_counts_are_preserved(): void
    {
        $previous = $this->report(['Images missing alt' => '2']);
        $report = $this->report(['Critical findings' => '1', 'Images missing alt' => '5'], ['Indexing restriction found', 'Page title']);
        $actions = (new MonitoringInvestigations)->investigate('seo_auditor', $report, $previous);

        $this->assertSame(['indexing_restriction', 'image_descriptions'], array_column($actions, 'key'));
        $this->assertSame(1, $actions[0]->priority);
        $this->assertStringContainsString('private pages', $actions[0]->action);
        $this->assertStringContainsString('2', $actions[1]->evidence);
        $this->assertSame('Images missing alt', $actions[1]->metric);
        $this->assertSame('down', $actions[1]->direction);
    }

    public function test_search_visibility_never_treats_missing_clicks_as_zero_or_a_property_as_a_page(): void
    {
        $service = new MonitoringInvestigations;
        $report = $this->report(['Search impressions' => '401']);
        $this->assertSame([], $service->investigate('seo_auditor', $report, null));
        $report['metrics'][] = ['label' => 'Search clicks', 'value' => '0'];
        $action = $service->investigate('seo_auditor', $report, null)[0];
        $this->assertStringContainsString('401 impressions', $action->evidence);
        $this->assertStringContainsString('selected property', $action->evidence);
        $report['metrics'][] = ['label' => 'Search clicks', 'value' => '4'];
        $this->assertSame([], $service->investigate('seo_auditor', $report, null));
    }

    public function test_tag_check_correlates_public_source_and_live_inventory_without_exposing_identifiers(): void
    {
        $service = new MonitoringInvestigations;
        $report = $this->report(['Tag IDs' => '0', 'Script IDs' => 'PRIVATE', 'GTM tags' => '4'], ['Tag script not found']);
        $actions = $service->investigate('tag_manager', $report, $this->report(['Tag IDs' => '1']));

        $this->assertSame('check_installation', $actions[0]->key);
        $this->assertStringContainsString('4 tags', $actions[0]->evidence);
        $this->assertStringContainsString('Tag Assistant', $actions[0]->action);
        $this->assertStringNotContainsString('PRIVATE', json_encode($actions, JSON_THROW_ON_ERROR));

        $duplicates = $service->investigate('tag_manager', $this->report(['Repeated IDs' => '2']), null);
        $this->assertSame('Repeated IDs', $duplicates[0]->metric);
        $this->assertSame('down', $duplicates[0]->direction);
    }

    public function test_monitor_reopened_issues_need_follow_up_and_a_clean_recheck_needs_no_more_work(): void
    {
        $service = new MonitoringInvestigations;
        $report = $this->report(['Open issues' => '3', 'Reopened' => '1']);
        $actions = $service->investigate('tag_manager', $report, null);
        $this->assertSame(1, $actions[0]->priority);
        $this->assertSame('Open issues', $actions[0]->metric);

        $clean = $this->report(['Open issues' => '0', 'Journey tests' => '4 completed']);
        $this->assertSame([], $service->investigate('tag_manager', $clean, $report));
    }

    public function test_consent_review_does_not_repeat_the_monitored_url_or_claim_live_delivery(): void
    {
        $report = $this->report(['Open issues' => '1']);
        $report['findings'][] = ['title' => 'Open · Event request attempted after consent denial · /PRIVATE', 'severity' => 'critical'];
        $actions = (new MonitoringInvestigations)->investigate('tag_manager', $report, null);
        $this->assertSame('consent_denied', $actions[0]->key);
        $this->assertSame(1, $actions[0]->priority);
        $this->assertStringContainsString('blocks delivery', $actions[0]->evidence);
        $this->assertStringNotContainsString('PRIVATE', json_encode($actions, JSON_THROW_ON_ERROR));
    }

    public function test_no_ads_activity_prompts_delivery_checks_only_for_confirmed_inactive_accounts(): void
    {
        $service = new MonitoringInvestigations;
        $report = $this->report(['Google Ads activity' => 'No recorded activity'], ['Could not read PRIVATE']);
        $actions = $service->investigate('paid_media_manager', $report, null);
        $this->assertSame(['verify_delivery'], array_column($actions, 'key'));
        $this->assertStringContainsString('Google Ads', $actions[0]->evidence);
        $this->assertStringNotContainsString('Microsoft', $actions[0]->evidence);
        $this->assertStringContainsString('eligibility', $actions[0]->action);
        $this->assertNull($actions[0]->metric);

        $report['metrics'][] = ['label' => 'Microsoft Advertising activity', 'value' => 'No recorded activity'];
        $both = $service->investigate('paid_media_manager', $report, null);
        $this->assertCount(1, $both);
        $this->assertStringContainsString('Microsoft Advertising', $both[0]->evidence);
        $this->assertStringNotContainsString('PRIVATE', json_encode($both, JSON_THROW_ON_ERROR));
    }

    public function test_treat_each_providers_attribution_separately(): void
    {
        $report = $this->report(
            ['Google Ads attributed conversions' => '2', 'Microsoft Advertising attributed conversions' => '0'],
            ['Google Ads · More clicks without more conversions', 'Microsoft Advertising · Activity without recorded conversions'],
        );
        $actions = (new MonitoringInvestigations)->investigate('paid_media_manager', $report, null);
        $this->assertSame(['Google Ads attributed conversions', 'Microsoft Advertising attributed conversions'], array_column($actions, 'metric'));
        $this->assertSame(['up', 'up'], array_column($actions, 'direction'));
    }

    public function test_partial_account_data_does_not_make_the_other_providers_results_unusable(): void
    {
        $report = $this->report(
            ['Google Ads attributed conversions' => '2', 'Microsoft Advertising attributed conversions' => '0'],
            ['Google Ads · Fewer attributed conversions', 'Microsoft Advertising · Incomplete week', 'Microsoft Advertising · Activity without recorded conversions'],
        );
        $actions = (new MonitoringInvestigations)->investigate('paid_media_manager', $report, null);
        $this->assertSame(['google_attribution', 'microsoft_dates'], array_column($actions, 'key'));
        $this->assertNull($actions[1]->metric);
    }

    public function test_rounded_pacing_does_not_hide_an_overrun_and_stale_exports_prompt_a_refresh(): void
    {
        $service = new MonitoringInvestigations;
        $report = $this->report(['Budget used' => '100.0%'], ['0.01 above plan']);
        $this->assertSame('budget_overrun', $service->investigate('paid_media_manager', $report, null)[0]->key);
        $report['findings'][] = ['title' => 'Incomplete week', 'severity' => 'warning'];
        $this->assertSame(['refresh_spend'], array_column($service->investigate('paid_media_manager', $report, null), 'key'));
    }

    public function test_competitor_changes_are_separate_from_baselines_and_never_copy_page_content(): void
    {
        $service = new MonitoringInvestigations;
        $first = $this->report(['Changed signals' => 'First check']);
        $this->assertSame('competitor_baseline', $service->investigate('competitor_analyst', $first, null)[0]->key);
        $unchanged = $this->report(['Changed signals' => '0']);
        $this->assertSame([], $service->investigate('competitor_analyst', $unchanged, $first));

        $report = $this->report(['Changed signals' => '2', 'Competitor' => 'https://PRIVATE'], ['Call to action', 'PRIVATE']);
        $actions = $service->investigate('competitor_analyst', $report, $unchanged);
        $this->assertSame('positioning_review', $actions[0]->key);
        $this->assertStringContainsString('2 of 4', $actions[0]->evidence);
        $this->assertStringContainsString('call to action', $actions[0]->evidence);
        $this->assertStringNotContainsString('PRIVATE', json_encode($actions, JSON_THROW_ON_ERROR));
    }
}
