<?php

namespace Tests\Feature;

use App\Services\Analytics\DailySignupFunnel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DailySignupFunnelTest extends TestCase
{
    use DatabaseTransactions;

    private function record(array $stages, ?string $excluded = null, string $at = '2026-12-11T13:00:00Z', string $source = 'organic_google'): string
    {
        $id = (string) Str::uuid();
        DB::table('signup_funnel_journeys')->insert([
            'id' => $id, 'source' => $source, 'entry_surface' => 'home_preview',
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
        $daily = app(DailySignupFunnel::class);
        $stages = ['landing_view', 'landing_visible', 'preview_started', 'preview_failed', 'preview_submitted', 'preview_succeeded'];
        $this->record($stages);
        $this->record(['preview_submitted', 'landing_visible', 'preview_started'], source: 'meta');
        $earlier = $this->record(['landing_visible'], at: '2026-12-11T12:59:59Z');
        $this->event($earlier, 'paid_subscription', '2026-12-12T12:59:59Z');
        $this->record(['landing_visible', 'signup_completed'], at: '2026-12-12T13:00:00Z');
        $before = $daily->forDate('2026-12-12');
        $this->assertSame(2, $before['traffic']['visible']);
        $this->assertSame(1, $before['served_then_visible']);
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

    public function test_sydney_spring_forward_day_ends_after_23_hours(): void
    {
        $id = $this->record(['landing_visible'], at: '2026-10-03T14:00:00Z');
        $this->event($id, 'preview_submitted', '2026-10-04T13:00:00Z');
        $daily = app(DailySignupFunnel::class)->forDate('2026-10-04');
        $this->assertSame(1, $daily['traffic']['visible']);
        $this->assertSame(0, $daily['traffic']['submitted']);
        $this->assertSame(0, $daily['activity']['preview_submitted']);
    }
}
