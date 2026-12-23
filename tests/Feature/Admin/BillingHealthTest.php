<?php

namespace Tests\Feature\Admin;

use App\Models\AdSpendCredit;
use App\Models\Campaign;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\LegacyTestCase;

class BillingHealthTest extends LegacyTestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.stripe.secret' => null, 'filesystems.disks.s3.key' => null]);
        $this->app->instance(GeminiService::class, $this->createStub(GeminiService::class));
    }

    public function test_only_staff_can_view_billing_health_or_refresh_it(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get(route('admin.health.index'))->assertForbidden();
        $this->getJson(route('admin.health.check'))->assertForbidden();
    }

    public function test_the_dashboard_and_refresh_report_open_spend_dates_and_unresolved_pauses(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $owing = Customer::factory()->create();
        $paid = Customer::factory()->create();
        AdSpendCredit::factory()->paused()->for($owing)->create();
        AdSpendCredit::factory()->for($paid)->create();
        foreach ([
            [null, 'pending', null], ['2026-10-01', 'legacy', null], ['2026-10-02', 'completed', null],
            ['2026-10-03', 'processing', now()->addMinute()], ['2026-10-04', 'failed', null],
            ['2026-10-05', 'pending', null], ['2026-10-06', 'awaiting_payment', null],
            ['2026-10-07', 'processing', now()->subMinute()],
        ] as [$day, $status, $expires]) {
            DB::table('ad_spend_billing_runs')->insert([
                'customer_id' => $owing->id, 'billing_date' => $day ?? '2026-09-30', 'spend_date' => $day,
                'status' => $status, 'lease_expires_at' => $expires,
            ]);
        }
        foreach (['pending', 'review', 'restarting', 'verified'] as $state) {
            Campaign::factory()->for($owing)->create([
                'billing_pause_receipt' => ['state' => $state, 'targets' => [['google', 'private-account', 'private-id']]],
            ]);
        }
        Campaign::factory()->for($paid)->create(['billing_pause_receipt' => ['state' => 'verified']]);
        Campaign::factory()->for($paid)->create(['spend_safety_hold' => ['reason' => 'setup_only_pause_unverified']]);
        Campaign::factory()->for($paid)->create(['spend_safety_hold' => ['reason' => 'setup_only_pause_unverified', 'verified_at' => now()]]);
        Campaign::factory()->for($paid)->create(['spend_safety_hold' => ['reason' => 'manual_pause']]);

        $this->actingAs($admin)->get(route('admin.health.index'))->assertInertia(fn (Assert $page) => $page
            ->component('Admin/SystemHealth')
            ->where('health.billing.status', 'warning')
            ->where('health.billing.oldestSpendDate', '2026-10-04')
            ->where('health.billing.runCount', 4)->where('health.billing.failedCount', 1)
            ->where('health.billing.runs.0.customer_uuid', $owing->uuid)
            ->where('health.billing.runs.0.status', 'failed')
            ->where('health.billing.pauseCount', 5));
        $response = $this->getJson(route('admin.health.check'))->assertOk()
            ->assertJsonCount(4, 'billing.runs')->assertJsonCount(5, 'billing.pauses')
            ->assertJsonFragment(['billing_state' => 'verified', 'customer_uuid' => $paid->uuid])
            ->assertJsonFragment(['hold_reason' => 'setup_only_pause_unverified'])
            ->assertDontSee('private-account');
        $this->assertEqualsCanonicalizing(['pending', 'review', 'restarting', 'verified', null],
            array_column($response->json('billing.pauses'), 'billing_state'));

        DB::table('ad_spend_billing_runs')->where('customer_id', $owing->id)->update(['status' => 'completed']);
        DB::table('campaigns')->whereIn('customer_id', [$owing->id, $paid->id])
            ->update(['billing_pause_receipt' => null, 'spend_safety_hold' => null]);
        $this->getJson(route('admin.health.check'))->assertOk()->assertJsonPath('billing.status', 'healthy')
            ->assertJsonPath('billing.oldestSpendDate', null)->assertJsonCount(0, 'billing.pauses');
    }
}
