<?php

namespace Tests\Feature;

use App\Jobs\DeployCampaign;
use App\Models\ActivityLog;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Strategy;
use App\Models\User;
use App\Services\Campaigns\CampaignMarketResearch;
use App\Services\Campaigns\CampaignMarketResearchWorkflow;
use App\Services\Campaigns\CampaignSpendGuardrails;
use App\Services\Campaigns\GoogleSearchTotalBudget;
use App\Services\Campaigns\RebookFailedGoogleSearchCampaign;
use App\Services\GoogleAds\InitialSearchBidPlanner;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\UniqueLock;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RebookFailedGoogleSearchCampaignTest extends TestCase
{
    use DatabaseTransactions;

    private const OLD_CAP = ['total_micros' => 154_000_000, 'currency' => 'AUD', 'start_date' => '2026-11-28', 'end_date' => '2026-12-04'];

    private const NEW_CAP = ['total_micros' => 154_000_000, 'currency' => 'AUD', 'start_date' => '2026-11-29', 'end_date' => '2026-12-05'];

    public function test_failed_draft_moves_to_advertiser_today_and_only_invalidates_the_old_approval_once(): void
    {
        [$campaign, $strategy, $owner, $oldLaunchId] = $this->fixture();
        $oldLaunch = $strategy->launch_intent;
        $oldApprovedCreative = $strategy->creative_approval;
        $oldSignoff = $strategy->signed_off_at;
        $service = app(RebookFailedGoogleSearchCampaign::class);

        $this->assertTrue($service->rebook($campaign, $strategy, $owner, $oldLaunchId));
        $current = $campaign->fresh();
        $selected = $strategy->fresh();
        $this->assertSame(self::NEW_CAP, GoogleSearchTotalBudget::forStrategy($selected));
        $this->assertSame('22.00', (string) $current->daily_budget);
        $this->assertSame('154.00', (string) $current->total_budget);
        $this->assertNull($current->budget_confirmed_at);
        $this->assertNull($current->approved_daily_budget);
        $this->assertSame(['other_state' => true], $current->search_delivery_state);
        $this->assertFalse(app(CampaignMarketResearchWorkflow::class)->status($current)['approved']);
        $this->assertSame('failed', $selected->deployment_status);
        $this->assertEquals($oldLaunch, $selected->launch_intent);
        $this->assertEquals($oldSignoff, $selected->signed_off_at);
        $this->assertEquals($oldApprovedCreative, $selected->creative_approval);
        $this->assertTrue($selected->adCopies()->whereKey($oldApprovedCreative['copy_ids'][0])->firstOrFail()->should_deploy);
        $this->assertTrue($selected->bidding_strategy['single_landing_page']);

        $this->assertFalse($service->rebook($campaign, $strategy, $owner, $oldLaunchId));
        $audit = ActivityLog::where('action', 'campaign_search_rebooked')->where('subject_id', $campaign->id)->sole();
        $this->assertSame($owner->id, $audit->properties['authorized_owner_id']);
        $this->assertSame($oldLaunchId, $audit->properties['previous_launch_id']);
        $this->assertEquals(self::OLD_CAP, $audit->properties['previous_budget']);
        $this->assertEquals(self::NEW_CAP, $audit->properties['rebooked_budget']);
    }

    public function test_rebooked_research_uses_the_retained_limits_without_authorizing_live_spend(): void
    {
        [$campaign, $strategy, $owner, $launch] = $this->fixture();
        $limits = ['enabled' => true, 'source' => 'approved_market_research', 'currency_code' => 'AUD',
            'approved_at' => now()->subDay()->toIso8601String(), 'max_daily_budget_micros' => 22_000_000, 'max_cpc_bid_micros' => 4_400_000];
        $campaign->update(['spend_guardrails' => [...$campaign->spend_guardrails, 'automation_limits' => $limits]]);
        $campaign->customer->update(['google_ads_customer_id' => '1234567890']);
        app(RebookFailedGoogleSearchCampaign::class)->rebook($campaign, $strategy, $owner, $launch);

        $keywords = [['text' => 'google ads management', 'match_type' => 'PHRASE']];
        $planner = $this->createMock(InitialSearchBidPlanner::class);
        $planner->expects($this->once())->method('estimate')->with($this->anything(), $keywords, $this->anything(), 22_000_000, 4_400_000)
            ->willReturn(['ready' => true, 'cpc_bid_micros' => 4_400_000, 'caveats' => [], 'evidence' => ['forecast' => [
                'success' => true, 'clicks' => 30, 'cost_micros' => 90_000_000, 'period_days' => 6,
                'forecast_period' => ['from' => '2026-11-30', 'through' => '2026-12-05'],
            ]]]);
        $planner->expects($this->never())->method('forecastAtBid');
        $research = $this->getMockBuilder(CampaignMarketResearch::class)
            ->onlyMethods(['accountContext', 'inputs', 'businessResearch', 'bidPlanner'])->getMock();
        $research->method('accountContext')->willReturn(['currency_code' => 'AUD', 'time_zone' => 'Australia/Sydney', 'account_time_zone_verified' => true]);
        $research->method('inputs')->willReturn(['keywords' => $keywords]);
        $research->method('businessResearch')->willReturn(['keywords' => $keywords]);
        $research->method('bidPlanner')->willReturn($planner);

        $result = $research->research($campaign, 22_000_000);
        $this->assertSame('ready', $result['status']);
        $this->assertSame([22_000_000], array_column($result['budget_options'], 'daily_budget_micros'));
        $this->assertSame(4_400_000, $result['budget_options'][0]['cpc_bid_micros']);
        $this->assertFalse($result['activation_ready']);
        $this->assertFalse(CampaignSpendGuardrails::permitsKeywordBid($campaign, 4_400_000));
        $this->assertFalse(CampaignSpendGuardrails::permitsDailyBudget($campaign, 22_000_000));
        $this->assertNull($campaign->fresh()->budget_confirmed_at);

        foreach ([
            ['currency_code' => 'USD'], ['max_cpc_bid_micros' => 0], ['max_daily_budget_micros' => 10_000_000],
            ['approved_at' => now()->addDay()->toIso8601String()], ['source' => ''],
        ] as $invalid) {
            $current = $campaign->fresh();
            $current->update(['spend_guardrails' => [...$current->spend_guardrails, 'automation_limits' => [...$limits, ...$invalid]]]);
            $this->assertSame([], $research->research($current, 22_000_000)['budget_options']);
        }
        $current = $campaign->fresh();
        $current->update(['spend_guardrails' => [...$current->spend_guardrails, 'automation_limits' => $limits]]);
        $this->assertSame([], $research->research($current, 44_000_000)['budget_options']);
        $strategy->recordGoogleCampaignId('customers/1234567890/campaigns/15');
        $this->assertSame([], $research->research($current, 22_000_000)['budget_options']);
    }

    public function test_member_who_is_not_the_current_owner_cannot_rebook(): void
    {
        [$campaign, $strategy, , $intent] = $this->fixture();
        $member = User::factory()->create();
        $member->customers()->attach($campaign->customer_id, ['role' => 'member']);

        $this->expectException(AuthorizationException::class);
        app(RebookFailedGoogleSearchCampaign::class)->rebook($campaign, $strategy, $member, $intent);
    }

    #[DataProvider('interruptedLaunches')]
    public function test_submitted_funded_held_or_conflicting_drafts_cannot_be_rebooked(string $obstacle): void
    {
        [$campaign, $strategy, $owner, $launchId] = $this->fixture();
        $intent = $strategy->launch_intent;
        match ($obstacle) {
            'checkpoint' => $strategy->forceFill(['launch_intent' => [...$intent, 'campaign_create' => ['account' => '1234567890']]])->save(),
            'started' => $strategy->forceFill(['launch_intent' => [...$intent, 'started_at' => now()->toIso8601String()]])->save(),
            'queued' => $strategy->update(['deployment_status' => 'queued']),
            'footprint' => $strategy->recordGoogleCampaignId('customers/1234567890/campaigns/1'),
            'hold' => $campaign->update(['spend_safety_hold' => ['reason' => 'manual_pause']]),
            'sibling' => Strategy::factory()->create(['campaign_id' => $campaign->id]),
            'funding' => DB::table('launch_funding_reservations')->insert([
                'customer_id' => $campaign->customer_id, 'strategy_id' => $strategy->id, 'launch_id' => $launchId,
                'platform' => 'google', 'account_id' => '1234567890', 'currency' => 'AUD', 'payer' => 'customer',
                'target_cents' => 15400, 'held_cents' => 0, 'charge_cents' => 0, 'status' => 'held',
            ]),
            'different launch' => $launchId = Str::uuid()->toString(),
            default => $this->fail("Unknown test obstacle: {$obstacle}"),
        };

        try {
            app(RebookFailedGoogleSearchCampaign::class)->rebook($campaign, $strategy, $owner, $launchId);
            $this->fail('An ineligible campaign was rebooked.');
        } catch (ValidationException) {
            $this->assertSame(self::OLD_CAP['start_date'], $campaign->fresh()->start_date->toDateString());
            $this->assertDatabaseMissing('activity_logs', ['action' => 'campaign_search_rebooked', 'subject_id' => $campaign->id]);
        }
    }

    public static function interruptedLaunches(): array
    {
        return array_map(fn ($obstacle) => [$obstacle], ['checkpoint', 'started', 'queued', 'footprint', 'hold', 'sibling', 'funding', 'different launch']);
    }

    public function test_rebooking_respects_an_existing_deployment_unique_lock(): void
    {
        [$campaign, $strategy, $owner, $launch] = $this->fixture();
        $key = UniqueLock::getKey(new DeployCampaign($campaign, strategyId: $strategy->id, launchId: $launch));
        $lock = Cache::lock($key, 30);
        $this->assertTrue($lock->get());

        try {
            $this->expectException(ValidationException::class);
            app(RebookFailedGoogleSearchCampaign::class)->rebook($campaign, $strategy, $owner, $launch);
        } finally {
            $this->assertFalse(Cache::lock($key, 30)->get());
            $lock->release();
        }
    }

    private function fixture(): array
    {
        $this->travelTo(Carbon::parse('2026-11-28T15:30:00+00:00'));
        $owner = User::factory()->create();
        $customer = Customer::factory()->create(['timezone' => 'Australia/Sydney', 'currency_code' => 'AUD']);
        $owner->customers()->attach($customer, ['role' => 'owner']);
        $campaign = Campaign::factory()->create([
            'customer_id' => $customer->id, 'status' => 'draft', 'platforms' => ['google'],
            'start_date' => self::OLD_CAP['start_date'], 'end_date' => self::OLD_CAP['end_date'],
            'daily_budget' => '22.00', 'approved_daily_budget' => '22.00', 'total_budget' => '154.00',
            'budget_confirmed_at' => now()->subDay(), 'spend_guardrails' => ['google_total_budget' => self::OLD_CAP],
            'search_delivery_state' => ['other_state' => true, 'market_research' => ['request_id' => Str::uuid()->toString(), 'status' => 'ready']],
        ]);
        $launch = Str::uuid()->toString();
        $strategy = Strategy::factory()->create([
            'campaign_id' => $campaign->id, 'platform' => 'Google Ads', 'campaign_type' => 'search', 'deployment_status' => 'failed',
            'signed_off_at' => now()->subDay(), 'daily_budget' => '22.00',
            'bidding_strategy' => ['name' => 'ManualCpc', 'google_total_budget' => self::OLD_CAP, 'single_landing_page' => true],
        ]);
        $copy = $strategy->adCopies()->create(['platform' => 'Google Ads', 'headlines' => ['Preview Your Google Ads'],
            'descriptions' => ['See a draft built from your company website.'], 'should_deploy' => true]);
        $strategy->forceFill(['launch_intent' => ['id' => $launch, 'version' => 2, 'budget_approved_at' => now()->subDay()->toIso8601String(),
            'creative_fingerprint' => 'reviewed-copy', 'funding' => ['code' => 'agency_payer_required']],
            'creative_approval' => ['fingerprint' => 'reviewed-copy', 'copy_ids' => [$copy->id]]])->save();

        return [$campaign, $strategy, $owner, $launch];
    }
}
