<?php

namespace Tests\Feature;

use App\Models\AgentToolGrant;
use App\Models\User;
use App\Services\AgentWork\AgentTools;
use App\Services\AgentWork\GoogleFunnel;
use App\Services\AgentWork\GoogleToolReader;
use App\Services\AgentWork\WorkspaceInvitations;
use App\Services\AgentWork\WorkUnavailable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentGoogleFunnelTest extends TestCase
{
    use DatabaseTransactions;

    private const TOKEN = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    private const REPORT = 'https://analyticsdata.googleapis.com/v1alpha/properties/456:runFunnelReport';

    private function grant(string $funnel, bool $enabled = true): AgentToolGrant
    {
        config(['agent_work.enabled' => true, 'services.google.client_id' => 'test-client', 'services.google.client_secret' => 'google-secret']);
        Mail::fake();
        $owner = User::factory()->create();
        $business = app(WorkspaceInvitations::class)->create($owner->email, ['conversion_manager']);
        $business->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);

        return app(AgentTools::class)->grant($owner, $business, 'ga4', 'properties/456', 'private-name', [
            'scope' => self::SCOPE, 'refresh_token' => 'private-refresh', 'insights' => $enabled, 'funnel' => $funnel,
            'insightIds' => $business->agentHires()->pluck('uuid')->all(),
        ]);
    }

    private function read(AgentToolGrant $grant, string $funnel): array
    {
        return app(GoogleToolReader::class)->conversionReport($grant, '2026-01-03', '2026-01-09', $funnel);
    }

    private function response(array $events, array $current, array $previous = []): array
    {
        $rows = [];
        foreach (['current' => $current, 'previous' => $previous] as $range => $values) {
            foreach ($values as $index => $users) {
                $rows[] = [
                    'dimensionValues' => [['value' => $range], ['value' => ($index + 1).'. '.$events[$index]]],
                    'metricValues' => [['value' => '0.01'], ['value' => (string) $users]],
                ];
            }
        }

        return ['funnelTable' => [
            'dimensionHeaders' => [['name' => 'dateRange'], ['name' => 'funnelStepName']],
            'metricHeaders' => [['name' => 'funnelStepCompletionRate'], ['name' => 'activeUsers']],
            'rows' => array_reverse($rows),
        ], 'funnelVisualization' => ['private-data']];
    }

    #[TestWith(['lead', ['session_start', 'form_start', 'form_submit'], [100, 80, 10], [90, 60, 12], 'form_start → form_submit', '70 of 80', '80.0%', 'validation errors'])]
    #[TestWith(['shop', ['view_item', 'add_to_cart', 'begin_checkout', 'purchase'], [100, 70, 20, 10], [90, 80, 60, 12], 'add_to_cart → begin_checkout', '50 of 70', '25.0%', 'fees'])]
    #[TestWith(['signup', ['session_start', 'sign_up'], [100, 10], [80, 12], 'session_start → sign_up', '90 of 100', '85.0%', 'registration'])]
    public function test_closed_funnel_uses_only_approved_events_and_compares_adjacent_weeks(string $funnel, array $events, array $current, array $prior, string $step, string $lost, string $previousRate, string $action): void
    {
        $grant = $this->grant($funnel);
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-access', 'scope' => self::SCOPE]),
            self::REPORT => Http::response($this->response($events, $current, $prior)),
        ]);

        $report = $this->read($grant, $funnel);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => $r->url() === self::REPORT && $r->method() === 'POST' && $r->data() === [
            'dateRanges' => [
                ['name' => 'current', 'startDate' => '2026-01-03', 'endDate' => '2026-01-09'],
                ['name' => 'previous', 'startDate' => '2025-12-27', 'endDate' => '2026-01-02'],
            ],
            'funnel' => ['isOpenFunnel' => false, 'steps' => array_map(fn ($event) => [
                'name' => $event, 'filterExpression' => ['funnelEventFilter' => ['eventName' => $event]],
            ], $events)],
        ]);
        $this->assertSame([...array_map('strval', $current), '10.0%'], array_column($report['metrics'], 'value'));
        [$overview, $drop] = $report['findings'];
        $this->assertStringContainsString('More users entered', $overview['recommendation']);
        $this->assertStringContainsString($step, $drop['title']);
        $this->assertStringContainsString($lost, $drop['detail']);
        $this->assertStringContainsString($previousRate, $drop['detail']);
        $this->assertStringContainsString($action, $drop['recommendation']);
        $this->assertStringNotContainsString('private-', json_encode($report));
    }

    #[TestWith([false, 'lead'])]
    #[TestWith([true, 'signup'])]
    #[TestWith([true, 'onboarding'])]
    public function test_requires_separate_consent_for_exact_funnel(bool $enabled, string $requested): void
    {
        $grant = $this->grant('lead', $enabled);
        $this->expectException(WorkUnavailable::class);
        try {
            $this->read($grant, $requested);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_another_business_user_cannot_read_the_grant(): void
    {
        $grant = $this->grant('lead');
        $this->actingAs(User::factory()->create());
        $this->expectException(WorkUnavailable::class);
        try {
            $this->read($grant, 'lead');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_expanded_consent_is_not_onboarding_consent(): void
    {
        $grant = $this->grant('onboarding');
        $this->expectException(WorkUnavailable::class);
        try {
            $this->read($grant, 'onboarding');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[TestWith([[100, 30, 28, 26], 'business_setup_complete', '70 (70.0%)', 'URL validation'])]
    #[TestWith([[100, 90, 40, 35], 'source_connected', '50 (55.6%)', 'read access'])]
    #[TestWith([[100, 95, 90, 40], 'report_viewed', '50 (55.6%)', 'completed report'])]
    public function test_onboarding_uses_each_preceding_step_as_denominator_and_targets_the_largest_loss(array $values, string $next, string $loss, string $check): void
    {
        $report = new GoogleFunnel('onboarding', '2026-01-03', '2026-01-09');
        $data = $this->response(GoogleFunnel::STEPS['onboarding'], $values, [90, 80, 70, 40]);
        $result = $report->report($data);
        $metrics = array_column($result['metrics'], 'value', 'label');
        $this->assertSame($loss, $metrics["Drop before {$next}"]);
        $this->assertSame($values[3].'.0%', $metrics['GA4 funnel completion']);
        $this->assertStringContainsString('consenting active users', $result['findings'][0]['detail']);
        $this->assertStringContainsString('40 of 90', $result['findings'][0]['detail']);
        $this->assertStringContainsString('Prior drop-off', $result['findings'][1]['detail']);
        $this->assertStringContainsString($check, $result['findings'][1]['recommendation']);
    }

    public function test_onboarding_ignores_cross_period_totals_and_never_substitutes_them_for_missing_steps(): void
    {
        $report = new GoogleFunnel('onboarding', '2026-01-03', '2026-01-09');
        $headers = ['activeUsers', 'funnelStepCompletionRate', 'funnelStepAbandonments', 'funnelStepAbandonmentRate'];
        $rows = [];
        foreach (GoogleFunnel::STEPS['onboarding'] as $index => $event) {
            foreach (['RESERVED_TOTAL', 'current'] as $range) {
                $rows[] = [
                    'dimensionValues' => [['value' => ($index + 1).'. '.$event], ['value' => $range]],
                    'metricValues' => [['value' => '1'], ['value' => '1'], ['value' => '0'], ['value' => '0']],
                ];
            }
        }
        // The live API repeats its metric headers for the two requested ranges.
        $data = ['funnelTable' => [
            'dimensionHeaders' => [['name' => 'funnelStepName'], ['name' => 'dateRange']],
            'metricHeaders' => array_map(fn ($name) => ['name' => $name], [...$headers, ...$headers]),
            'rows' => $rows,
        ]];
        $result = $report->report($data);
        $this->assertSame(['1', '1', '0 (0.0%)', '1', '0 (0.0%)', '1', '0 (0.0%)', '100.0%'], array_column($result['metrics'], 'value'));
        $this->assertStringContainsString('No comparable prior', $result['findings'][0]['detail']);
        $this->assertStringContainsString('Small sample', $result['findings'][0]['detail']);
        array_pop($data['funnelTable']['rows']);
        $this->assertSame([], $report->report($data)['metrics']);
    }

    public function test_onboarding_does_not_claim_a_loss_from_incomplete_data_or_a_rate_without_entrants(): void
    {
        $report = new GoogleFunnel('onboarding', '2026-01-03', '2026-01-09');
        $steps = GoogleFunnel::STEPS['onboarding'];
        foreach ([[0, 0, 0, 0], [5, 4, 2], [5, 4, 5, 2]] as $counts) {
            $result = $report->report($this->response($steps, $counts));
            $this->assertSame([], $result['metrics']);
            $this->assertSame(['GA4 funnel unavailable'], array_column($result['findings'], 'title'));
        }
        $result = $report->report($this->response($steps, [3, 2, 0, 0]));
        $this->assertSame('No entrants', array_column($result['metrics'], 'value', 'label')['Drop before report_viewed']);
        $this->assertStringContainsString('Small sample', $result['findings'][0]['detail']);
        $this->assertStringContainsString('missing instrumentation', $result['findings'][2]['detail']);
    }

    public function test_rejects_a_refresh_with_extra_permissions_before_reading_any_data(): void
    {
        $grant = $this->grant('signup');
        Http::fake([self::TOKEN => Http::response(['access_token' => 'private-access', 'scope' => self::SCOPE.' other'])]);
        $this->expectException(WorkUnavailable::class);
        try {
            $this->read($grant, 'signup');
        } finally {
            Http::assertSentCount(1);
        }
    }

    public function test_discards_data_if_grant_revoked_during_request(): void
    {
        $grant = $this->grant('signup');
        Http::fake([
            self::TOKEN => Http::response(['access_token' => 'private-access', 'scope' => self::SCOPE]),
            self::REPORT => function () use ($grant) {
                AgentToolGrant::whereKey($grant->id)->delete();

                return Http::response($this->response(['session_start', 'sign_up'], [10, 4]));
            },
        ]);

        $this->expectException(WorkUnavailable::class);
        try {
            $this->read($grant, 'signup');
        } finally {
            Http::assertSentCount(2);
        }
    }

    public function test_no_diagnosis_from_missing_inconsistent_or_thresholded_counts(): void
    {
        $report = new GoogleFunnel('signup', '2026-01-03', '2026-01-09');
        $events = ['session_start', 'sign_up'];
        $duplicate = $thresholded = $this->response($events, [100, 20]);
        $duplicate['funnelTable']['rows'][] = $duplicate['funnelTable']['rows'][0];
        $thresholded['funnelTable']['metadata']['subjectToThresholding'] = true;
        foreach ([[], $this->response($events, [0, 0]), $this->response($events, [100]), $this->response($events, [10, 20]), $this->response($events, [100, '-1']), $duplicate, $thresholded] as $input) {
            $result = $report->report($input);
            $this->assertSame([], $result['metrics']);
            $this->assertSame(['GA4 funnel unavailable'], array_column($result['findings'], 'title'));
        }
    }

    public function test_all_users_completed_has_no_drop_off_warning(): void
    {
        $report = new GoogleFunnel('signup', '2026-01-03', '2026-01-09');
        $result = $report->report($this->response(['session_start', 'sign_up'], [14, 14], [0, 0]));
        $this->assertSame(['14', '14', '100.0%'], array_column($result['metrics'], 'value'));
        $this->assertSame(['info'], array_column($result['findings'], 'severity'));
    }

    public function test_sampled_zero_and_absent_prior_are_disclosed_without_claiming_abandonment(): void
    {
        $report = new GoogleFunnel('lead', '2026-01-03', '2026-01-09');
        $data = $this->response(['session_start', 'form_start', 'form_submit'], [100, 90, 0]);
        $data['funnelTable']['metadata']['samplingMetadatas'] = [['samplesReadCount' => '500', 'samplingSpaceSize' => '5000']];
        $result = $report->report($data);
        $this->assertSame('GA4 sampling', $result['findings'][0]['title']);
        $this->assertStringContainsString('No comparable prior', $result['findings'][1]['detail']);
        $this->assertStringContainsString('missing instrumentation', $result['findings'][3]['detail']);
    }
}
