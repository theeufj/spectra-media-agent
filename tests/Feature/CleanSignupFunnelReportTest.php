<?php

namespace Tests\Feature;

use App\Services\Analytics\SignupFunnelReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CleanSignupFunnelReportTest extends TestCase
{
    use DatabaseTransactions;

    private function journey(?string $reason, array $attributes = []): string
    {
        $id = (string) Str::uuid();
        DB::table('signup_funnel_journeys')->insert([
            'id' => $id,
            'started_at' => '2026-12-12T00:00:00Z',
            'source' => 'organic_google',
            'entry_surface' => 'guides',
            'entry_guide' => 'what-is-smart-bidding',
            'entry_device' => 'phone',
            'exclusion_reason' => $reason,
            ...$attributes,
        ]);

        return $id;
    }

    private function stages(string $id, array $stages, string $at = '2026-12-12T00:05:00Z', ?string $reason = null): void
    {
        foreach ($stages as $stage) {
            DB::table('signup_funnel_stages')->insert([
                'journey_id' => $id, 'stage' => $stage, 'occurred_at' => $at, 'reason' => $reason,
            ]);
        }
    }

    public function test_excluded_journeys_cannot_change_any_metric_breakdown_or_metadata(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T12:00:00Z'));
        $service = app(SignupFunnelReport::class);
        $filters = ['funnel_from' => '2026-12-12 Australia/Sydney', 'funnel_to' => '2026-12-12 Australia/Sydney'];
        $real = $this->journey(null);
        $this->stages($real, ['landing_visible', 'preview_succeeded']);
        $before = $service->summary($filters);
        $this->assertSame(1, $before['by_guide']['what-is-smart-bidding']['preview_succeeded']);
        $this->assertSame(1, $before['preview_path']['landing_visible']['reached']);

        $bot = $this->journey('bot', [
            'started_at' => '2026-12-11T13:00:00Z', 'source' => 'google', 'campaign_key' => 'spectra_98760', 'entry_device' => 'desktop',
        ]);
        $this->stages($bot, ['landing_visible', 'preview_succeeded', 'save_clicked']);
        $this->stages($bot, ['signup_completed', 'paid_subscription'], '2026-12-13T01:00:00Z');
        $this->stages($bot, ['preview_failed'], reason: 'website_format');
        $test = $this->journey('internal_test', ['entry_surface' => 'register', 'entry_guide' => null]);
        $this->stages($test, ['signup_completed', 'paid_subscription']);
        $this->stages($test, ['signup_failed'], reason: 'captcha');
        $other = $this->journey('future_reason');
        $this->stages($other, ['landing_visible']);

        $after = $service->summary($filters);
        $this->assertSame([
            'bot' => ['journeys' => 1, 'landing_visible' => 1],
            'internal_test' => ['journeys' => 1, 'landing_visible' => 0],
        ], $after['excluded']);
        unset($before['excluded'], $after['excluded']);
        $this->assertSame($before, $after);
        $this->assertSame([$real], $service->visitors('v')->whereIn('v.id', [$real, $bot, $test, $other])->pluck('v.id')->all());
    }

    public function test_exclusion_counts_share_the_cohort_filters_and_observation_cutoff(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12T10:00:00Z'));
        $entry = ['campaign_key' => 'spectra_98761', 'entry_surface' => null, 'entry_guide' => null];
        $this->stages($this->journey('bot', $entry), ['landing_visible'], '2026-12-12T10:00:01Z');
        $this->stages($this->journey('bot', $entry), ['landing_visible'], '2026-12-11T23:59:59Z');
        $this->stages($this->journey('internal_test', $entry), ['landing_visible'], '2026-12-12T10:00:00Z');
        $this->journey('bot', [...$entry, 'started_at' => '2026-12-11T12:59:59Z']);
        $this->journey('bot', [...$entry, 'started_at' => '2026-12-12T10:00:01Z']);
        $this->journey('bot', [...$entry, 'source' => 'google']);
        $this->journey('bot', [...$entry, 'campaign_key' => null]);
        $this->journey('bot', [...$entry, 'entry_surface' => 'pricing']);

        $report = app(SignupFunnelReport::class)->summary([
            'funnel_from' => '2026-12-12 Australia/Sydney',
            'funnel_to' => '2026-12-12 Australia/Sydney',
            'funnel_campaign' => 'spectra_98761',
            'funnel_entry_surface' => 'unspecified',
            'funnel_source' => 'organic_google',
        ]);
        $this->assertSame(0, $report['journeys']);
        $this->assertSame(0, $report['preview_path']['landing_visible']['reached']);
        $this->assertSame([
            'bot' => ['journeys' => 2, 'landing_visible' => 0],
            'internal_test' => ['journeys' => 1, 'landing_visible' => 1],
        ], $report['excluded']);
    }

    public function test_late_exclusion_removes_mobile_errors_and_next_day_recoveries_from_the_original_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13T12:00:00Z'));
        $service = app(SignupFunnelReport::class);
        $home = ['entry_surface' => 'home_preview', 'entry_guide' => null];
        $real = $this->journey(null, $home);
        $this->stages($real, ['mobile_website_invalid'], reason: 'website_format');
        $test = $this->journey(null, $home);
        $bot = $this->journey('bot', ['started_at' => '2026-12-11T00:00:00Z']);
        $this->stages($bot, ['home_preview_viewed']);
        foreach ([$test, $bot] as $id) {
            $this->stages($id, ['mobile_website_invalid'], '2026-12-12T12:59:59Z', 'website_rejected');
            $this->stages($id, ['mobile_website_corrected', 'mobile_recovery_shown'], '2026-12-12T13:00:00Z');
        }
        $this->assertSame(['affected' => 2, 'corrected' => 1, 'displayed' => 1], $service->mobileValidation('2026-12-12')['totals']);

        DB::table('signup_funnel_journeys')->where('id', $test)->update(['exclusion_reason' => 'internal_test']);
        $report = $service->mobileValidation('2026-12-12');
        $this->assertSame(['affected' => 1, 'corrected' => 0, 'displayed' => 0], $report['totals']);
        $this->assertSame(['affected' => 1, 'corrected' => 0, 'displayed' => 0], $report['by_reason']['website_format']);
        $this->assertSame(['affected' => 0, 'corrected' => 0, 'displayed' => 0], $report['by_reason']['website_rejected']);
        $this->assertDatabaseHas('signup_funnel_stages', ['journey_id' => $test, 'stage' => 'mobile_recovery_shown']);
    }
}
