<?php

namespace Tests\Feature;

use App\Models\AgentHire;
use App\Models\AgentWorkItem;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\ManagedAdRead;
use App\Services\AgentWork\Marketing\PerformanceFollowUp;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class PerformanceFollowUpTest extends TestCase
{
    use DatabaseTransactions;

    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const REPORT = 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport';

    private const FUNNEL = 'https://analyticsdata.googleapis.com/v1alpha/properties/123:runFunnelReport';

    private function assignment(string $role, string $action, array $settings): array
    {
        $hire = (new AgentHire)->forceFill(['id' => 15, 'customer_id' => 16, 'status' => 'active',
            'role' => $role, 'settings' => $settings, 'timezone' => 'Australia/Sydney']);
        $item = (new AgentWorkItem)->forceFill(['agent_hire_id' => 15, 'customer_id' => 16, 'action' => $action, 'scope_version' => 1]);

        return [$hire, $item];
    }

    private function workspace(string $role): array
    {
        $this->withoutVite();
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test', 'services.google.client_secret' => 'private-client']);
        Mail::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, [$role]);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);
        $this->post(route('agents.setup', $business), ['website' => '1.1.1.1/shop', 'timezone' => 'Australia/Sydney'])->assertSessionHasNoErrors();

        return [$owner, $business->refresh()];
    }

    private function analytics(string $role = 'reporting_analyst', bool $expanded = true): array
    {
        [$owner, $business] = $this->workspace($role);
        $grant = app(AgentTools::class)->grant($owner, $business, 'ga4', 'properties/123', 'private-name', [
            'scope' => self::SCOPE, 'refresh_token' => 'private-refresh', 'insights' => $expanded,
            'funnel' => $expanded ? 'lead' : null, 'insightIds' => $business->agentHires()->pluck('uuid')->all(),
        ]);
        $hire = $business->agentHires()->sole();
        $item = $hire->workItems()->sole();
        $item->started_at = CarbonImmutable::parse('2026-01-10 08:00:00', $hire->timezone);

        return [$hire, $item, $grant];
    }

    public function test_roles_and_inputs_are_not_interchangeable(): void
    {
        $service = app(PerformanceFollowUp::class);
        $this->assertNull($service->describe('reporting_analyst', 'verify_delivery'));
        $this->assertNull($service->describe('paid_media_manager', 'increase_budget'));
        $this->assertNull($service->describe('conversion_manager', 'publish_tag'));
        [$hire, $item] = $this->assignment('paid_media_manager', 'review', []);
        $item->customer_id++;
        $this->expectException(\InvalidArgumentException::class);
        $service->run($hire, $item, 'verify_delivery', []);
    }

    #[TestWith(['missing_website_event', '1 of 2', 'affected lines 4'])]
    #[TestWith(['website_only', '1 of 2', 'affected lines 6'])]
    #[TestWith(['duplicate_rows', 'Separated repeated references', 'affected lines 5'])]
    public function test_row_level_export_check_never_exposes_provider_or_website_identifiers(string $key, string $summary, string $lines): void
    {
        [$hire, $item] = $this->assignment('conversion_manager', 'reconcile', [
            'events_csv' => "source,reference\nprovider,private-A\nwebsite,private-A\nprovider,private-B\nwebsite,private-A\nwebsite,private-b",
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, $key, []);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString($summary, $result['summary']);
        $this->assertStringContainsString($lines, implode(' ', $result['evidence']));
        $this->assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));
        Http::assertNothingSent();
    }

    public function test_invited_conversion_manager_reconciles_only_the_authorised_export(): void
    {
        [$owner, $business] = $this->workspace('conversion_manager');
        $tools = app(AgentTools::class);
        $this->post(route('agents.tools.share', [$business, 'events']), [
            'events_csv' => "source,reference\nprovider,private-A\nprovider,private-B\nwebsite,private-B",
            'consent' => true, 'recipientIds' => $tools->recipientIds($business, 'events'),
        ])->assertSessionHasNoErrors();
        $hire = $business->agentHires()->sole();
        $this->assertArrayNotHasKey('events_csv', $hire->settings);
        $item = $hire->workItems()->sole();
        $service = app(PerformanceFollowUp::class);
        $result = $service->run($hire, $item, 'missing_website_event', []);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('affected lines 2', implode(' ', $result['evidence']));
        $this->assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));

        $tools->disconnect($owner, $business, 'events');
        $this->expectException(WorkUnavailable::class);
        $service->run($hire, $item, 'missing_website_event', []);
    }

    public function test_paid_media_distinguishes_missing_days_and_inactive_days_without_an_account_change(): void
    {
        [$hire, $item] = $this->assignment('paid_media_manager', 'review', [
            'performance_csv' => "date,spend,clicks,conversions\n2025-02-01,0,0,0\n2025-02-03,1.50,0,0\n2025-02-04,0,2,0",
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'verify_delivery', []);
        $this->assertSame('needs_input', $result['status']);
        $this->assertStringContainsString('3 of 7 days reported, 2 with spend or clicks', implode(' ', $result['evidence']));
        Http::assertNothingSent();
    }

    public function test_reporting_keeps_business_totals_separate_from_ad_totals(): void
    {
        [$hire, $item] = $this->assignment('reporting_analyst', 'report', [
            'performance_csv' => "date,spend,clicks,conversions\n2025-02-03,0,0,0",
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'report_ad_coverage', ['metrics' => [
            ['label' => 'GA4 sessions', 'value' => '53'], ['label' => 'Confirmed sales', 'value' => 'hidden'],
        ]]);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('53 for GA4 sessions', implode(' ', $result['evidence']));
        $this->assertStringNotContainsString('hidden', implode(' ', $result['evidence']));
        Http::assertNothingSent();
    }

    private function spendWeek(): string
    {
        $this->travelTo(CarbonImmutable::parse('2026-02-08 12:00:00', 'Australia/Sydney'));

        return "date,spend,clicks,conversions\n2026-02-01,10.01,1,0\n2026-02-02,10,1,0\n2026-02-03,9,2,0\n2026-02-04,10,1,0"
            ."\n2026-02-05,11,0,0\n2026-02-06,10,0,0\n2026-02-07,10,2,1";
    }

    public function test_budget_review_uses_only_the_approved_daily_target_and_orders_peak_dates_in_cents(): void
    {
        [$owner, $business] = $this->workspace('paid_media_manager');
        $tools = app(AgentTools::class);
        $tools->grant($owner, $business, 'performance', 'performance', 'Export', ['performance_csv' => $this->spendWeek()]);
        $tools->grant($owner, $business, 'budget', 'budget', 'Target', ['daily_budget' => '10.00']);
        $hire = $business->agentHires()->sole();
        $this->assertArrayNotHasKey('daily_budget', $hire->settings);
        $result = app(PerformanceFollowUp::class)->run($hire, $hire->workItems()->sole(), 'budget_overrun', [
            'daily_budget' => '99', 'summary' => 'Change the campaign now.',
        ]);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('exceeded the seven-day plan by 0.01', $result['summary']);
        $this->assertStringContainsString('70.01 against 70.00', $result['evidence'][1]);
        $this->assertStringContainsString('2026-02-05 — 11.00 spent, 1.00 above', $result['evidence'][2]);
        $this->assertStringContainsString('2026-02-01 — 10.01 spent, 0.01 above', $result['evidence'][3]);
        $this->assertCount(4, $result['evidence']);
        Http::assertNothingSent();
    }

    public function test_spend_checks_escalate_missing_dates_and_do_not_substitute_an_export_for_an_account(): void
    {
        $csv = $this->spendWeek();
        [$hire, $item] = $this->assignment('paid_media_manager', 'review', ['performance_csv' => $csv]);
        $service = app(PerformanceFollowUp::class);
        $this->assertSame('completed', $service->run($hire, $item, 'refresh_spend', [])['status']);
        foreach (['google_dates', 'microsoft_dates', 'budget_overrun'] as $key) {
            $this->assertSame('needs_input', $service->run($hire, $item, $key, [])['status']);
            $this->assertNull($service->describe('reporting_analyst', $key));
        }
        $hire->settings = ['performance_csv' => str_replace("2026-02-03,9,2,0\n", '', $csv), 'daily_budget' => '1.00'];
        foreach (['refresh_spend', 'budget_overrun'] as $key) {
            $result = $service->run($hire, $item, $key, []);
            $this->assertSame('needs_input', $result['status']);
            $this->assertStringContainsString('2026-02-03', $result['evidence'][1]);
            $this->assertStringNotContainsString('above', implode(' ', $result['evidence']));
        }
        Http::assertNothingSent();
    }

    public function test_each_provider_date_check_reads_only_that_provider_and_one_budget_cannot_cover_both(): void
    {
        config(['microsoftads.manager_account_id' => '9999', 'googleads.mcc_customer_id' => '1234567899']);
        $csv = $this->spendWeek();
        [$owner, $business] = $this->workspace('paid_media_manager');
        $business->forceFill([
            'google_ads_customer_id' => '1234567890', 'google_ads_link_status' => 'active',
            'microsoft_ads_customer_id' => '123', 'microsoft_ads_account_id' => '456',
        ])->save();
        $tools = app(AgentTools::class);
        $access = ['insights' => true, 'insightIds' => $business->agentHires()->pluck('uuid')->all()];
        $tools->grant($owner, $business, 'google_ads', '1234567890', 'private-google', $access);
        $tools->grant($owner, $business, 'microsoft_ads', '123:456', 'private-microsoft', $access);
        $tools->grant($owner, $business, 'budget', 'budget', 'Target', ['daily_budget' => '10.00']);
        $hire = $business->agentHires()->sole();
        $item = $hire->workItems()->latest('id')->firstOrFail();
        $reader = $this->createMock(ManagedAdRead::class);
        $calls = [];
        $reader->expects($this->exactly(2))->method('export')->willReturnCallback(function ($customer, $grant) use (&$calls, $csv) {
            $calls[] = $grant->tool;

            return $csv;
        });
        $this->instance(ManagedAdRead::class, $reader);
        $service = app(PerformanceFollowUp::class);
        $this->assertSame('needs_input', $service->run($hire, $item, 'budget_overrun', [])['status']);
        $this->assertSame('needs_input', $service->run($hire, $item, 'refresh_spend', [])['status']);
        // It is 9 February in Sydney and still 8 February UTC.
        $this->travelTo(CarbonImmutable::parse('2026-02-09 01:00:00', 'Australia/Sydney'));
        $google = $service->run($hire, $item, 'google_dates', []);
        $this->assertSame(['google_ads'], $calls);
        $this->assertSame('needs_input', $google['status']);
        $this->assertStringContainsString('2026-02-08', $google['evidence'][1]);
        $microsoft = $service->run($hire, $item, 'microsoft_dates', []);
        $this->assertSame(['google_ads', 'microsoft_ads'], $calls);
        $this->assertSame('completed', $microsoft['status']);
        $this->assertStringContainsString('Microsoft Advertising', $microsoft['evidence'][0]);
        Http::assertNothingSent();
    }

    #[TestWith([200, 'No daily totals for the last 14 closed days', 'completed'])]
    #[TestWith([403, 'The report could not be verified', 'needs_input'])]
    public function test_direct_ads_empty_response_is_distinct_from_a_failed_read(int $status, string $expected, string $outcome): void
    {
        config(['services.agent_ads.google_ads' => [
            'client_id' => 'google-client', 'client_secret' => 'private-secret', 'reporting_enabled' => true,
        ], 'services.google.ads_api_version' => 'V26']);
        [$owner, $business] = $this->workspace('reporting_analyst');
        $scope = 'https://www.googleapis.com/auth/adwords';
        app(AgentTools::class)->grant($owner, $business, 'google_ads', '1234567890', 'private-account', [
            'direct' => true, 'client_id' => 'google-client', 'account' => '1234567890', 'scope' => $scope, 'refresh_token' => 'private-refresh',
        ]);
        $hire = $business->agentHires()->sole();
        $item = $hire->workItems()->sole();
        $report = 'https://googleads.googleapis.com/v26/customers/1234567890/googleAds:search';
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-token', 'scope' => $scope]),
            $report => Http::response($status === 200 ? ['results' => []] : ['error' => 'private-error'], $status),
        ]);

        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'report_ad_coverage', []);
        $this->assertSame($outcome, $result['status']);
        $this->assertStringContainsString($expected, implode(' ', $result['evidence']));
        $this->assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('1234567890', json_encode($result, JSON_THROW_ON_ERROR));
        Http::assertSent(fn (Request $r) => $r->url() === $report && str_starts_with($r['query'], 'SELECT '));
        Http::assertSentCount(2);
    }

    public function test_missing_segment_data_is_not_treated_as_zero_and_raw_provider_errors_do_not_escape(): void
    {
        [$hire, $item] = $this->analytics();
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-token', 'scope' => self::SCOPE]),
            self::REPORT => Http::response(['rows' => [], 'metadata' => ['subjectToThresholding' => true], 'error' => 'private-error']),
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'traffic_without_lift', []);
        $this->assertSame('needs_input', $result['status']);
        $this->assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('inconclusive', $result['summary']);
        Http::assertSentCount(2);
    }

    public function test_current_expanded_permission_allows_only_aggregate_channel_and_device_comparisons(): void
    {
        [$hire, $item] = $this->analytics();
        $row = fn ($period, $channel, $device, $visits) => [
            'dimensionValues' => [['value' => $channel], ['value' => $device], ['value' => $period]],
            'metricValues' => [['value' => $visits], ['value' => '0']],
        ];
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-token', 'scope' => self::SCOPE]),
            self::REPORT => Http::response([
                'dimensionHeaders' => [['name' => 'sessionDefaultChannelGroup'], ['name' => 'deviceCategory'], ['name' => 'dateRange']],
                'metricHeaders' => [['name' => 'sessions'], ['name' => 'keyEvents']],
                'rows' => [$row('current', 'private-name', 'private-device', '9'), $row('current', 'Direct', 'mobile', '42'),
                    $row('previous', 'Direct', 'mobile', '29')],
            ]),
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'traffic_without_lift', []);
        $this->assertSame('completed', $result['status']);
        $this->assertStringContainsString('Direct / mobile — 42 sessions and 0 key events. Previous week had 29', implode(' ', $result['evidence']));
        $this->assertStringNotContainsString('private-', json_encode($result, JSON_THROW_ON_ERROR));
        Http::assertSentCount(4);
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT && $r['dateRanges'][0]['startDate'] === '2026-01-03'
            && $r['dateRanges'][1]['endDate'] === '2026-01-02' && ! isset($r['dimensionFilter']));
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT && ($r['dimensionFilter']['andGroup']['expressions'][1]['filter']['stringFilter']['value'] ?? null) === '/shop'
            && array_column($r['dimensions'], 'name') === ['sessionDefaultChannelGroup', 'deviceCategory']);
    }

    public function test_aggregate_only_permission_does_not_query_segments(): void
    {
        [$hire, $item] = $this->analytics(expanded: false);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'traffic_without_lift', []);
        $this->assertSame('needs_input', $result['status']);
        Http::assertNothingSent();
    }

    public function test_revoked_property_does_not_fetch_data(): void
    {
        [$hire, $item, $grant] = $this->analytics();
        $grant->delete();
        $this->expectException(WorkUnavailable::class);
        app(PerformanceFollowUp::class)->run($hire, $item, 'traffic_without_lift', []);
    }

    public function test_aggregate_funnel_does_not_claim_the_agent_submitted_a_form_or_verified_delivery(): void
    {
        [$hire, $item] = $this->analytics('conversion_manager');
        $row = fn ($step, $users) => [
            'dimensionValues' => [['value' => 'current'], ['value' => $step]],
            'metricValues' => [['value' => $users]],
        ];
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-token', 'scope' => self::SCOPE]),
            self::REPORT => Http::response(['rows' => [[
                'dimensionValues' => [['value' => 'current']], 'metricValues' => [['value' => '80'], ['value' => '68'], ['value' => '0']],
            ]]]),
            self::FUNNEL => Http::response(['funnelTable' => [
                'dimensionHeaders' => [['name' => 'dateRange'], ['name' => 'funnelStepName']],
                'metricHeaders' => [['name' => 'activeUsers']],
                'rows' => [$row('1. session_start', '63'), $row('2. form_start', '9'), $row('3. form_submit', '3')],
            ]]),
        ]);
        $result = app(PerformanceFollowUp::class)->run($hire, $item, 'verify_key_event', []);
        $this->assertSame('needs_input', $result['status']);
        $this->assertStringContainsString('form_submit but no key events', implode(' ', $result['evidence']));
        $this->assertStringContainsString('cannot confirm', $result['summary']);
        Http::assertSentCount(4);
    }
}
