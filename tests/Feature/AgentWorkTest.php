<?php

namespace Tests\Feature;

use App\Models\AgentActionRule;
use App\Models\AgentHire;
use App\Models\AgentWorkEvent;
use App\Models\AgentWorkItem;
use App\Models\Customer;
use App\Models\User;
use App\Services\Agents\AgentIssue;
use App\Services\AgentWork\AgentHires;
use App\Services\AgentWork\AgentWork;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Fixtures\StockCheckRole;
use Tests\TestCase;

class AgentWorkTest extends TestCase
{
    use DatabaseTransactions;

    private const SETTINGS = ['url' => 'https://1.1.1.1/services'];

    private User $owner;

    private Customer $business;

    private AgentHires $hires;

    private AgentWork $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Customer::factory()->create(['website' => null]);
        $this->owner = User::factory()->create();
        $this->owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($this->owner);
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [$this->business->id]]);
        $this->hires = app(AgentHires::class);
        $this->work = app(AgentWork::class);
    }

    public function test_a_second_role_uses_the_same_permissions_claim_and_history_without_ads_or_a_web_session(): void
    {
        config(['agent_work.roles.stock_check' => StockCheckRole::class]);
        $hire = $this->hire(['check' => 'automatic'], 'stock_check', ['sku' => 'SKU-42']);
        $item = $this->request($hire, 'check');
        $this->assertTrue($this->request($hire, 'check')->is($item));
        $this->assertSame('SKU-42', $item->target);
        $this->assertSame('queued', $item->status);
        $this->assertSame(1, $hire->workItems()->count());

        Auth::logout();
        $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
        $this->assertNotNull($attempt);
        $this->assertSame('running', $attempt->status);
        $this->assertNull($this->work->claim($this->business->id, $hire->id, $item->id));
        $this->assertTrue($this->work->complete($attempt, fn (AgentWorkItem $work) => ['sku' => $work->target]));
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Duplicate result.')));
        $this->assertSame('completed', $item->fresh()->status);
        $this->assertSame(['requested', 'started', 'completed'], $item->events()->orderBy('id')->pluck('event')->all());
        $this->assertSame(['sku' => 'SKU-42'], $item->events()->where('event', 'completed')->sole()->evidence);
        $this->assertFalse($this->business->fresh()->hasPaidDeploymentAccess());
        Queue::assertNothingPushed();
    }

    #[TestWith([[], 'audit'])]
    #[TestWith([['audit' => 'blocked'], 'audit'])]
    #[TestWith([['audit' => 'automatic'], 'recheck'])]
    #[TestWith([['audit' => 'automatic'], 'publish'])]
    public function test_only_explicitly_allowed_actions_can_create_work(array $rules, string $action): void
    {
        $hire = $this->hire($rules);
        $this->expectException(ValidationException::class);
        $this->request($hire, $action);
    }

    public function test_unknown_actions_cannot_be_granted_to_the_seo_role(): void
    {
        $this->expectException(ValidationException::class);
        $this->hire(['publish' => 'automatic']);
    }

    public function test_no_request_can_bypass_pending_billing(): void
    {
        $hire = $this->hires->open($this->owner, $this->business, 'seo_auditor', self::SETTINGS);
        $hire = $this->hires->configure($this->owner, $this->business, $hire, self::SETTINGS, ['audit' => 'automatic']);
        $this->expectException(ValidationException::class);
        $this->request($hire);
    }

    public function test_only_an_owner_can_approve_and_approval_is_for_one_request(): void
    {
        $hire = $this->hire(['audit' => 'approval']);
        $item = $this->request($hire);
        $this->assertSame('awaiting_approval', $item->status);
        $this->assertNull($this->work->claim($this->business->id, $hire->id, $item->id));
        $member = User::factory()->create();
        $member->customers()->attach($this->business, ['role' => 'member']);
        $this->actingAs($member);
        $this->assertTrue($member->can('view', $item));
        $this->assertFalse($member->can('delete', $item));
        try {
            $this->work->decide($member, $this->business, $item, true);
            $this->fail('Member approved work.');
        } catch (AuthorizationException) {
            $this->assertSame('awaiting_approval', $item->fresh()->status);
        }

        $this->actingAs($this->owner);
        $approved = $this->work->decide($this->owner, $this->business, $item, true);
        $this->assertSame($this->owner->id, $approved->approved_by);
        $this->assertSame('queued', $approved->status);
        $this->assertNotNull($this->work->claim($this->business->id, $hire->id, $item->id));
        $second = $this->request($hire, 'audit', 'next');
        $this->assertSame('awaiting_approval', $second->status);
        $this->work->decide($this->owner, $this->business, $second, false);
        $this->assertSame('cancelled', $second->fresh()->status);
        $this->assertNull($this->work->claim($this->business->id, $hire->id, $second->id));
    }

    public function test_changing_scope_invalidates_previous_approvals_and_requires_new_permissions(): void
    {
        $hire = $this->hire(['audit' => 'approval']);
        $old = $this->request($hire);
        $changed = $this->hires->configure($this->owner, $this->business, $hire, ['url' => 'https://1.1.1.1/new'], []);
        $this->assertGreaterThan($hire->scope_version, $changed->scope_version);
        $this->assertSame('cancelled', $old->fresh()->status);
        $this->assertSame(self::SETTINGS['url'], $old->target);
        $this->assertFalse($changed->rules()->exists());
        $this->expectException(ValidationException::class);
        $this->work->decide($this->owner, $this->business, $old, true);
    }

    public function test_a_renewal_cannot_revive_an_old_approval_request(): void
    {
        $hire = $this->hire(['audit' => 'approval']);
        $item = $this->request($hire);
        $this->travel(31)->days();
        $this->hires->recordPaidThrough($this->business->id, $hire->id, $this->owner->id,
            'sub_'.$hire->id, 'item_'.$hire->id, now()->addDays(30));
        $this->expectException(ValidationException::class);
        $this->work->decide($this->owner, $this->business, $item, true);
    }

    public function test_an_approval_is_rechecked_after_the_approver_loses_ownership(): void
    {
        $hire = $this->hire(['audit' => 'approval']);
        $item = $this->request($hire);
        $this->work->decide($this->owner, $this->business, $item, true);
        $this->owner->customers()->updateExistingPivot($this->business->id, ['role' => 'member']);
        Auth::logout();
        $this->assertNull($this->work->claim($this->business->id, $hire->id, $item->id));
    }

    public function test_a_failed_result_transaction_does_not_leave_partial_evidence_or_a_successful_run(): void
    {
        $hire = $this->hire(['audit' => 'automatic']);
        $item = $this->request($hire);
        $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
        try {
            $this->work->complete($attempt, function (AgentWorkItem $work) {
                $work->record('verification', null);
                throw new \RuntimeException('Example write failure');
            });
            $this->fail('Result error was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Example write failure', $e->getMessage());
        }
        $this->assertSame('running', $item->fresh()->status);
        $this->assertFalse($item->events()->where('event', 'verification')->exists());
        $issue = new AgentIssue('save_failed', 'The report could not be saved.');
        $this->assertTrue($this->work->fail($attempt, $issue));
        $this->assertSame('failed', $item->fresh()->status);
        $this->assertEquals($issue->toArray(), $item->fresh()->failure);
        $this->assertFalse($this->work->fail($attempt, $issue));
    }

    public function test_pausing_invalidates_queued_and_running_work_even_after_resuming(): void
    {
        $hire = $this->hire(['audit' => 'automatic', 'recheck' => 'automatic']);
        $item = $this->request($hire);
        $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
        $queued = $this->request($hire, 'recheck', 'second');
        $this->hires->pause($this->owner, $this->business, $hire->id);
        $this->hires->resume($this->owner, $this->business, $hire->id);
        $this->assertSame('cancelled', $item->fresh()->status);
        $this->assertSame('cancelled', $queued->fresh()->status);
        $this->assertNull($this->work->claim($this->business->id, $hire->id, $queued->id));
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Stale work was saved.')));
        $this->assertSame('paused', $item->events()->where('event', 'cancelled')->sole()->evidence['reason']);
    }

    #[TestWith(['disabled'])]
    #[TestWith(['unlisted'])]
    #[TestWith(['expired'])]
    #[TestWith(['deleted'])]
    public function test_access_is_checked_again_at_claim_and_when_saving_results(string $reason): void
    {
        $hire = $this->hire(['audit' => 'automatic', 'recheck' => 'automatic']);
        $item = $this->request($hire);
        $queued = $this->request($hire, 'recheck', 'second');
        Auth::logout();
        $attempt = $this->work->claim($this->business->id, $hire->id, $item->id);
        match ($reason) {
            'disabled' => config(['agent_work.enabled' => false]),
            'unlisted' => config(['agent_work.customer_ids' => []]),
            'expired' => $this->travel(31)->days(),
            'deleted' => $this->business->delete(),
            default => $this->fail('Unknown revocation reason.'),
        };

        $this->assertNull($this->work->claim($this->business->id, $hire->id, $queued->id));
        $this->assertFalse($this->work->complete($attempt, fn () => $this->fail('Revoked work was saved.')));
    }

    public function test_foreign_hires_rules_items_and_events_are_invisible_and_cannot_be_changed(): void
    {
        $hire = $this->hire(['audit' => 'automatic']);
        $item = $this->request($hire);
        $rule = $hire->rules()->sole();
        $event = $item->events()->sole();
        $stranger = User::factory()->create();
        $other = Customer::factory()->create();
        $stranger->customers()->attach($other, ['role' => 'owner']);
        $this->actingAs($stranger);
        foreach ([$hire, $rule, $item, $event] as $record) {
            $this->assertNull($record->newQuery()->find($record->id));
            $this->assertFalse($stranger->can('view', $record));
        }
        try {
            $this->hires->cancel($stranger, $this->business, $hire->id);
            $this->fail('An unrelated owner cancelled work.');
        } catch (AuthorizationException $e) {
            $this->assertSame(404, $e->status());
        }

        Auth::logout();
        $this->assertNull($this->work->claim($other->id, $hire->id, $item->id));
        $this->assertSame('queued', $item->fresh()->status);
    }

    public function test_owner_of_both_businesses_cannot_act_on_the_wrong_hire(): void
    {
        $other = Customer::factory()->create();
        $this->owner->customers()->attach($other, ['role' => 'owner']);
        $hire = $this->hire(['audit' => 'automatic']);
        $this->expectException(ModelNotFoundException::class);
        $this->hires->cancel($this->owner, $other, $hire->id);
    }

    #[TestWith([AgentActionRule::class])]
    #[TestWith([AgentWorkItem::class])]
    #[TestWith([AgentWorkEvent::class])]
    public function test_foreign_keys_enforce_the_business_even_for_unscoped_writes(string $model): void
    {
        $hire = $this->hire(['audit' => 'automatic']);
        $item = $this->request($hire);
        $record = match ($model) {
            AgentActionRule::class => $hire->rules()->sole(),
            AgentWorkItem::class => $item,
            AgentWorkEvent::class => $item->events()->sole(),
            default => $this->fail('Unknown record type.'),
        };
        $other = Customer::factory()->create();

        try {
            DB::transaction(fn () => DB::table($record->getTable())->where('id', $record->id)->update(['customer_id' => $other->id]));
            $this->fail('The database accepted a cross-business reference.');
        } catch (QueryException $e) {
            $this->assertSame('23503', $e->getCode());
        }
    }

    private function hire(array $modes, string $role = 'seo_auditor', array $settings = self::SETTINGS): AgentHire
    {
        $hire = $this->hires->open($this->owner, $this->business, $role, $settings);
        $hire = $this->hires->recordPaidThrough($this->business->id, $hire->id, $this->owner->id,
            'sub_'.$hire->id, 'item_'.$hire->id, now()->addDays(30));

        return $this->hires->configure($this->owner, $this->business, $hire, $settings, $modes);
    }

    private function request(AgentHire $hire, string $action = 'audit', string $key = 'manual-request'): AgentWorkItem
    {
        return $this->work->request($this->owner, $this->business, $hire, $action, $key);
    }
}
