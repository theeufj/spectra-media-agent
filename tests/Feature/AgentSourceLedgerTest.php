<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\AgentSource;
use App\Models\AgentSourceDay;
use App\Models\Customer;
use App\Models\Role;
use App\Models\User;
use App\Services\AgentWork\SourceLedger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AgentSourceLedgerTest extends TestCase
{
    use DatabaseTransactions;

    private const SOURCE = ['name' => 'Bookings', 'kind' => 'provider', 'currency' => 'AUD'];

    private const SALE = ['reference' => 'B-10', 'amount_cents' => 10000, 'status' => 'confirmed'];

    // Already yesterday in Sydney, still today in UTC.
    private const DAY = ['day' => '2026-01-02', 'revision' => 1];

    private User $admin;

    private Customer $business;

    protected function setUp(): void
    {
        parent::setUp();
        config(['agent_work.enabled' => true, 'agent_work.customer_ids' => [], 'auth.admin_require_2fa' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-01-02 13:30 UTC'));
        $this->admin = $this->staff('admin');
        $this->business = Customer::factory()->createQuietly(['advertising_enabled' => false, 'timezone' => 'Australia/Sydney']);
        $this->actingAs($this->admin);
    }

    public function test_tokens_are_source_specific_write_only_rotatable_and_revocable(): void
    {
        [$source, $token] = $this->source();
        [$other, $otherToken] = $this->source('website');
        $endpoint = route('agent-sources.days.store', $source->uuid);
        $payload = self::DAY + ['rows' => [self::SALE]];
        $this->assertSame(hash('sha256', $token), $source->token_hash);
        $this->assertArrayNotHasKey('token_hash', $source->toArray());
        $this->assertStringNotContainsString($token, ActivityLog::where('user_id', $this->admin->id)->get()->toJson());

        Auth::logout();
        $this->postJson($endpoint, $payload)->assertNotFound();
        $this->withToken($otherToken)->postJson($endpoint, $payload)->assertNotFound();
        $this->withToken($token)->postJson($endpoint, $payload)->assertCreated()->assertExactJson(self::DAY);
        $this->assertFalse($other->days()->exists());
        $this->assertSame($this->business->id, $source->days()->sole()->customer_id);
        $this->assertArrayNotHasKey('rows', $source->days()->sole()->toArray());

        $this->actingAs($this->admin)->post(route('admin.agents.sources.rotate', [$this->business, $source]))
            ->assertRedirect(route('admin.agents.show', $this->business));
        $newToken = session('agent_source_token.token');
        $this->assertNotSame($token, $newToken);
        $this->withToken($token)->postJson($endpoint, $payload)->assertNotFound();
        $this->withToken($newToken)->postJson($endpoint, $payload)->assertOk();
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $source]))->assertRedirect();
        $this->withToken($newToken)->postJson($endpoint, $payload)->assertNotFound();
        $this->post(route('admin.agents.sources.rotate', [$this->business, $source]))->assertNotFound();
        $this->assertNull($source->refresh()->token_hash);
        $this->assertNotNull($source->revoked_at);
        $this->assertSame(1, $source->days()->count());
        $this->assertFalse($this->business->campaigns()->exists());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_rotation_between_authentication_and_the_source_lock_prevents_the_write(): void
    {
        [$source] = $this->source();
        $this->post(route('admin.agents.sources.rotate', [$this->business, $source]))->assertRedirect();

        try {
            app(SourceLedger::class)->ingest($source, self::DAY['day'], 1, [self::SALE]);
            $this->fail('The token was replaced.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->assertFalse($source->days()->exists());
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $source]))->assertRedirect();
        $this->expectException(ModelNotFoundException::class);
        app(SourceLedger::class)->ingest($source, self::DAY['day'], 1, []);
    }

    public function test_the_token_appears_once_only_in_the_right_operator_workspace(): void
    {
        $this->withoutVite();
        [$source, $token] = $this->source();
        $workspace = route('admin.agents.show', $this->business);
        $this->get($workspace)->assertInertia(fn (Assert $page) => $page
            ->where('sourceToken.uuid', $source->uuid)->where('sourceToken.token', $token)
            ->where('sources.0.uuid', $source->uuid)->missing('sources.0.token_hash'));
        $this->get($workspace)->assertDontSee($token)->assertInertia(fn (Assert $page) => $page->where('sourceToken', null));

        $other = Customer::factory()->createQuietly(['advertising_enabled' => false]);
        $secret = ['uuid' => $source->uuid, 'token' => $token];
        $this->withSession(['agent_source_token' => $secret])->get(route('admin.agents.show', $other))
            ->assertDontSee($token)->assertInertia(fn (Assert $page) => $page->where('sourceToken', null));
        $member = User::factory()->create();
        $member->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($member)->withSession(['agent_source_token' => $secret])->get(route('agents.workspace', $this->business))
            ->assertDontSee($token)->assertInertia(fn (Assert $page) => $page->missing('sourceToken')->missing('sources'));
    }

    public function test_only_operators_can_manage_a_business_source_and_switches_apply_to_ingestion(): void
    {
        [$source, $token] = $this->source();
        $store = route('admin.agents.sources.store', $this->business);
        $other = Customer::factory()->createQuietly(['advertising_enabled' => false]);
        $this->postJson($store, self::SOURCE)->assertJsonValidationErrors('name');
        $this->postJson($store, ['name' => 'Another', 'kind' => 'fake', 'currency' => 'XXX'])
            ->assertJsonValidationErrors(['kind', 'currency']);
        $this->post(route('admin.agents.sources.rotate', [$other, $source]))->assertNotFound();
        $this->delete(route('admin.agents.sources.revoke', [$other, $source]))->assertNotFound();
        $this->actingAs($this->staff('support'))->post($store, self::SOURCE)->assertForbidden();
        $owner = User::factory()->create();
        $owner->customers()->attach($this->business, ['role' => 'owner']);
        $this->actingAs($owner)->delete(route('admin.agents.sources.revoke', [$this->business, $source]))->assertForbidden();
        $this->assertFalse($owner->can('view', $source));
        $this->actingAs(User::factory()->create());
        $this->assertNull(AgentSource::find($source->id));
        $this->actingAs($this->admin);
        $this->assertSame($source->token_hash, $source->refresh()->token_hash);
        $endpoint = route('agent-sources.days.store', $source->uuid);
        config(['agent_work.enabled' => false]);
        $this->post($store, self::SOURCE)->assertNotFound();
        $this->withToken($token)->postJson($endpoint, self::DAY + ['rows' => []])->assertNotFound();
        config(['agent_work.enabled' => true]);
        $this->business->forceFill(['advertising_enabled' => true])->saveQuietly();
        $this->post($store, self::SOURCE)->assertNotFound();
        $this->withToken($token)->postJson($endpoint, self::DAY + ['rows' => []])->assertNotFound();
        config(['agent_work.customer_ids' => [$this->business->id]]);
        $this->business->forceFill(['is_sandbox' => true])->saveQuietly();
        $this->withToken($token)->postJson($endpoint, self::DAY + ['rows' => []])->assertNotFound();
        $this->assertFalse($source->days()->exists());
    }

    public function test_full_snapshots_are_replay_safe_and_keep_corrections_on_the_original_date(): void
    {
        [$source, $token] = $this->source();
        $endpoint = route('agent-sources.days.store', $source->uuid);
        $payment = self::DAY + ['rows' => [self::SALE]];
        $this->withToken($token)->postJson($endpoint, $payment)->assertCreated();
        $this->postJson($endpoint, self::DAY + ['rows' => [array_reverse(self::SALE)]])->assertOk();
        $this->postJson($endpoint, self::DAY + ['rows' => []])->assertConflict();
        $refund = ['revision' => 2, 'rows' => [self::SALE + ['refunded_cents' => 2500]]] + self::DAY;
        $this->postJson($endpoint, $refund)->assertCreated();
        $this->postJson($endpoint, $refund)->assertOk();
        $this->postJson($endpoint, $payment)->assertConflict();
        $cancelled = ['revision' => 3, 'rows' => [['status' => 'cancelled'] + self::SALE]] + self::DAY;
        $this->postJson($endpoint, $cancelled)->assertCreated();
        $this->postJson($endpoint, ['day' => '2026-01-01'] + $payment)->assertJsonValidationErrors('rows');
        $this->assertSame([1, 2, 3], $source->days()->orderBy('revision')->pluck('revision')->all());
        $this->assertSame([0, 2500, 0], $source->days()->orderBy('revision')->get()->pluck('rows.0.refunded_cents')->all());
        $this->postJson($endpoint, ['day' => '2026-01-01', 'rows' => []] + self::DAY)->assertCreated();
        $this->assertSame([], $source->days()->where('day', '2026-01-01')->sole()->rows);
    }

    public function test_missing_or_malformed_days_extra_fields_and_invalid_amounts_never_confirm_a_zero(): void
    {
        [$source, $token] = $this->source();
        $endpoint = route('agent-sources.days.store', $source->uuid);
        $this->withToken($token);
        foreach ([
            self::DAY, self::DAY + ['rows' => (object) []], ['day' => '2026-01-03', 'rows' => []] + self::DAY,
            ['day' => '2025-02-29', 'rows' => []] + self::DAY, ['revision' => 0, 'rows' => []] + self::DAY,
            ['revision' => true, 'rows' => []] + self::DAY, self::DAY + ['rows' => [], 'customer_id' => 123],
            self::DAY + ['rows' => [self::SALE, self::SALE]], self::DAY + ['rows' => array_fill(0, 5001, self::SALE)],
        ] as $payload) {
            $this->postJson($endpoint, $payload)->assertUnprocessable();
        }
        foreach ([
            ['reference' => 'test@example.com'], ['email' => 'test@example.com'], ['status' => 'clicked'],
            ['refunded_cents' => 10001], ['refunded_cents' => -1], ['amount_cents' => 99.5], ['amount_cents' => '100'],
        ] as $bad) {
            $this->postJson($endpoint, self::DAY + ['rows' => [$bad + self::SALE]])
                ->assertJsonValidationErrors('rows')->assertDontSee('test@example.com');
        }
        $this->assertFalse(AgentSourceDay::forCustomer($this->business)->exists());
    }

    public function test_website_event_ids_are_unique_but_transactions_may_have_multiple_events(): void
    {
        [$source, $token] = $this->source('website');
        $endpoint = route('agent-sources.days.store', $source->uuid);
        $row = ['reference' => 'B-10', 'event_id' => 'E-10'];
        $this->withToken($token)->postJson($endpoint, self::DAY + ['rows' => [$row, $row]])->assertJsonValidationErrors('rows');
        $this->postJson($endpoint, self::DAY + ['rows' => [$row, ['kind' => 'referral', 'event_id' => 'E-11'] + $row]])
            ->assertCreated();
        $this->assertSame(['confirmation', 'referral'], array_column($source->days()->sole()->rows, 'kind'));
        $this->postJson($endpoint, ['day' => '2026-01-01', 'rows' => [$row]] + self::DAY)->assertJsonValidationErrors('rows');
    }

    public function test_performance_requires_one_total_with_integer_cents_and_supports_fractional_conversions(): void
    {
        [$source, $token] = $this->source('performance');
        $endpoint = route('agent-sources.days.store', $source->uuid);
        $row = ['spend_cents' => 25001, 'clicks' => 100, 'conversions' => 2.123456];
        $this->withToken($token);
        foreach ([[$row, $row], [['spend_cents' => 0.5] + $row], [['conversions' => 0.0000001] + $row], [['clicks' => -1] + $row]] as $rows) {
            $this->postJson($endpoint, self::DAY + ['rows' => $rows])->assertJsonValidationErrors('rows');
        }
        $this->postJson($endpoint, self::DAY + ['rows' => [$row]])->assertCreated();
        $this->postJson($endpoint, self::DAY + ['rows' => [$row]])->assertOk();
        $this->assertSame(2.123456, $source->days()->sole()->rows[0]['conversions']);
    }

    public function test_native_sync_binds_an_unused_source_and_revises_only_on_a_change(): void
    {
        [$source, $token] = $this->source('performance');
        $ledger = app(SourceLedger::class);
        $row = ['spend_cents' => 999, 'clicks' => 100, 'conversions' => 2];
        $binding = 'performance:google:account-1';
        $first = $ledger->sync($source, self::DAY['day'], [$row], $binding);
        $this->assertSame(1, $first->revision);
        $this->assertTrue($first->wasRecentlyCreated);
        $this->assertSame($binding, $source->refresh()->native_binding);
        $this->assertNull($source->token_hash);
        $this->assertArrayNotHasKey('native_binding', $source->toArray());
        $replay = $ledger->sync($source, self::DAY['day'], [array_reverse($row)], $binding);
        $this->assertTrue($first->is($replay));
        $this->assertFalse($replay->wasRecentlyCreated);
        $second = $ledger->sync($source, self::DAY['day'], [['clicks' => 101] + $row], $binding);
        $this->assertSame(2, $second->revision);
        $this->withToken($token)->postJson(route('agent-sources.days.store', $source->uuid), ['revision' => 3, 'rows' => []] + self::DAY)
            ->assertNotFound();
        $this->postJson(route('admin.agents.sources.rotate', [$this->business, $source]))->assertJsonValidationErrors('source');

        $secondSource = AgentSource::forceCreate([
            'customer_id' => $source->customer_id, 'name' => 'Second', 'kind' => 'performance', 'currency' => 'AUD',
        ]);
        [$pushed] = $this->source('website');
        $ledger->ingest($pushed, self::DAY['day'], 1, []);
        foreach ([[$source, 'different'], [$secondSource, $binding], [$pushed, 'website:other']] as [$candidate, $reader]) {
            try {
                $ledger->sync($candidate, '2026-01-01', [], $reader);
                $this->fail('Reader must stay exclusive to one source.');
            } catch (ValidationException $error) {
                $this->assertArrayHasKey('binding', $error->errors());
            }
        }
        $this->assertSame(2, $source->days()->count());
        $this->assertNull($pushed->refresh()->native_binding);
        $this->assertNotNull($pushed->token_hash);
        $this->assertFalse($secondSource->days()->exists());
        $this->delete(route('admin.agents.sources.revoke', [$this->business, $source]))->assertRedirect();
        $this->assertTrue($ledger->sync($secondSource, self::DAY['day'], [$row], $binding)->wasRecentlyCreated);
    }

    private function source(string $kind = 'provider'): array
    {
        $this->post(route('admin.agents.sources.store', $this->business),
            ['kind' => $kind, 'name' => $kind === 'provider' ? 'Bookings' : $kind] + self::SOURCE)
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.agents.show', $this->business));
        $source = AgentSource::forCustomer($this->business)->where('kind', $kind)->sole();
        $this->assertSame($source->uuid, session('agent_source_token.uuid'));

        return [$source, session('agent_source_token.token')];
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => $role])));

        return $user;
    }
}
