<?php

namespace App\Models;

use App\Models\Concerns\HasEncryptedAttributes;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property array{url: string, ad_copy: array{headlines: list<string>, descriptions: list<string>}}|null $saved_ad_preview */
class Customer extends Model
{
    use HasEncryptedAttributes, HasFactory, HasPublicUuid, SoftDeletes;

    // Set only by the workspace creator, before the created event.
    protected $attributes = ['advertising_enabled' => true];

    protected $fillable = [
        'name',
        'business_type',
        'description',
        'industry',
        'competitive_strategy',
        'competitive_strategy_updated_at',
        'competitor_analysis_at',
        'war_room_competitors',
        'war_room_gap_analysis',
        'war_room_gap_analysis_at',
        'country',
        'timezone',
        'currency_code',
        'website',
        'tenant_key',
        'saved_ad_preview',
        'service_type',
        'plan_id',
        'starter_platform',
        'setup_fee_paid_at',
        'setup_handover',
        'handover_at',
        'early_exit_assessed_at',
        'phone',
        'google_ads_customer_id',
        'google_ads_link_status',
        'google_ads_link_requested_at',
        'google_ads_link_confirmed_at',
        'google_ads_link_resource_name',
        'google_ads_manager_customer_id',
        'google_ads_customer_is_manager',
        'google_my_business_account_id',
        'facebook_ads_account_id',
        'facebook_page_id',
        'facebook_page_name',
        'facebook_bm_owned',
        'facebook_pixel_id',
        'microsoft_ads_customer_id',
        'microsoft_ads_account_id',
        'microsoft_uet_tag_id',
        'linkedin_ads_account_id',
        'gtm_container_id',
        'gtm_account_id',
        'gtm_workspace_id',
        'gtm_config',
        'gtm_installed',
        'gtm_last_verified',
        'cro_audits_used',
        'gtm_detected',
        'gtm_detected_at',
        'average_order_value',
        'agent_thresholds',
        'report_branding',
        'tracking_signing_secret', // Legacy value; browser tracking no longer uses it.
        'is_sandbox',
        'sandbox_results',
        'sandbox_expires_at',
        'account_health_score',
        'health_score_updated_at',
        'conversion_action_id',
        'conversion_action_label',
        'conversion_tracking_verified_at',
    ];

    /** @return HasMany<AgentHire, $this> */
    public function agentHires(): HasMany
    {
        return $this->hasMany(AgentHire::class);
    }

    protected $casts = [
        'agent_recovery_enabled_at' => 'immutable_datetime',
        'advertising_enabled' => 'boolean',
        'agent_invite_only' => 'boolean',
        'setup_fee_paid_at' => 'datetime',
        'saved_ad_preview' => 'array',
        'setup_handover' => 'array',
        'handover_at' => 'datetime',
        'early_exit_assessed_at' => 'datetime',
        'gtm_config' => 'array',
        'gtm_installed' => 'boolean',
        'gtm_detected' => 'boolean',
        'gtm_last_verified' => 'datetime',
        'gtm_detected_at' => 'datetime',
        // Verification bindings are written only by the trusted verification
        // service or an explicit administrator action, never mass assignment.
        'search_console_verified_at' => 'datetime',
        'competitive_strategy' => 'array',
        'competitive_strategy_updated_at' => 'datetime',
        'competitor_analysis_at' => 'datetime',
        'war_room_competitors' => 'array',
        'war_room_gap_analysis' => 'array',
        'war_room_gap_analysis_at' => 'datetime',
        'facebook_bm_owned' => 'boolean',
        'google_ads_customer_is_manager' => 'boolean',
        'average_order_value' => 'float',
        'agent_thresholds' => 'array',
        'report_branding' => 'array',
        'is_sandbox' => 'boolean',
        'sandbox_results' => 'array',
        'sandbox_expires_at' => 'datetime',
        'account_health_score' => 'integer',
        'health_score_updated_at' => 'datetime',
    ];

    protected $hidden = [
        'agent_pilot_started_at',
        'agent_weekly_deadline',
        'agent_recovery_admin_id',
        'agent_recovery_enabled_at',
        'saved_ad_preview',
        'tracking_signing_secret',
        'google_ads_refresh_token',
    ];

