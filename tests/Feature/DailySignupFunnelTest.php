<?php

namespace Tests\Feature;

use App\Services\Analytics\DailySignupFunnel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DailySignupFunnelTest extends TestCase
{
    use DatabaseTransactions;

    private function record(
        array $stages,
        ?string $excluded = null,
        string $at = '2026-12-11T13:00:00Z',
        string $source = 'organic_google',
        ?string $campaign = null,
        string $surface = 'home_preview',
    ): string {
        $id = (string) Str::uuid();
        DB::table('signup_funnel_journeys')->insert([
            'id' => $id, 'source' => $source, 'entry_surface' => $surface, 'campaign_key' => $campaign,
            'exclusion_reason' => $excluded, 'started_at' => $at,
        ]);
        foreach ($stages as $stage) {
            $this->event($id, $stage, $at);
        }

        return $id;
    }

    private function event(string $id, string $stage, string $at): void
    {
        DB::table('signup_funnel_stages')->insert([
            'journey_id' => $id, 'stage' => $stage, 'occurred_at' => $at,
            'reason' => $stage === 'preview_failed' ? 'website_format' : null,
        ]);
    }

    public function test_exclusions_apply_to_event_dates_as_well_as_ordered_visible_sessions(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T12:00:00Z'));
        $daily = app(DailySignupFunnel::class);
        $stages = ['landing_view', 'landing_visible', 'home_preview_ready', 'preview_started', 'preview_failed', 'preview_submitted', 'preview_succeeded'];
        $this->record($stages);
        $this->record(['preview_submitted', 'home_preview_ready', 'landing_visible', 'preview_started'], source: 'meta');
        $earlier = $this->record(['landing_visible'], at: '2026-12-11T12:59:59Z');
        $this->event($earlier, 'paid_subscription', '2026-12-12T12:59:59Z');
        $this->record(['landing_visible', 'signup_completed'], at: '2026-12-12T13:00:00Z');
        $before = $daily->forDate('2026-12-12');
        $this->assertSame(2, $before['traffic']['visible']);
        $this->assertSame(1, $before['served_then_visible']);
        $this->assertSame(1, $before['by_entry']['home_preview']['ready']);
        $this->assertSame(1, $before['by_source']['organic_google']['displayed_after_submission']);
        $this->assertSame(0, $before['by_source']['meta']['submitted']);
        $this->assertSame(1, $before['by_entry']['home_preview']['interacted_without_submission']);
        $this->assertSame(1, $before['traffic']['submitted']);
        $this->assertSame(2, $before['activity']['preview_submitted']);
        $this->assertSame(1, $before['activity']['paid_subscription']);
        $this->assertSame(0, $before['activity']['signup_completed']);
        $this->assertSame(1, (int) $before['preview_failures'][0]->displayed_later);
        foreach (['bot', 'internal_test'] as $reason) {
            $this->record([...$stages, 'save_clicked', 'signup_completed', 'paid_subscription'], $reason);
            $id = $this->record(['landing_visible'], $reason, '2026-12-11T12:59:59Z');
            $this->event($id, 'paid_subscription', '2026-12-12T03:00:00Z');
        }
        $this->assertEquals($before, $daily->forDate('2026-12-12'));
    }

    public function test_tagged_home_deliveries_follow_the_same_journey_through_report_time_across_sydney_midnight(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12T13:01:00Z'));
        $daily = app(DailySignupFunnel::class);
        $late = $this->record(['landing_view'], at: '2026-12-12T12:59:59Z', source: 'google', campaign: 'spectra_15');
        $this->event($late, 'landing_visible', '2026-12-12T13:00:00Z');
        $this->event($late, 'home_preview_ready', '2026-12-12T13:00:00Z');
        $this->event($late, 'preview_submitted', '2026-12-12T13:01:00Z');
        $this->event($late, 'preview_succeeded', '2026-12-12T13:01:01Z');
        $this->record(['landing_view'], source: 'google', campaign: 'spectra_15');
        $this->record(['landing_view', 'landing_visible', 'preview_submitted', 'preview_succeeded'], at: '2026-12-12T13:00:00Z', source: 'google', campaign: 'spectra_15');

        $day = $daily->forDate('2026-12-12');
        $this->assertSame(0, $day['traffic']['visible']);
        $this->assertSame(0, $day['served_then_visible']);
        $this->assertSame('2026-12-12T13:01:00+00:00', $day['paid_home_deliveries']['as_of']);
        $this->assertSame([
            'served' => 2, 'visible_same_day' => 0, 'visible' => 1, 'ready' => 1, 'submitted' => 1, 'displayed' => 0,
        ], $day['paid_home_deliveries']['by_source']['google']['spectra_15']);

        $this->travel(1)->second();
        $this->assertSame(1, $daily->forDate('2026-12-12')['paid_home_deliveries']['by_source']['google']['spectra_15']['displayed']);
        $next = $daily->forDate('2026-12-13');
        $this->assertSame(2, $next['traffic']['visible']);
        $this->assertSame(1, $next['by_entry']['home_preview']['ready']);
        $this->assertSame(1, $next['paid_home_deliveries']['by_source']['google']['spectra_15']['served']);
    }

    public function test_paid_home_delivery_groups_only_count_filtered_tagged_entries_in_strict_stage_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T12:00:00Z'));
        $path = ['landing_view', 'landing_visible', 'preview_submitted', 'preview_succeeded'];
        $this->record($path, source: 'google', campaign: 'spectra_15');
        $this->record(['landing_visible', 'landing_view', 'preview_submitted', 'preview_succeeded'], source: 'google', campaign: 'spectra_15');
        $this->record(['landing_view', 'preview_submitted', 'landing_visible', 'home_preview_ready', 'preview_succeeded'], source: 'google', campaign: 'spectra_16');
        $this->record(['landing_view', 'home_preview_ready', 'landing_visible', 'preview_succeeded', 'preview_submitted'], source: 'meta', campaign: 'spectra_15');
        foreach (['bot', 'internal_test'] as $reason) {
            $this->record($path, excluded: $reason, source: 'google', campaign: 'spectra_15');
        }
        $this->record($path, source: 'google', campaign: 'spectra_15', surface: 'guides');
        $this->record($path, source: 'organic_google', campaign: 'spectra_15');
        $this->record($path, source: 'google', campaign: 'spectra_15_extra');
        $this->record($path, source: 'google');

        $groups = app(DailySignupFunnel::class)->forDate('2026-12-12')['paid_home_deliveries']['by_source'];
        $this->assertEquals([
            'google' => [
                'spectra_15' => ['served' => 2, 'visible_same_day' => 1, 'visible' => 1, 'ready' => 0, 'submitted' => 1, 'displayed' => 1],
                'spectra_16' => ['served' => 1, 'visible_same_day' => 1, 'visible' => 1, 'ready' => 1, 'submitted' => 0, 'displayed' => 0],
            ],
            'meta' => [
                'spectra_15' => ['served' => 1, 'visible_same_day' => 1, 'visible' => 1, 'ready' => 0, 'submitted' => 1, 'displayed' => 0],
            ],
        ], $groups);
    }

    public function test_sydney_spring_forward_day_ends_after_23_hours(): void
    {
        $id = $this->record(['landing_visible'], at: '2026-10-03T14:00:00Z');
        $this->event($id, 'home_preview_ready', '2026-10-04T13:00:00Z');
        $this->event($id, 'preview_submitted', '2026-10-04T13:00:00Z');
        $daily = app(DailySignupFunnel::class)->forDate('2026-10-04');
        $this->assertSame(1, $daily['traffic']['visible']);
        $this->assertSame(0, $daily['by_entry']['home_preview']['ready']);
        $this->assertSame(0, $daily['traffic']['submitted']);
        $this->assertSame(0, $daily['activity']['preview_submitted']);
    }
}
