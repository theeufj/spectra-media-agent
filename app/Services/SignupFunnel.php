<?php

namespace App\Services;

use App\Models\User;
use App\Support\HelpArticles;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class SignupFunnel
{
    public const CLIENT_STAGES = ['landing_visible', 'home_preview_ready', 'preview_started', 'preview_submitted', 'preview_succeeded', 'preview_failed', 'save_clicked', 'signup_cta_clicked', 'signup_started', 'signup_failed'];

    private const WEBSITE_VALIDATION_REASONS = ['website_empty', 'website_format', 'website_too_long'];

    public const MOBILE_WEBSITE_VALIDATION_REASONS = [...self::WEBSITE_VALIDATION_REASONS, 'website_rejected'];

    private const MOBILE_WEBSITE_STAGES = ['mobile_website_invalid', 'mobile_website_corrected', 'mobile_recovery_shown'];

    public const CLIENT_REASONS = ['validation', 'rate_limited', 'timeout', 'network', 'unavailable', 'oauth_cancelled', 'unknown', ...self::WEBSITE_VALIDATION_REASONS];

    private const SESSION_KEY = 'sitetospend_signup_journey';

    public const TEST_COOKIE = 'sts_test';

    private const TEST_MODE = 'sitetospend_funnel_test';

    private const JOURNEY_RESET = 'sitetospend_funnel_reset';

    public const SOURCE_LABELS = [
        'google' => 'Google campaign',
        'meta' => 'Meta campaign',
        'organic_google' => 'Google organic',
        'organic_bing' => 'Bing organic',
        'chatgpt' => 'ChatGPT',
        'perplexity' => 'Perplexity',
        'gemini' => 'Gemini',
        'copilot' => 'Copilot',
        'claude' => 'Claude',
        'unattributed' => 'Unattributed',
    ];

    private const AI_HOSTS = [
        'chatgpt.com' => 'chatgpt',
        'chat.openai.com' => 'chatgpt',
        'perplexity.ai' => 'perplexity',
        'gemini.google.com' => 'gemini',
        'copilot.microsoft.com' => 'copilot',
        'claude.ai' => 'claude',
    ];

    public function ownHost(Request $request): bool
    {
        return in_array(strtolower($request->getHost()), ['sitetospend.com', 'www.sitetospend.com'], true)
            && data_get($request->attributes->get('tenant'), 'key') === 'sitetospend';
    }

    public function optedOut(Request $request): bool
    {
        return $request->header('Sec-GPC') === '1' || $request->header('DNT') === '1';
    }

    public function automated(Request $request): bool
    {
        // Match identifiable fetchers, never the referral source or a missing
        // device classification. In-app browsers can be real ad clicks.
        return (bool) preg_match(
            '~bot(?:\b|_)|crawler|spider|google-inspectiontool|googleother|google-site-verification|mediapartners-google'
            .'|lightpanda|headlesschrome|lighthouse|pagespeed|phantomjs|playwright|puppeteer'
            .'|facebookexternalhit|meta-external(?:agent|fetcher)|bingpreview|skypeuripreview|^whatsapp/'
            .'|(?:chatgpt|perplexity|claude)-user|curl/|wget/|python-(?:requests|httpx)|go-http-client|uptimerobot~i',
            (string) $request->userAgent(),
        );
    }

    public function ignoreBrowserTags(Request $request): bool
    {
        if (! $this->ownHost($request)) {
            return false;
        }

        return $this->automated($request) || $this->optedOut($request)
            || ($request->hasSession() && ($request->session()->get(self::SESSION_KEY) === false
                || $request->session()->has(self::TEST_MODE) || $request->session()->has('impersonate_user_id')))
            || $request->user()?->canAccessAdmin() === true;
    }

    /** Header-marked tests cover the rest of the session, including OAuth redirects. */
    public function syncTestMode(Request $request, ?string $toggle): void
    {
        $session = $request->session();
        $previous = $session->get(self::TEST_MODE);
        $mode = match (true) {
            $toggle === '0' => null,
            $toggle === '1', $request->cookie(self::TEST_COOKIE) === '1' => 'cookie',
            $request->header('X-STS-Test') === '1', $previous === 'header' => 'header',
            default => null,
        };
        if ($previous === $mode || ! $this->allowed($request)) {
            return;
        }

        if ($mode === null) {
            // A session-derived UUID would otherwise re-open the excluded row.
            // Leave that journey linked to any later verified email or payment.
            $session->forget([self::SESSION_KEY, self::TEST_MODE]);
            $session->put(self::JOURNEY_RESET, (string) Str::uuid());

            return;
        }
        $session->put(self::TEST_MODE, $mode);
        $this->excludeGuestJourney($request);
    }

    public function excludeGuestJourney(Request $request): void
    {
        $id = $this->sessionId($request);
        if (! $id) {
            return;
        }
        // Only the current server-side guest journey. No client-provided IDs,
        // customer records, or retroactive edits to completed signups.
        $this->observe(function () use ($id, $request) {
            $journey = DB::table('signup_funnel_journeys')->where('id', $id);
            // Serialize against registered(), which takes the same row lock.
            if (! (clone $journey)->lockForUpdate()->first(['id'])) {
                return;
            }
            if (DB::table('users')->where('signup_funnel_journey_id', $id)->exists()
                || DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'signup_completed')->exists()) {
                $request->session()->forget(self::SESSION_KEY);
                $request->session()->put(self::JOURNEY_RESET, (string) Str::uuid());

                return;
            }
            $journey->whereNull('exclusion_reason')->update(['exclusion_reason' => 'internal_test']);
        });
    }

    public function suppress(Request $request): void
    {
        if (! $this->ownHost($request) || ! $request->hasSession()) {
            return;
        }
        $id = $request->session()->get(self::SESSION_KEY);
        $request->session()->put(self::SESSION_KEY, false);
        $user = $request->user();
        $pending = $user instanceof User && $user->tenant_key === 'sitetospend' ? $user->signup_funnel_journey_id : null;
        $ids = array_filter([$id, $pending], static fn ($id) => is_string($id) && Str::isUuid($id));
        if ($ids) {
            $this->observe(fn () => DB::table('signup_funnel_journeys')->whereIn('id', $ids)->delete());
        }
    }

    public function canMeasurePage(Request $request): bool
    {
        return $this->allowed($request) && ! $request->user() && $this->isPageNavigation($request);
    }

    public function page(Request $request, string $stage): void
    {
        if (! $this->canMeasurePage($request) || ! in_array($stage, ['landing_view', 'signup_viewed'], true)) {
            return;
        }
        $this->observe(function () use ($request, $stage) {
            $id = $this->sessionId($request);
            if ($id === null) {
                // A shared NAT can produce many real visitors; the limiter only caps
                // creation of new diagnostic cohorts. It never blocks the public page.
                $key = 'signup-funnel-entries:'.hash_hmac('sha256', (string) $request->ip(), (string) config('app.key'));
                if (RateLimiter::tooManyAttempts($key, 120)) {
                    return;
                }
                RateLimiter::hit($key, 60);
                // Tie concurrent first renders to the same random web session
                // without storing its identifier or exposing a reusable login token.
                $seed = $request->session()->getId().$request->session()->get(self::JOURNEY_RESET, '');
                $opaque = hash_hmac('sha256', 'sitetospend/signup-funnel:'.$seed, (string) config('app.key'));
                $id = Uuid::uuid5(Uuid::NAMESPACE_URL, $opaque)->toString();
                [$source, $campaign] = $this->acquisition($request);
                $slug = $request->routeIs('blog.show') ? $request->route('article') : null;
                DB::table('signup_funnel_journeys')->insertOrIgnore([
                    'id' => $id, 'source' => $source, 'campaign_key' => $campaign,
                    'exclusion_reason' => $request->session()->has(self::TEST_MODE) ? 'internal_test' : null,
                    'entry_surface' => $this->entrySurface($request), 'entry_device' => $this->entryDevice($request),
                    'entry_guide' => is_string($slug) ? (HelpArticles::find($slug)['slug'] ?? null) : null,
                    'started_at' => now()->toIso8601String(),
                ]);
                // Only label the first landing. Never store arbitrary utm_content or click IDs.
                $sitelink = $stage === 'landing_view' && $source === 'google' && $campaign !== null
                    && $request->query('utm_content') === 'sitelink';
                $this->write($id, $stage, $sitelink ? 'sitelink' : null);
                $request->session()->put(self::SESSION_KEY, $id);

                return;
            }
            $journey = DB::table('signup_funnel_journeys')->where('id', $id)->first(['entry_surface']);
            if ($journey !== null) {
                $this->write($id, $stage);
                if ($journey->entry_surface !== 'home_preview' && $this->entrySurface($request) === 'home_preview') {
                    $this->write($id, 'home_preview_viewed');
                }
            } else {
                // The old session can still be in flight after opt-out or pruning.
                $request->session()->put(self::SESSION_KEY, false);
            }
        });
    }

    public function entrySurface(Request $request): ?string
    {
        return match ($request->route()?->getName()) {
            'landing' => 'home_preview',
            'google-ads-management' => 'google_ads_service',
            'pricing' => 'pricing',
            'features', 'how-it-works', 'about', 'ai-ads-management' => 'other_marketing',
            'blog.index', 'blog.show' => 'guides',
            'register' => 'register',
            default => null,
        };
    }

    public function isPageNavigation(Request $request): bool
    {
        return $request->getMethod() === 'GET'
            && ($request->acceptsHtml() || $request->header('X-Inertia') === 'true')
            && ! $request->prefetch() && ! $request->hasHeader('X-Inertia-Partial-Component')
            && ! preg_match('/prefetch|prerender/i', $request->header('Sec-Purpose', '').' '.$request->header('Purpose', ''))
            && ! $this->automated($request);
    }

    /** Called only after the save link's draft and browser session have been verified. */
    public function saveClicked(Request $request): void
    {
        $id = $this->sessionId($request);
        if (! $id || $request->user() || ! $this->isPageNavigation($request)) {
            return;
        }
        $this->observe(function () use ($id) {
            // Following the rendered draft's Save link also confirms its display,
            // even if navigation overtook the browser's visibility beacon.
            $this->write($id, 'landing_visible');
            $this->write($id, 'preview_succeeded');
            $this->write($id, 'save_clicked');
        });
    }

    public static function validClientStage(mixed $stage, mixed $reason): bool
    {
        if (in_array($stage, self::MOBILE_WEBSITE_STAGES, true)) {
            return in_array($reason, self::MOBILE_WEBSITE_VALIDATION_REASONS, true);
        }

        if (in_array($reason, self::WEBSITE_VALIDATION_REASONS, true)) {
            return $stage === 'preview_failed';
        }

        return in_array($stage, self::CLIENT_STAGES, true)
            && (in_array($stage, ['preview_failed', 'signup_failed'], true) ? in_array($reason, self::CLIENT_REASONS, true) : $reason === null);
    }

    /** True includes a replay of an existing stage, false is ineligible, null is a storage failure. */
    public function clientStage(Request $request, string $stage, ?string $reason): ?bool
    {
        $id = $this->sessionId($request);
        if (! $id || ! self::validClientStage($stage, $reason)) {
            return false;
        }
        $views = match ($stage) {
            'landing_visible' => ['signup_viewed', 'landing_view'],
            'save_clicked' => ['preview_succeeded'],
            'signup_started', 'signup_failed' => ['signup_viewed'],
            default => ['landing_view'],
        };

        return $this->observe(function () use ($request, $id, $stage, $reason, $views) {
            if (! DB::table('signup_funnel_stages')->where('journey_id', $id)->whereIn('stage', $views)->exists()) {
                return false;
            }
            if (in_array($stage, self::MOBILE_WEBSITE_STAGES, true)) {
                return $this->recordMobileWebsiteStage($request, $id, $stage, $reason);
            }
            // The HTML, mounted form and interaction requests can arrive in any order.
            // A GET alone never confirms visibility. Only a visible form can cover a lost beacon.
            $visibleForm = $stage === 'home_preview_ready'
                || (in_array($stage, ['preview_started', 'preview_submitted', 'preview_failed'], true)
                    && $request->header('X-Preview-Visible') === '1');
            if ($visibleForm) {
                if (! $this->visitedHomepage($id)) {
                    return false;
                }
                $this->write($id, 'landing_visible');
                $this->write($id, 'home_preview_ready');
                if ($stage === 'home_preview_ready') {
                    return true;
                }
                if ($stage === 'preview_submitted') {
                    // Autofill and a fast submit can overtake the form's first input event.
                    $this->write($id, 'preview_started');
                }
            } elseif ($stage === 'preview_succeeded') {
                $this->write($id, 'landing_visible');
            }
            $this->write($id, $stage, $reason);

            return true;
        });
    }

    private function visitedHomepage(string $id): bool
    {
        return DB::table('signup_funnel_journeys')->where('id', $id)->where('entry_surface', 'home_preview')->exists()
            || DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'home_preview_viewed')->exists();
    }

    private function isPhone(Request $request): bool
    {
        return $request->header('Sec-CH-UA-Mobile') === '?1'
            || preg_match('/\b(iPhone|iPod|Windows Phone|IEMobile|Opera Mini)\b|\bAndroid\b.*\bMobile\b/i', (string) $request->userAgent());
    }

    // Store only a coarse estimate at entry. Tablets can report a non-mobile client hint.
    private function entryDevice(Request $request): string
    {
        $agent = (string) $request->userAgent();

        return match (true) {
            (bool) preg_match('/\b(iPad|Tablet|Kindle|Silk)\b|\bMacintosh\b.*\bMobile\b/i', $agent) => 'tablet',
            $this->isPhone($request) => 'phone',
            (bool) preg_match('/\bAndroid\b/i', $agent) => 'tablet',
            (bool) preg_match('/\b(Windows NT|Macintosh|X11|CrOS)\b/i', $agent) => 'desktop',
            default => 'unknown',
        };
    }

    private function recordMobileWebsiteStage(Request $request, string $id, string $stage, ?string $reason): bool
    {
        if (! $this->isPhone($request) || ! $this->visitedHomepage($id)) {
            return false;
        }

        // A later beacon can arrive first. Its bounded reason and the browser's
        // recovery check establish the earlier milestones without keeping addresses.
        foreach (self::MOBILE_WEBSITE_STAGES as $milestone) {
            $this->write($id, $milestone, $reason);
            if ($milestone === $stage) {
                break;
            }
        }

        return true;
    }

    public function registrationSubmitted(Request $request): void
    {
        $id = $this->sessionId($request);
        if ($id) {
            $this->observe(function () use ($id) {
                $this->write($id, 'signup_started');
                $this->write($id, 'signup_submitted');
            });
        }
    }

    public function registrationFailed(Request $request, ValidationException $exception): void
    {
        $id = $this->sessionId($request);
        if (! $id) {
            return;
        }
        $failed = $exception->validator->failed();
        $reason = isset($failed['email']['Unique']) ? 'email_taken' : (isset($failed['cf_turnstile_response']) ? 'captcha' : 'validation');
        $this->observe(function () use ($id, $reason) {
            $this->write($id, 'signup_failed', $reason);
            // A native form error may have been seen first. Prefer the server's
            // classified validation cause over a less specific browser signal.
            if ($reason !== 'validation') {
                DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'signup_failed')
                    ->whereIn('reason', ['unknown', 'validation'])->update(['reason' => $reason]);
            }
        });
    }

    public function registered(Request $request, User $user): void
    {
        $id = $this->sessionId($request);
        if (! $id || $user->tenant_key !== 'sitetospend' || ! $user->wasRecentlyCreated) {
            return;
        }
        $this->observe(function () use ($id, $user) {
            if (! DB::table('signup_funnel_journeys')->where('id', $id)->lockForUpdate()->first()
                || DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'signup_completed')->exists()) {
                return;
            }
            $this->write($id, 'signup_completed');
            DB::table('users')->where('id', $user->id)->whereNull('signup_funnel_journey_id')->update(['signup_funnel_journey_id' => $id]);
            if ($user->saved_ad_preview !== null) {
                $this->write($id, 'signup_saved_draft');
            }
            if ($user->email_verified_at) {
                $this->write($id, 'email_verified');
            }
        });
    }

    public function verified(Request $request, User $user): void
    {
        if (! $this->allowed($request) || $user->tenant_key !== 'sitetospend' || ! $user->email_verified_at) {
            return;
        }
        $this->observe(function () use ($user) {
            $id = DB::table('users')->where('id', $user->id)->whereNotNull('email_verified_at')
                ->lockForUpdate()->value('signup_funnel_journey_id');
            if ($id) {
                $this->write($id, 'email_verified');
            }
        });
    }

    public function paid(User $user, CarbonInterface $paidAt): void
    {
        $id = $user->signup_funnel_journey_id;
        if (! $id || $user->tenant_key !== 'sitetospend') {
            return;
        }
        $this->observe(function () use ($id, $paidAt) {
            $signup = DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'signup_completed')->lockForUpdate()->first();
            if (! $signup || $paidAt->getTimestamp() < strtotime($signup->occurred_at)) {
                return;
            }
            $payment = DB::table('signup_funnel_stages')->where('journey_id', $id)->where('stage', 'paid_subscription');
            // A bare datetime is interpreted in the database session's timezone.
            $settledAt = $paidAt->toIso8601String();
            $payment->insertOrIgnore(['journey_id' => $id, 'stage' => 'paid_subscription', 'occurred_at' => $settledAt]);
            // Stripe may deliver the first invoice after a later renewal.
            $payment->where('occurred_at', '>', $settledAt)->update(['occurred_at' => $settledAt]);
        });
    }

    private function acquisition(Request $request): array
    {
        $source = $request->query('utm_source');
        $medium = $request->query('utm_medium');
        if (is_array($source) || is_array($medium)) {
            return ['unattributed', null];
        }
        $source = strtolower($source ?? '');
        $medium = strtolower($medium ?? '');
        $channel = match (true) {
            $source === 'google' && in_array($medium, ['cpc', 'ppc', 'paid_search', 'performance_max', 'search', 'display', 'shopping', 'video', 'demand_gen'], true) => 'google',
            in_array($source, ['facebook', 'instagram', 'meta'], true) && in_array($medium, ['cpc', 'paid_social', 'social', 'facebook', 'traffic', 'leads', 'sales', 'conversions', 'awareness', 'engagement', 'display', 'video', 'lead_generation', 'app_promotion'], true) => 'meta',
            default => null,
        };
        if ($channel === null) {
            return [$this->referralSource($request, $source, $medium), null];
        }

        $campaign = $request->query('utm_campaign');

        return [$channel, is_string($campaign) && preg_match('/\Aspectra_[1-9][0-9]{0,17}\z/D', $campaign) ? $campaign : null];
    }

    private function referralSource(Request $request, string $source, string $medium): string
    {
        // Untagged ad clicks and unknown campaigns cannot prove an organic visit.
        if (! in_array($medium, ['', 'organic', 'referral'], true)
            || ($source === '' && $request->query->has('utm_campaign'))
            || array_intersect(array_keys($request->query()), ['gclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid', 'msclkid', 'msclid', 'fbclid', 'ttclid'])) {
            return 'unattributed';
        }

        if ($source !== '') {
            if (in_array($source, self::AI_HOSTS, true)) {
                return $source;
            }

            return match ($source) {
                'google' => $medium === 'organic' ? 'organic_google' : 'unattributed',
                'bing' => $medium === 'organic' ? 'organic_bing' : 'unattributed',
                default => self::AI_HOSTS[$source] ?? 'unattributed',
            };
        }

        // Exact public hosts only. Never retain the referring URL, query or subdomain.
        $referrer = parse_url((string) $request->header('Referer'));
        if (! in_array($referrer['scheme'] ?? '', ['http', 'https'], true) || isset($referrer['user'])) {
            return 'unattributed';
        }
        $host = Str::chopStart(strtolower($referrer['host'] ?? ''), 'www.');

        return match ($host) {
            'google.com', 'google.com.au', 'google.co.nz', 'google.co.uk', 'google.ca', 'google.co.in', 'google.de', 'google.fr', 'google.es' => 'organic_google',
            'bing.com' => 'organic_bing',
            default => self::AI_HOSTS[$host] ?? 'unattributed',
        };
    }

    private function allowed(Request $request): bool
    {
        return $this->ownHost($request) && $request->hasSession() && ! $this->optedOut($request)
            && ! $this->automated($request) && $request->session()->get(self::SESSION_KEY) !== false;
    }

    private function sessionId(Request $request): ?string
    {
        if (! $this->allowed($request)) {
            return null;
        }
        $id = $request->session()->get(self::SESSION_KEY);

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    private function write(string $id, string $stage, ?string $reason = null): void
    {
        DB::table('signup_funnel_stages')->insertOrIgnore(['journey_id' => $id, 'stage' => $stage, 'reason' => $reason, 'occurred_at' => now()->toIso8601String()]);
    }

    private function observe(callable $record): ?bool
    {
        try {
            // Roll back a failed PostgreSQL statement to a savepoint before
            // returning to a caller that already has a business transaction.
            return DB::transaction($record) !== false;
        } catch (\Throwable $exception) {
            // Diagnostics must not interrupt previews, registration or signed email
            // verification. Raw request/error messages can contain form values.
            Log::warning('Could not record signup funnel diagnostics.', ['exception_type' => $exception::class]);

            return null;
        }
    }
}