    /**
     * The ISO-4217 currency this customer is billed in — the native currency of their
     * ad account. Ad spend comes back in this currency and is deducted / charged 1:1
     * (no cross-currency FX). Falls back to the platform default.
     */
    public function billingCurrency(): string
    {
        return strtoupper($this->currency_code ?: config('app.currency'));
    }

    /**
     * Use the same business payer for saved-card display, setup and charging.
     * Prefer an owner with a card, then a member with one. A new card goes on
     * that same payer, or the first owner/member when nobody has a card yet.
     */
    public function adSpendPayer(bool $allowWithoutPaymentMethod = false): ?User
    {
        // Read afresh so replacing a card takes effect before the next charge.
        $members = $this->users()->orderBy('users.id')->get();
        $owner = fn (User $member) => ($member->pivot->role ?? null) === 'owner';
        $payer = $members->first(fn (User $member) => $owner($member) && $member->hasDefaultPaymentMethod())
            ?? $members->first(fn (User $member) => $member->hasDefaultPaymentMethod());

        return $payer ?? ($allowWithoutPaymentMethod ? ($members->first($owner) ?? $members->first()) : null);
    }

    /** Keep the UTC offset when PostgreSQL stores this field as timestamptz. */
    public function setAgentRecoveryEnabledAtAttribute(?\Carbon\CarbonImmutable $value): void
    {
        $this->attributes['agent_recovery_enabled_at'] = $value?->toIso8601String();
    }

    public function setWebsiteAttribute(?string $value): void
    {
        $this->attributes['website'] = \App\Support\Url::forceHttps($value);
    }

    // Secrets encrypted at rest (tolerant of legacy plaintext rows).

    /** @return Attribute<string|null, string|null> */
    protected function trackingSigningSecret(): Attribute
    {
        return $this->encryptedAttribute();
    }

    /** @return Attribute<string|null, string|null> */
    protected function googleAdsRefreshToken(): Attribute
    {
        return $this->encryptedAttribute();
    }

    public function scopeSandbox($query)
    {
        return $query->where('is_sandbox', true);
    }

    public function scopeReal($query)
    {
        return $query->where('is_sandbox', false);
    }

    /**
     * Get the list of platforms that have account IDs configured for this customer.
     */
    public function configuredPlatforms(): array
    {
        $platforms = [];

        if (! empty($this->google_ads_customer_id)) {
            $platforms[] = 'google';
        }
        if (! empty($this->facebook_ads_account_id)) {
            $platforms[] = 'facebook';
        }
        if (! empty($this->microsoft_ads_customer_id) && ! empty($this->microsoft_ads_account_id)) {
            $platforms[] = 'microsoft';
        }
        if (! empty($this->linkedin_ads_account_id)) {
            $platforms[] = 'linkedin';
        }

        return $platforms;
    }

    /**
     * Prevent google_ads_customer_id from being set to the platform MCC account.
     * All customer accounts must be sub-accounts created under the MCC.
     */
    public function setGoogleAdsCustomerIdAttribute(?string $value): void
    {
        if ($value !== null) {
            $mcc = \App\Models\MccAccount::getActive();
            if ($mcc && $value === $mcc->google_customer_id) {
                throw new \InvalidArgumentException(
                    "Cannot assign the MCC account ({$value}) as a customer's Google Ads account. "
                    .'Customers must have sub-accounts created under the MCC.'
                );
            }
        }

        $this->attributes['google_ads_customer_id'] = $value;
    }

    public function cleanGoogleCustomerId(): string
    {
        return str_replace('-', '', $this->google_ads_customer_id ?? '');
    }

    /**
     * Do we merely manage this customer's ad account, rather than fund it?
     *
     * Two kinds of Google Ads account reach this platform. One we create as a
     * sub-account under the MCC, where Spectra fronts the ad spend and bills it
     * back — that is what the ad-spend credit system exists for. The other the
     * customer already owned and simply granted us management of, via an
     * accepted manager link. Their card is on the account; Google charges them
     * directly and we never touch the money.
     *
     * Asking that second group to pre-pay ad credit bills them twice for the
     * same clicks. They should be gated on their subscription and their media
     * allowance, and on nothing else.
     *
     * Our sub-accounts use the managed status. Active identifies an accepted
     * link to an account the customer brought with them.
     *
     * One-time setup customers are the third case and belong with the second.
     * We do create their sub-account, but the whole proposition is that they
     * pay US$999 once, we build it, and then they fund it and spend what they
     * like. Billing them for prepaid ad credit on top of that charges them for
     * spend we never make on their behalf.
     */
    public function isSelfFundedAds(): bool
    {
        return $this->google_ads_link_status === 'active'
            || $this->service_type === 'setup_only';
    }

