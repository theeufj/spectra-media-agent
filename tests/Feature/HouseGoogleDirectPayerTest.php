<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Billing\HouseGoogleDirectPayer;
use App\Services\Billing\PlatformFunding;
use App\Services\GoogleAds\BillingSetupService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class HouseGoogleDirectPayerTest extends TestCase
{
    use DatabaseTransactions;

    private const ACCOUNT = '1234567890';

    private const SOURCE = '1234000056783767';

    private Customer $workspace;

    private User $owner;

    private ?array $proof = ['currency' => 'AUD', 'source' => self::SOURCE];

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.agency_funding_sources.google' => []]);
        $plan = Plan::firstOrCreate(['slug' => 'sitetospend_internal'], ['name' => 'Internal', 'price_cents' => 0]);
        $this->workspace = Customer::factory()->create(['plan_id' => $plan->id, 'tenant_key' => 'sitetospend',
            'service_type' => 'managed', 'google_ads_link_status' => 'active', 'google_ads_customer_id' => self::ACCOUNT, 'currency_code' => 'AUD']);
        $this->owner = User::factory()->create();
        $this->owner->roles()->attach(Role::unguarded(fn () => Role::firstOrCreate(['name' => 'admin'])));
        $this->workspace->users()->attach($this->owner, ['role' => 'owner']);
        $this->actingAs($this->owner);
        $reader = $this->createMock(BillingSetupService::class);
        $reader->method('payerEvidence')->willReturnCallback(fn () => $this->proof);
        $this->app->bind(BillingSetupService::class, fn () => $reader);
    }

    private function register(): void
    {
        app(HouseGoogleDirectPayer::class)->register($this->workspace, $this->owner, $this->workspace->uuid, self::ACCOUNT, 'AUD', '3767');
    }

    private function payer(): array
    {
        return app(PlatformFunding::class)->assess($this->workspace, 'google');
    }

    public function test_only_registration_and_a_fresh_exact_provider_match_authorize_the_direct_payer(): void
    {
        $this->assertSame('unknown', $this->payer()['payer']);
        $this->register();
        $this->register();
        $this->assertSame('customer', $this->payer()['payer']);
        $audit = ActivityLog::where('action', 'house_google_direct_payer_registered')->sole();
        $this->assertSame($this->owner->id, $audit->user_id);
        $this->assertSame($this->workspace->id, $audit->subject_id);
        $this->assertSame('3767', $audit->properties['payments_account_ending']);
        $this->assertStringNotContainsString(self::SOURCE, json_encode($audit->properties, JSON_THROW_ON_ERROR));
        $this->assertFalse(Setting::where('value', 'like', '%'.self::SOURCE.'%')->exists());
        $this->assertSame([], config('billing.agency_funding_sources.google'));

        $this->proof = ['source' => '4321000098763767', 'currency' => 'AUD'];
        $this->assertSame('unknown', $this->payer()['payer']);
        try {
            $this->register();
            $this->fail('A different payments source with the same suffix cannot replace the registration.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('already registered', $e->getMessage());
        }
        $this->proof = null;
        $this->assertSame('payer_unverified', $this->payer()['code']);
    }

    #[DataProvider('drift')]
    public function test_a_changed_workspace_or_provider_identity_is_not_recognized(array $changes, array $proof, string $account): void
    {
        $this->register();
        Customer::whereKey($this->workspace->id)->update($changes);
        $this->assertFalse(app(HouseGoogleDirectPayer::class)->recognizes($this->workspace, $account, $proof));
    }

    public static function drift(): array
    {
        $proof = ['source' => self::SOURCE, 'currency' => 'AUD'];

        return [
            'tenant' => [['tenant_key' => 'realpropertyads'], $proof, self::ACCOUNT],
            'workspace UUID' => [['uuid' => (string) Str::uuid()], $proof, self::ACCOUNT],
            'plan' => [['plan_id' => null], $proof, self::ACCOUNT],
            'account' => [['google_ads_customer_id' => '1234567891'], $proof, '1234567891'],
            'currency' => [['currency_code' => 'USD'], [...$proof, 'currency' => 'USD'], self::ACCOUNT],
            'management revoked' => [['google_ads_link_status' => 'revoked'], $proof, self::ACCOUNT],
        ];
    }

    public function test_agency_ownership_keeps_its_existing_precedence_and_conflicts_cannot_be_registered(): void
    {
        config(['billing.agency_funding_sources.google' => [self::SOURCE]]);
        $this->assertSame('agency', $this->payer()['payer']);
        try {
            $this->register();
            $this->fail('An agency source cannot be registered for direct billing.');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('agency funding', $e->getMessage());
        }
        config(['billing.agency_funding_sources.google' => []]);
        $this->register();
        config(['billing.agency_funding_sources.google' => [self::SOURCE]]);
        $this->assertSame('agency', $this->payer()['payer']);
    }

    public function test_the_legacy_customer_payer_is_independent_of_the_new_registration(): void
    {
        $this->workspace->forceFill(['grandfathered_google_payer_account' => self::ACCOUNT])->save();
        config(['billing.agency_funding_sources.google' => ['9876123456784321']]);
        $this->assertSame('customer', $this->payer()['payer']);
    }

    public function test_an_administrator_who_is_not_the_owner_cannot_register(): void
    {
        $this->workspace->users()->updateExistingPivot($this->owner->id, ['role' => 'member']);
        $this->expectException(\DomainException::class);
        $this->register();
    }

    public function test_wrong_source_suffix_cannot_create_a_registration(): void
    {
        $this->proof['source'] = '1111222233334444';
        $this->expectException(\DomainException::class);
        $this->register();
    }
}
