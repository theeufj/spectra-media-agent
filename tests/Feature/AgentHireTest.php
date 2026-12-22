<?php

namespace Tests\Feature;

use App\Models\AdSpendCredit;
use App\Models\AgentHire;
use App\Models\Customer;
use App\Models\User;
use App\Services\AgentWork\AgentHires;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AgentHireTest extends TestCase
{
    use DatabaseTransactions;

    private const SETTINGS = ['url' => 'https://1.1.1.1/services'];

    private User $owner;

    private Customer $business;

    private AgentHires $hires;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->create();
        $this->business = Customer::factory()->create(['website' => null, 'timezone' => 'Australia/Sydney']);
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $this->hires = app(AgentHires::class);
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [$this->business->id]]);
    }

    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function test_both_the_switch_and_explicit_business_opt_in_are_required(bool $enabled, bool $listed): void
    {
        config(['agent_work.enabled' => $enabled, 'agent_work.customer_ids' => $listed ? [$this->business->id] : []]);
        try {
            $this->open();
            $this->fail('A non-pilot business could hire an agent.');
        } catch (AuthorizationException $e) {
            $this->assertSame(404, $e->status());
        }
        $this->assertDatabaseMissing('agent_hires', ['customer_id' => $this->business->id]);
    }

    public function test_existing_advertiser_is_never_enrolled_or_billed_and_a_hire_cannot_change_advertising(): void
    {
        Mail::fake();
        Notification::fake();
        DB::table('subscriptions')->insert([
            'user_id' => $this->owner->id, 'type' => 'default', 'stripe_id' => 'sub_ads_'.$this->owner->id,
            'stripe_status' => 'active', 'stripe_price' => 'price_ads', 'quantity' => 1,
        ]);
        $credit = AdSpendCredit::factory()->for($this->business)->create(['current_balance' => '117.25']);
        $this->business->update(['website' => 'https://1.1.1.1']);
        $this->assertDatabaseMissing('agent_hires', ['customer_id' => $this->business->id]);
        $before = $this->business->fresh()->getAttributes();
        Queue::fake();

        $hire = $this->open();
        $this->assertSame('pending', $hire->status);
        $this->assertSame('pending', $hire->billing_status);
        $this->assertSame('Australia/Sydney', $hire->timezone);
        $this->assertTrue($hire->is($this->open()));
        $this->pay($hire);
        $this->hires->cancel($this->owner, $this->business, $hire->id);

        $this->assertSame($before, $this->business->fresh()->getAttributes());
        $this->assertSame('active', $this->owner->subscriptions()->soleValue('stripe_status'));
        $this->assertSame('117.25', $credit->fresh()->current_balance);
        $this->assertFalse($credit->transactions()->exists());
        $this->assertDatabaseMissing('campaigns', ['customer_id' => $this->business->id]);
        Queue::assertNothingPushed();
        Notification::assertNothingSent();
        Mail::assertNothingOutgoing();
        Http::assertNothingSent();
    }

    public function test_payment_replay_cannot_reduce_access_resume_paused_work_or_resurrect_a_cancelled_hire(): void
    {
        $hire = $this->pay($this->open());
        $this->assertSame('active', $hire->status);
        $this->assertSame('paid', $hire->billing_status);
        $this->hires->pause($this->owner, $this->business, $hire->id);
        $renewed = $this->pay($hire, 60);
        $this->assertSame('paused', $renewed->status);
        $this->assertTrue($this->pay($hire)->paid_through->equalTo($renewed->paid_through));
        $this->hires->resume($this->owner, $this->business, $hire->id);
        $this->assertSame('active', $hire->fresh()->status);

        $this->hires->cancel($this->owner, $this->business, $hire->id);
        $replacement = $this->open();
        $this->assertFalse($replacement->is($hire));
        $this->assertSame('cancelled', $this->pay($hire, 90)->status);
        $this->assertSame('pending', $replacement->fresh()->status);
    }

    public function test_members_can_read_but_cannot_manage_a_hire(): void
    {
        $hire = $this->open();
        $member = User::factory()->create();
        $member->customers()->attach($this->business, ['role' => 'member']);
        $this->actingAs($member);
        $this->assertTrue($member->can('view', $hire));
        $this->assertFalse($member->can('update', $hire));
        $this->expectException(AuthorizationException::class);
        $this->hires->cancel($member, $this->business, $hire->id);
    }

    #[TestWith(['seo_auditor', ['url' => 'http://127.0.0.1']])]
    #[TestWith(['seo_auditor', ['url' => 'https://user:pass@1.1.1.1']])]
    #[TestWith(['unknown', []])]
    public function test_invalid_roles_and_targets_are_rejected(string $role, array $settings): void
    {
        $this->expectException(ValidationException::class);
        $this->hires->open($this->owner, $this->business, $role, $settings);
    }

    private function open(): AgentHire
    {
        return $this->hires->open($this->owner, $this->business, 'seo_auditor', self::SETTINGS);
    }

    private function pay(AgentHire $hire, int $days = 30): AgentHire
    {
        return $this->hires->recordPaidThrough($this->business->id, $hire->id, $this->owner->id,
            'sub_hire_'.$hire->id, 'item_'.$hire->id, now()->addDays($days));
    }
}