    /**
     * Has this customer any media allowance left this period?
     *
     * Creative quota is tracked per user, and a customer is a team, so the
     * customer has room if any of its members do — otherwise one person
     * exhausting their own allowance would block everybody.
     */
    public function hasMediaCreditsRemaining(): bool
    {
        $quota = app(\App\Services\CreativeQuotaService::class);

        foreach ($this->users as $user) {
            // $this, explicitly: DeployCampaign runs this from the queue where
            // there is no session, and without it the quota service falls back to
            // whichever customer the user happens to be attached to first — so a
            // multi-account owner's deploy was gated on another account's quota.
            $summary = $quota->getUsageSummary($user, $this);

            if ($summary['is_unlimited']) {
                return true;
            }

            $remaining = ($summary['image_generations']['remaining'] ?? 0)
                + ($summary['video_generations']['remaining'] ?? 0);

            if ($remaining > 0) {
                return true;
            }
        }

        // No users at all means nothing to check against; refusing here would
        // block deployment for a reason the customer cannot act on.
        return $this->users->isEmpty();
    }

    /**
     * The users that belong to the customer.
     */
    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role');
    }

    /**
     * The plan this account is on.
     *
     * A customer is a business; several people can work on it; the plan belongs
     * to the business. Before this column, entitlements were read off whichever
     * user a given job happened to pick — and the codebase held four different
     * ways of picking, three of which did not even prefer an owner. Two
     * teammates on different plans meant the platforms a campaign deployed to
     * depended on database row order.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The plan to judge this account by, never null.
     *
     * An account with no plan set is on free, which is also where
     * User::resolveCurrentPlan() landed people, so nothing is newly gated by
     * this being absent.
     */
    public function resolvePlan(): Plan
    {
        if (! $this->hasAdvertising()) {
            return new Plan(['slug' => 'free', 'name' => 'Free']);
        }

        // Never throws. firstOrFail() here made the absence of a seed row into a
        // fatal on every entitlement check — including in production, where the
        // free row existing is a convention rather than a constraint. An unsaved
        // Plan carrying the slug says the same thing ("this account is on free
        // limits") without depending on the table.
        if ($this->plan) {
            return $this->plan;
        }

        /*
           A paid one-time setup is on its own limits profile, not on free.

           Falling back to free gave a US$999 customer four images, no video and
           no refinements — their dashboard read "Videos — Not on your plan" and
           "Refinements — Not on your plan" to someone who had just paid more
           than four months of Growth, for a build whose entire deliverable is
           creative. The setup_only row carries Growth's allowances.

           Resolved here rather than written to plan_id on payment so that the
           customers who already paid are covered too, and so an admin setting
           plan_id explicitly still wins — the branch above returns first.
        */
        /*
           A subscription the account is actually paying for.

           Entitlement lives on the customer, but Cashier records subscriptions
           against the user — so buying Starter left plan_id NULL and this
           method returned free. Seen live: an active subscription to the $149
           price, and a collateral page reading "0 video generations remaining"
           to someone who had just bought ten of them. The purchase worked; the
           entitlement never arrived.

           Matched on stripe_price_id, so an account gets exactly the plan it
           pays for and nothing else. Resolved here rather than written to
           plan_id on payment for the same two reasons the setup-only branch
           gives: everyone who has already paid is covered without a backfill,
           and an admin setting plan_id explicitly still wins, because the
           branch above returns first.
        */
        $subscribed = $this->subscribedPlan();

        if ($subscribed) {
            return $subscribed;
        }

        if ($this->isPaidSetupOnly()) {
            $plan = Plan::where('slug', 'setup_only')->first();

            if ($plan) {
                return $plan;
            }
        }

        return Plan::where('slug', 'free')->first()
            ?? new Plan(['slug' => 'free', 'name' => 'Free']);
    }

    /**
     * The plan behind an active subscription held by one of this account's users.
     *
     * Cashier stores subscriptions against the user, and a business may have
     * several users, so the account is entitled to whatever any of its members
     * is paying for. Where more than one is active — a team where two people
     * subscribed, or someone mid-upgrade — the more expensive plan wins, which
     * is the one they are actually being charged for.
     *
     * Trialing counts. A trial is a subscription whose invoice has not landed
     * yet, and refusing the allowances during it is refusing the trial.
     */
    public function subscribedPlan(): ?Plan
    {
        if (! $this->hasAdvertising()) {
            return null;
        }

        $userIds = $this->users()->pluck('users.id');

        if ($userIds->isEmpty()) {
            return null;
        }

        $subscriptions = \DB::table('subscriptions')
            ->leftJoin('subscription_items', 'subscription_items.subscription_id', '=', 'subscriptions.id')
            ->whereIn('subscriptions.user_id', $userIds)
            ->whereIn('stripe_status', ['active', 'trialing'])
            /*
               A cancellation is not an ending.

               Cashier records "cancel at period end" by setting ends_at while
               leaving the status active — the customer has paid through that
               date and keeps everything until it. whereNull('ends_at') dropped
               them the instant they clicked cancel: a Starter customer who
               cancelled on the 15th would have lost their video allowance that
               afternoon, a month before the month they paid for was over. Seen
               within minutes of shipping it, by cancelling.
            */
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->select('subscriptions.user_id', 'subscriptions.starter_customer_id')
            ->selectRaw('COALESCE(subscriptions.stripe_price, subscription_items.stripe_price) AS plan_price')
            ->get();
        foreach (Plan::forStripePrices($subscriptions->pluck('plan_price')->all())->orderByDesc('price_cents')->get() as $plan) {
            if ($plan->slug !== 'starter') {
                return $plan;
            }
            $prices = array_merge([$plan->stripe_price_id], $plan->legacy_stripe_price_ids ?? []);
            foreach ($subscriptions->whereIn('plan_price', $prices) as $subscription) {
                // Legacy checkouts and purchases before onboarding have no pinned
                // workspace. The first attached business receives that subscription.
                $workspace = $subscription->starter_customer_id ?? \DB::table('customer_user')
                    ->join('customers', 'customers.id', '=', 'customer_user.customer_id')
                    ->where('customers.advertising_enabled', true)
                    ->where('user_id', $subscription->user_id)->orderBy('customer_user.id')->value('customer_id');
                if ((int) $workspace === $this->id) {
                    return $plan;
                }
            }
        }

        return null;
    }

    /**
     * Which ad platforms this account may deploy to.
     *
     * Moved off User, where it also short-circuited to all four platforms for
     * anyone holding the global admin role. That is right for an admin browsing
     * the console and wrong for a job acting on an account: an admin happening
     * to be attached to a customer silently lifted that customer's plan limits.
     * Entitlement is the account's, so it is answered here and the acting
     * user's role has nothing to do with it.
     *
     * @return list<string>
     */
    public function allowedPlatforms(): array
    {
        if (! $this->hasAdvertising()) {
            return [];
        }

        // Plan::platformsFor is the single copy of this mapping — the wizard
        // needs the same answer from the other direction, given a set of
        // platforms which plan covers them.
        return Plan::platformsFor($this->resolvePlan()->slug);
    }

    public function allowsAdPlatform(string $platform): bool
    {
        $platform = strtolower($platform);
        foreach ($this->allowedPlatforms() as $allowed) {
            if (str_contains($platform, $allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Is this account on something other than free?
     *
     * Replaces `$user->subscribed('default') || $user->subscription_status ===
     * 'active'`, which asked whether a *person* was paying. A paid setup-only
     * customer has no subscription and is still entitled to deploy, which that
     * check got wrong.
     */
    public function isOnPaidPlan(): bool
    {
        return $this->resolvePlan()->slug !== 'free' || $this->isPaidSetupOnly();
    }

    /** Paid campaign access belongs to the workspace; a saved card is only a payment method. */
    public function hasPaidDeploymentAccess(): bool
    {
        if (! $this->hasAdvertising()) {
            return false;
        }

        if ($this->service_type === 'setup_only') {
            return $this->isPaidSetupOnly();
        }

        return $this->isOnPaidPlan()
            || $this->users()->where('subscription_status', 'active')->get()
                ->contains(fn (User $user) => $user->resolveCurrentPlan()?->slug !== 'starter');
    }

    /**
     * A one-and-done customer whose single setup fee has been confirmed
     * paid. Grants deploy access without a subscription; excluded from
     * every recurring management agent.
     */
    public function isPaidSetupOnly(): bool
    {
        return $this->hasAdvertising() && $this->service_type === 'setup_only' && $this->setup_fee_paid_at !== null;
    }

    public function hasAdvertising(): bool
    {
        return $this->advertising_enabled === true;
    }

    public function scopeAgentBusinesses($query)
    {
        return $query->where('customers.is_sandbox', false)->where('customers.advertising_enabled', false);
    }

    public function scopeAdvertising($query)
    {
        return $query->where('customers.advertising_enabled', true);
    }

    /**
     * Delayed jobs and long-running fetches cannot trust the model they
     * started with. Read current permission again before each handoff.
     *
     * @phpstan-impure
     */
    public static function advertisingEnabledFor(int $customerId): bool
    {
        return self::advertising()->whereKey($customerId)->exists();
    }

    /**
     * Customers under ongoing management — what the recurring agents
     * (maintenance, optimization, reporting) are allowed to touch. One-time
     * setup customers are never managed, before or after handover.
     */
    public function scopeManaged($query)
    {
        return $query->advertising()->where('service_type', '!=', 'setup_only');
    }

    /**
     * Get the pages for the customer.
     */
    public function pages()
    {
        return $this->hasMany(CustomerPage::class);
    }

    /**
     * Get the campaigns for the customer.
     *
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    /**
     * @return HasMany<Keyword, $this>
     */
    public function keywords(): HasMany
    {
        return $this->hasMany(Keyword::class);
    }

    /**
     * Get the brand guideline for the customer.
     */
    /** @return HasOne<BrandGuideline, $this> */
    public function brandGuideline(): HasOne
    {
        return $this->hasOne(BrandGuideline::class);
    }

    /**
     * Get the competitors for the customer.
     */
    public function competitors(): HasMany
    {
        return $this->hasMany(Competitor::class);
    }

    /**
     * Get the ad spend credit account for the customer.
     */
    public function adSpendCredit()
    {
        return $this->hasOne(AdSpendCredit::class);
    }

    public function adSpendTransactions()
    {
        return $this->hasManyThrough(
            \App\Models\AdSpendTransaction::class,
            AdSpendCredit::class
        );
    }

    /**
     * Extract a Facebook Page ID from a URL or raw ID string.
     *
     * Supports:
     *   - https://www.facebook.com/profile.php?id=61584812770566
     *   - https://www.facebook.com/YourPageName
     *   - https://facebook.com/YourPageName/
     *   - https://www.facebook.com/p/PageName-61584812770566/
     *   - Raw numeric ID: 61584812770566
     *   - Page slug: YourPageName
     *
     * Returns ['page_id' => string, 'page_name' => string|null] or null if unparseable.
     */
    public static function parseFacebookPageUrl(?string $input): ?array
    {
        if (empty($input)) {
            return null;
        }

        $input = trim($input);

        // Raw numeric ID
        if (preg_match('/^\d{5,}$/', $input)) {
            return ['page_id' => $input, 'page_name' => null];
        }

        // URL format
        if (preg_match('#facebook\.com#i', $input)) {
            $parsed = parse_url($input);
            $path = trim($parsed['path'] ?? '', '/');

            // profile.php?id=123
            if (str_contains($path, 'profile.php')) {
                parse_str($parsed['query'] ?? '', $query);
                if (! empty($query['id']) && preg_match('/^\d+$/', $query['id'])) {
                    return ['page_id' => $query['id'], 'page_name' => null];
                }
            }

            // /p/PageName-123456/ format
            if (preg_match('#^p/(.+?)(?:-(\d{5,}))?/?$#', $path, $m)) {
                return [
                    'page_id' => $m[2] ?? $m[1],
                    'page_name' => str_replace('-', ' ', $m[1]),
                ];
            }

            // /PageName or /PageName/
            if ($path && ! str_contains($path, '/') || preg_match('#^[^/]+/?$#', $path)) {
                $slug = trim($path, '/');
                // If slug is numeric, it's a page ID
                if (preg_match('/^\d{5,}$/', $slug)) {
                    return ['page_id' => $slug, 'page_name' => null];
                }

                // Otherwise it's a vanity slug — use as both
                return ['page_id' => $slug, 'page_name' => $slug];
            }
        }

        // Fallback — only accept alphanumeric slugs or numeric IDs; reject anything else
        if (preg_match('/^[\w.\-]{1,100}$/', $input)) {
            return ['page_id' => $input, 'page_name' => null];
        }

        return null;
    }
}
