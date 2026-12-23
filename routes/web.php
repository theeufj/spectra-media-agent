<?php

use App\Http\Controllers\Admin\AgentOperationsController;
use App\Http\Controllers\Admin\AgentSourceController;
use App\Http\Controllers\AgentConnectionController;
use App\Http\Controllers\AgentGoogleAccessController;
use App\Http\Controllers\AgentInvitationController;
use App\Http\Controllers\AgentKnowledgeController;
use App\Http\Controllers\AgentMcpOAuthController;
use App\Http\Controllers\AgentOnboardingController;
use App\Http\Controllers\AgentToolsController;
use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\CreativeStudioController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\KeywordController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\PersonaController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SeoController;
use App\Http\Middleware\RequireAgentMcp;
use Illuminate\Support\Facades\Route;

Route::get('/', [LandingController::class, 'index'])->name('landing');
Route::middleware('throttle:15,1')->group(function () {
    Route::get('/agent-invitations/{token}', [AgentInvitationController::class, 'show'])->name('agents.invitation');
    Route::post('/agent-invitations/{token}', [AgentInvitationController::class, 'accept'])->name('agents.accept');
});
Route::middleware(['auth', 'verified'])->group(function () {
    Route::middleware([RequireAgentMcp::class, 'throttle:30,1,mcp-owner'])->group(function () {
        Route::get('/mcp/authorize', [AgentMcpOAuthController::class, 'consent'])->name('agents.mcp.authorize');
        Route::post('/mcp/authorize', [AgentMcpOAuthController::class, 'decide'])->name('agents.mcp.decide');
        Route::get('/businesses/{customer}/agents/connections', [AgentConnectionController::class, 'index'])->name('agents.connections.index');
        Route::post('/businesses/{customer}/agents/connections/tokens', [AgentConnectionController::class, 'storeToken'])
            ->middleware('throttle:5,1,mcp-tokens')->name('agents.connections.tokens.store');
        Route::get('/businesses/{customer}/agents/connections/{connection}/test', [AgentConnectionController::class, 'test'])
            ->whereUuid('connection')->name('agents.connections.test');
        Route::delete('/businesses/{customer}/agents/connections/{connection}', [AgentConnectionController::class, 'destroy'])
            ->whereUuid('connection')->name('agents.connections.destroy');
    });
    Route::prefix('/businesses/{customer}/agents/knowledge')->name('agents.knowledge.')
        ->controller(AgentKnowledgeController::class)->whereUuid('source')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/preview', 'preview')->middleware('throttle:12,1,knowledge-preview')->name('preview');
            Route::middleware('throttle:30,1,knowledge-write')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::post('/{source}', 'update')->name('update');
                Route::delete('/{source}', 'destroy')->name('destroy');
            });
        });
    Route::prefix('/businesses/{customer}/agents/studio')->name('agents.studio.')
        ->controller(CreativeStudioController::class)->whereUuid('asset')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/logo', 'logo')->name('logo');
            Route::get('/{asset}/image', 'image')->name('image');
            Route::match(['get', 'post'], '/{asset}/download', 'download')->middleware('throttle:30,1,studio-export')->name('download');
            Route::post('/brand', 'brand')->middleware('throttle:15,1,studio-brand')->name('brand');
            Route::post('/brand/import', 'import')->middleware('throttle:5,1,studio-import')->name('import');
            Route::post('/brief', 'brief')->middleware('throttle:5,1,studio-copy')->name('brief');
            Route::post('/generate', 'generate')->middleware('throttle:10,1,studio-generate')->name('generate');
            Route::post('/upload', 'upload')->middleware('throttle:15,1,studio-upload')->name('upload');
            Route::post('/{asset}/review', 'review')->middleware('throttle:60,1,studio-review')->name('review');
        });
    Route::prefix('/businesses/{customer}/agents')->middleware('throttle:25,1')->name('agents.')->group(function () {
        Route::post('/google/{tool}/start', [AgentGoogleAccessController::class, 'start'])->name('google.start');
        Route::post('/google/{tool}/select', [AgentGoogleAccessController::class, 'select'])->name('google.select');
        Route::post('/setup', [AgentToolsController::class, 'setup'])->name('setup');
        Route::post('/tools/{tool}', [AgentToolsController::class, 'share'])->name('tools.share');
        Route::delete('/tools/{tool}', [AgentToolsController::class, 'disconnect'])->name('tools.disconnect');
    });
    Route::get('/businesses/{customer}/agents', [AgentOnboardingController::class, 'workspace'])->name('agents.workspace');
    Route::get('/businesses/{customer}/agents/reports/{item}/pdf', [AgentOnboardingController::class, 'pdf'])->middleware('throttle:10,1')->name('agents.pdf');
    Route::post('/businesses/{customer}/agents/requests/{item}', [AgentOnboardingController::class, 'decide'])->name('agents.decide');
});
Route::middleware(['auth', 'admin'])->prefix('admin/agents')->name('admin.agents.')->group(function () {
    Route::get('/', [AgentOperationsController::class, 'index'])->name('index');
    Route::post('/', [AgentOperationsController::class, 'store'])->name('store');
    Route::post('/invitations', [AgentOperationsController::class, 'invite'])->middleware('throttle:10,1')->name('invitations.store');
    Route::get('/{customer}', [AgentOnboardingController::class, 'workspace'])->name('show');
    Route::post('/{customer}/invitations', [AgentInvitationController::class, 'send'])->middleware('throttle:10,1')->name('invite');
    Route::delete('/{customer}/invitations/{id}', [AgentInvitationController::class, 'revoke'])->whereNumber('id')->name('revoke');
    Route::get('/{customer}/reports/{item}/pdf', [AgentOnboardingController::class, 'pdf'])->middleware('throttle:10,1')->name('pdf');
    Route::post('/{customer}/requests/{item}/change', [AgentOperationsController::class, 'requestChange'])->middleware('throttle:10,1')->name('change');
    Route::post('/{customer}/requests/{item}/minutes', [AgentOperationsController::class, 'minutes'])->name('minutes');
    Route::post('/{customer}/assign', [AgentOperationsController::class, 'assign'])->name('assign');
    Route::post('/{customer}/sources', [AgentSourceController::class, 'store'])->name('sources.store');
    Route::post('/{customer}/sources/{source}/rotate', [AgentSourceController::class, 'rotate'])->whereUuid('source')->name('sources.rotate');
    Route::delete('/{customer}/sources/{source}/schedule', [AgentSourceController::class, 'stopSchedule'])->whereUuid('source')->name('sources.schedule');
    Route::delete('/{customer}/sources/{source}', [AgentSourceController::class, 'revoke'])->whereUuid('source')->name('sources.revoke');
    Route::post('/{customer}/{hire}/run', [AgentOperationsController::class, 'run'])->middleware('throttle:20,1')->name('run');
    Route::post('/{customer}/{hire}/status', [AgentOperationsController::class, 'transition'])->name('transition');
});

Route::post('/funnel/stages', \App\Http\Controllers\SignupFunnelStageController::class)
    ->withoutMiddleware([\App\Http\Middleware\CaptureClickIds::class, \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class])
    ->middleware('throttle:45,1')->name('public-funnel.stage');
Route::get('/features', [LandingController::class, 'features'])->name('features');
Route::get('/how-it-works', [LandingController::class, 'howItWorks'])->name('how-it-works');
Route::get('/pricing', [LandingController::class, 'pricing'])->name('pricing');
Route::get('/about', [LandingController::class, 'about'])->name('about');
Route::get('/google-ads-management', [\App\Http\Controllers\MarketingPageController::class, 'googleAdsManagement'])->name('google-ads-management');
Route::get('/ai-ads-management', [\App\Http\Controllers\MarketingPageController::class, 'aiAdsManagement'])->name('ai-ads-management');
Route::get('/google-ads-setup', [\App\Http\Controllers\MarketingPageController::class, 'googleAdsSetup'])->name('google-ads-setup');

// The public calculator is separate from the site's homepage and signup funnel.
Route::domain('sitetospend.com')->get('/landingpage-v2', \App\Http\Controllers\LandingPageV2Controller::class)
    ->withoutMiddleware('web')->name('landingpage-v2');

// Both calculator versions use expiring, origin-bound requests without cookies.
Route::post('/partner-review/website', \App\Http\Controllers\PartnerWebsiteLookupController::class)
    ->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:10,1,partner-website:'])
    ->name('partner-review.website');
Route::post('/partner-review/keywords', [\App\Http\Controllers\PartnerWebsiteLookupController::class, 'keywords'])
    ->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:6,1,partner-keywords:'])
    ->name('partner-review.keywords');
Route::domain('sitetospend.com')->post('/partner-review/competitors', [\App\Http\Controllers\PartnerWebsiteLookupController::class, 'competitors'])
    ->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:5,1,partner-competitors:'])
    ->name('partner-review.competitors');
Route::domain('sitetospend.com')->post('/partner-review/independent', \App\Http\Controllers\IndependentReviewController::class)
    ->withoutMiddleware('web')
    ->middleware(['signed', 'throttle:5,1,partner-independent:'])
    ->name('partner-review.independent');

Route::get('/terms-of-service', [LegalController::class, 'terms'])->name('terms');
Route::get('/privacy-policy', [LegalController::class, 'privacy'])->name('privacy');

Route::get('/blog', [\App\Http\Controllers\HelpController::class, 'index'])->name('blog.index');
Route::get('/blog/{article}', [\App\Http\Controllers\HelpController::class, 'show'])->name('blog.show');

// Canonical pages only: shared guides belong to SiteToSpend; distinct vertical
// landing/pricing/how-it-works pages remain on their own domains.
Route::get('/sitemap.xml', [\App\Http\Controllers\TenantStaticController::class, 'sitemap'])->name('sitemap');
Route::get('/robots.txt', [\App\Http\Controllers\TenantStaticController::class, 'robots'])->name('robots');

/*
|--------------------------------------------------------------------------
| Health Check (Public — no auth, used by load balancers)
|--------------------------------------------------------------------------
*/
Route::get('/health', function () {
    $status = 'ok';
    $checks = [];

    // Database check
    try {
        \Illuminate\Support\Facades\DB::connection()->getPdo();
        $checks['database'] = 'ok';
    } catch (\Throwable $e) {
        $checks['database'] = 'failed';
        $status = 'degraded';
    }

    // Redis/Cache check
    try {
        \Illuminate\Support\Facades\Cache::store()->put('health_check', true, 10);
        $checks['cache'] = 'ok';
    } catch (\Throwable $e) {
        $checks['cache'] = 'failed';
        $status = 'degraded';
    }

    return response()->json([
        'status' => $status,
        'timestamp' => now()->toIso8601String(),
        'checks' => $checks,
    ], $status === 'ok' ? 200 : 503);
})->name('health');

Route::get('/dashboard', [DashboardController::class, 'index'])->middleware(['auth', 'verified', 'ensureUserHasCustomer'])->name('dashboard');

Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'page'])->name('notifications.index');

    // Creative Briefs — agent-generated creative tasks for human review
    Route::get('/creative-briefs', [\App\Http\Controllers\CreativeBriefController::class, 'index'])->name('creative-briefs.index');
    Route::post('/creative-briefs/{creativeBrief}/action', [\App\Http\Controllers\CreativeBriefController::class, 'action'])->name('creative-briefs.action');
    Route::post('/creative-briefs/{creativeBrief}/dismiss', [\App\Http\Controllers\CreativeBriefController::class, 'dismiss'])->name('creative-briefs.dismiss');
});

require __DIR__.'/auth.php';

/*
|--------------------------------------------------------------------------
| Subscription Routes
|--------------------------------------------------------------------------
|
| Here we define the routes for our subscription management.
| All routes in this group are protected by the 'auth' middleware,
| ensuring only logged-in users can access them. This is similar to
| a middleware group in a Go router like Gin or Echo.
|
*/
// Stopping impersonation is deliberately NOT behind the admin middleware.
//
// ImpersonationMiddleware runs in the web group and swaps the authenticated user
// to the person being impersonated — who is, by definition, not an admin. Any
// admin-gated route therefore 403s the moment impersonation begins, and this one
// is the way out, so an admin who started impersonating could never stop without
// logging out entirely.
//
// It is safe on `auth` alone: the controller reads impersonate_admin_id from the
// session and redirects to the dashboard when it is absent, so a user who has
// never been impersonated gains nothing by calling it.
Route::middleware(['auth'])->post(
    'admin/impersonate/stop',
    [App\Http\Controllers\Admin\ImpersonationController::class, 'stop']
)->name('admin.impersonation.stop');

Route::middleware(['auth'])->group(function () {
    // Route to display the pricing page.
    // GET /subscription/pricing
    Route::get('/subscription/pricing', [App\Http\Controllers\SubscriptionController::class, 'pricing'])->name('subscription.pricing');

    // Route to initiate a new subscription checkout session.
    // POST /subscription/checkout
    Route::post('/subscription/checkout', [App\Http\Controllers\SubscriptionController::class, 'checkout'])->name('subscription.checkout');

    Route::get('/subscription/checkout/{attempt}/cancel', [App\Http\Controllers\SubscriptionController::class, 'cancelCheckout'])
        ->whereUuid('attempt')->middleware('signed')->name('subscription.checkout.cancel');

    // Route to redirect the user to the Stripe Billing Portal.
    // GET /subscription/portal
    Route::get('/subscription/portal', [App\Http\Controllers\SubscriptionController::class, 'portal'])->name('subscription.portal');

    // Creative Usage & Boost Pack
    Route::get('/creative-usage', [App\Http\Controllers\CreativeBoostController::class, 'index'])->name('creative-usage');
    Route::post('/creative-boost/checkout', [App\Http\Controllers\CreativeBoostController::class, 'checkout'])
        ->middleware('throttle:5,1')
        ->name('creative-boost.checkout');
});

/*
|--------------------------------------------------------------------------
| Knowledge Base Routes
|--------------------------------------------------------------------------
|
| Routes for creating and managing the knowledge base.
|
*/
Route::middleware(['auth'])->group(function () {
    Route::get('/knowledge-base', [App\Http\Controllers\KnowledgeBaseController::class, 'index'])->name('knowledge-base.index');
    Route::get('/knowledge-base/create', [App\Http\Controllers\KnowledgeBaseController::class, 'create'])->name('knowledge-base.create');
    Route::get('/knowledge-base/status', [App\Http\Controllers\KnowledgeBaseController::class, 'status'])->name('knowledge-base.status');
    Route::post('/knowledge-base', [App\Http\Controllers\KnowledgeBaseController::class, 'store'])->middleware(['throttle:3,1', 'verified'])->name('knowledge-base.store');
    Route::post('/knowledge-base/search', [App\Http\Controllers\KnowledgeBaseController::class, 'search'])->middleware('throttle:30,1')->name('knowledge-base.search');
    Route::post('/knowledge-base/imports/{knowledgeImport}/start', [App\Http\Controllers\KnowledgeBaseController::class, 'startImport'])->middleware(['throttle:3,1', 'verified'])->name('knowledge-base.imports.start');
    Route::get('/knowledge-base/{knowledgeBase}', [App\Http\Controllers\KnowledgeBaseController::class, 'show'])->name('knowledge-base.show');
    Route::put('/knowledge-base/{knowledgeBase}', [App\Http\Controllers\KnowledgeBaseController::class, 'update'])->name('knowledge-base.update');
    Route::post('/knowledge-base/{knowledgeBase}/retry', [App\Http\Controllers\KnowledgeBaseController::class, 'retry'])->middleware(['throttle:6,1', 'verified'])->name('knowledge-base.retry');
    Route::post('/knowledge-base/{knowledgeBase}/replace', [App\Http\Controllers\KnowledgeBaseController::class, 'replace'])->middleware(['throttle:3,1', 'verified'])->name('knowledge-base.replace');
    Route::delete('/knowledge-base/{knowledgeBase}', [App\Http\Controllers\KnowledgeBaseController::class, 'destroy'])->name('knowledge-base.destroy');
});

/*
|--------------------------------------------------------------------------
| Brand Guidelines Routes
|--------------------------------------------------------------------------
|
| Routes for viewing and managing AI-extracted brand guidelines.
|
*/
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/purchase-tracking/pending', [App\Http\Controllers\PurchaseTrackingController::class, 'pending'])->middleware('throttle:60,1')->name('purchase-tracking.pending');
    Route::post('/purchase-tracking/{receipt}/invoked', [App\Http\Controllers\PurchaseTrackingController::class, 'invoked'])->whereNumber('receipt')->middleware('throttle:30,1')->name('purchase-tracking.invoked');
    // Route to display brand guidelines.
    // GET /brand-guidelines
    Route::get('/brand-guidelines', [App\Http\Controllers\BrandGuidelineController::class, 'index'])->name('brand-guidelines.index');

    // Route to update brand guidelines.
    // PUT /brand-guidelines/{brandGuideline}
    Route::put('/brand-guidelines/{brandGuideline}', [App\Http\Controllers\BrandGuidelineController::class, 'update'])->name('brand-guidelines.update');

    // Route to verify brand guidelines as accurate.
    // POST /brand-guidelines/{brandGuideline}/verify
    Route::post('/brand-guidelines/{brandGuideline}/suggestions', [App\Http\Controllers\BrandGuidelineController::class, 'acceptSuggestions'])->name('brand-guidelines.suggestions');

    Route::post('/brand-guidelines/{brandGuideline}/verify', [App\Http\Controllers\BrandGuidelineController::class, 'verify'])->name('brand-guidelines.verify');

    // Route to re-extract brand guidelines from knowledge base.
    // POST /brand-guidelines/re-extract — throttled: each click is a forced
    // full Gemini extraction (the freshness skip is bypassed on purpose).
    Route::post('/brand-guidelines/re-extract', [App\Http\Controllers\BrandGuidelineController::class, 'reExtract'])
        ->middleware('throttle:3,10')
        ->name('brand-guidelines.re-extract');

    // GET /brand-guidelines/status — polled while an extraction runs
    Route::get('/brand-guidelines/status', [App\Http\Controllers\BrandGuidelineController::class, 'status'])->name('brand-guidelines.status');

    // Route to export brand guidelines as PDF.
    // GET /brand-guidelines/export-pdf
    Route::get('/brand-guidelines/export-pdf', [App\Http\Controllers\BrandGuidelineController::class, 'exportPdf'])->name('brand-guidelines.export-pdf');
});

/*
|--------------------------------------------------------------------------
| Campaign Routes
|--------------------------------------------------------------------------
|
| Routes for creating and managing marketing campaigns.
|
*/
/*
 * Build a campaign for free; pay to put it live.
 *
 * All of this used to sit behind the `subscribed` middleware, so a signed-up
 * user was bounced to the pricing page before they could open the wizard —
 * asked for a card before the product had shown them anything. Sixteen accounts
 * reached "pasted their website" and exactly one ever subscribed.
 *
 * CampaignController@store already contained free-plan logic capping guests at
 * one campaign. That code could never run, because the middleware redirected
 * first. Moving these routes out is what makes the free tier real rather than
 * theoretical.
 *
 * The subscription gate now sits exactly where money is: deploying. That is
 * also where the ad-spend credit account is created and the first seven days
 * are charged, so a customer meets one payment moment instead of two.
 */
Route::middleware(['auth', 'verified'])->group(function () {
    // Route to display the campaign creation form.
    // GET /campaigns/create
    Route::get('/campaigns/create', [App\Http\Controllers\CampaignController::class, 'create'])->name('campaigns.create');

    // Route to display the new campaign creation wizard.
    // GET /campaigns/wizard
    Route::get('/campaigns/wizard', [App\Http\Controllers\CampaignController::class, 'wizard'])->name('campaigns.wizard');

    // A campaign's short URL should open the same detail page as the canonical
    // strategies URL. Without this GET route it collided with DELETE below and
    // direct links such as /campaigns/59 returned 405.
    Route::get('/campaigns/{campaign}', [App\Http\Controllers\CampaignController::class, 'show'])->name('campaigns.direct');

    // Creating a campaign dispatches GenerateStrategy, which spends real money
    // on Gemini. The free-plan cap in store() is the cost ceiling — see the
    // note there before loosening it.
    // POST /campaigns
    Route::post('/campaigns', [App\Http\Controllers\CampaignController::class, 'store'])->name('campaigns.store');

    // Route to display the strategies for a specific campaign.
    // GET /campaigns/{campaign}/strategies
    Route::get('/campaigns/{campaign}/strategies', [App\Http\Controllers\CampaignController::class, 'show'])->name('campaigns.show');

    // Route to display deployment status for a campaign.
    // GET /campaigns/{campaign}/deployment-status
    Route::get('/campaigns/{campaign}/deployment-status', [App\Http\Controllers\CampaignController::class, 'deploymentStatus'])->name('campaigns.deployment-status');

    Route::get('/campaigns/{campaign}/conversion-evidence/{strategy}', [App\Http\Controllers\CampaignOutcomeController::class, 'show'])->whereUuid('strategy')->name('campaigns.outcome.show');
    Route::post('/campaigns/{campaign}/conversion-evidence/{strategy}/google-tag', App\Http\Controllers\GoogleTagChallengeController::class)->whereUuid('strategy')->middleware('throttle:30,1')->name('campaigns.outcome.google-tag');
    Route::post('/campaigns/{campaign}/conversion-evidence/{strategy}/test', [App\Http\Controllers\CampaignOutcomeController::class, 'begin'])->whereUuid('strategy')->middleware('throttle:6,1')->name('campaigns.outcome.test');
    Route::post('/campaigns/{campaign}/conversion-evidence/{strategy}/setup', [App\Http\Controllers\CampaignOutcomeController::class, 'setup'])->whereUuid('strategy')->middleware('throttle:10,1')->name('campaigns.outcome.setup');
    Route::get('/campaigns/{campaign}/conversion-goal', [App\Http\Controllers\SetupConversionGoalController::class, 'edit'])->name('campaigns.conversion-goal.edit');
    Route::post('/campaigns/{campaign}/conversion-goal', [App\Http\Controllers\SetupConversionGoalController::class, 'update'])
        ->middleware('throttle:5,1')->name('campaigns.conversion-goal.update');
    Route::get('/campaigns/{campaign}/conversion-goal/status', [App\Http\Controllers\SetupConversionGoalController::class, 'status'])->name('campaigns.conversion-goal.status');

    // Route to display the collateral generation page for a specific campaign strategy.
    // GET /campaigns/{campaign}/{strategy}/collateral
    Route::get('/campaigns/{campaign}/{strategy}/collateral', [App\Http\Controllers\CollateralController::class, 'show'])->name('campaigns.collateral.show');

    Route::put('/campaigns/{campaign}/collateral-approval', [\App\Http\Controllers\CollateralApprovalController::class, 'update'])->name('campaigns.collateral-approval.update');
    Route::post('/campaigns/{campaign}/strategies/{strategy}/creative-release', [\App\Http\Controllers\CollateralApprovalController::class, 'release'])->name('campaigns.creative-release');

    // Reviewing and approving what the AI produced is part of deciding whether
    // to pay, so it stays free.
    // POST /campaigns/{campaign}/strategies/{strategy}/sign-off
    Route::post('/campaigns/{campaign}/strategies/{strategy}/sign-off', [App\Http\Controllers\CampaignController::class, 'signOffStrategy'])->name('campaigns.strategies.sign-off');

    // POST /campaigns/{campaign}/sign-off-all
    Route::post('/campaigns/{campaign}/sign-off-all', [App\Http\Controllers\CampaignController::class, 'signOffAllStrategies'])->name('campaigns.sign-off-all');

    // Accepting the suggested budget on an auto-generated campaign. Free,
    // because it is part of deciding whether to pay at all.
    // POST /campaigns/{campaign}/confirm-budget
    Route::post('/campaigns/{campaign}/confirm-budget', [App\Http\Controllers\CampaignController::class, 'confirmBudget'])->name('campaigns.confirm-budget');
    Route::get('/campaigns/{campaign}/market-research', [App\Http\Controllers\CampaignController::class, 'marketResearchStatus'])->name('campaigns.market-research.status');
    Route::post('/campaigns/{campaign}/market-research', [App\Http\Controllers\CampaignController::class, 'refreshMarketResearch'])
        ->middleware('throttle:3,10')->name('campaigns.market-research.refresh');

    // Recover a failed first build; this cannot replace an existing strategy.
    Route::post('/campaigns/{campaign}/retry-generation', [App\Http\Controllers\CampaignController::class, 'retryGeneration'])
        ->middleware('throttle:3,10')->name('campaigns.retry-generation');

    // Route to delete a campaign.
    // DELETE /campaigns/{campaign}
    Route::delete('/campaigns/{campaign}', [\App\Http\Controllers\CampaignController::class, 'destroy'])->name('campaigns.destroy');
});

/*
 * Paid: everything that spends money or puts ads in front of people.
 *
 * Deployment is the gate. Regeneration and the copilot stay here because both
 * are unmetered AI spend — a free account could otherwise loop them
 * indefinitely, and neither is needed to judge whether the first strategy is
 * any good.
 */
Route::middleware(['auth', 'verified', 'subscribed'])->group(function () {
    // Multi-touch attribution dashboard
    Route::get('/campaigns/{campaign}/attribution', [App\Http\Controllers\AttributionController::class, 'show'])->name('campaigns.attribution');

    // Route to regenerate strategies for a campaign.
    // POST /campaigns/{campaign}/regenerate-strategies
    Route::post('/campaigns/{campaign}/regenerate-strategies', [App\Http\Controllers\CampaignController::class, 'regenerateStrategies'])->name('campaigns.regenerate-strategies');

    // Campaign Copilot — conversational AI assistant per campaign
    Route::post('/api/campaigns/{campaign}/chat', [\App\Http\Controllers\CampaignCopilotController::class, 'chat'])->name('campaigns.copilot.chat');
    Route::get('/api/campaigns/{campaign}/chat/history', [\App\Http\Controllers\CampaignCopilotController::class, 'history'])->name('campaigns.copilot.history');
    Route::delete('/api/campaigns/{campaign}/chat', [\App\Http\Controllers\CampaignCopilotController::class, 'clear'])->name('campaigns.copilot.clear');

    // Deployment routes — the paywall. Also where the ad-spend credit account
    // is created and the first seven days are charged.
    Route::post('/deployment/toggle-collateral', [\App\Http\Controllers\DeploymentController::class, 'toggleCollateral'])
        ->name('deployment.toggle-collateral');
    Route::post('/deployment/deploy', [\App\Http\Controllers\DeploymentController::class, 'deploy'])
        ->name('deployment.deploy');
    Route::post('/deployment/deploy-platform', [\App\Http\Controllers\DeploymentController::class, 'deployPlatform'])
        ->name('deployment.deploy-platform');

    // AI-Generated Proposals
    Route::get('/proposals', [\App\Http\Controllers\ProposalController::class, 'index'])->name('proposals.index');
    Route::get('/proposals/create', [\App\Http\Controllers\ProposalController::class, 'create'])->name('proposals.create');
    Route::post('/proposals', [\App\Http\Controllers\ProposalController::class, 'store'])->name('proposals.store');
    Route::get('/proposals/{proposal}', [\App\Http\Controllers\ProposalController::class, 'show'])->name('proposals.show');
    Route::post('/proposals/{proposal}/retry', [\App\Http\Controllers\ProposalController::class, 'retry'])->name('proposals.retry');
    Route::get('/proposals/{proposal}/status', [\App\Http\Controllers\ProposalController::class, 'status'])->name('proposals.status');
    Route::get('/proposals/{proposal}/pdf', [\App\Http\Controllers\ProposalController::class, 'exportPdf'])->name('proposals.export-pdf');
});

/*
|--------------------------------------------------------------------------
| Ad Spend Billing Routes
|--------------------------------------------------------------------------
|
| Routes for managing ad spend credits and billing.
|
*/
Route::middleware(['auth', 'subscribed'])->group(function () {
    // Old billing emails used /billing. Keep their links useful after the
    // templates move to the named ad-spend billing route.
    Route::get('/billing', fn () => redirect()->route('billing.ad-spend'))->name('billing.legacy');

    // Dashboard view for ad spend billing
    Route::get('/billing/ad-spend', [App\Http\Controllers\AdSpendBillingController::class, 'index'])->name('billing.ad-spend');

    // API endpoints
    Route::get('/billing/ad-spend/balance', [App\Http\Controllers\AdSpendBillingController::class, 'getBalance'])->name('billing.ad-spend.balance');
    Route::get('/billing/ad-spend/transactions', [App\Http\Controllers\AdSpendBillingController::class, 'getTransactions'])->name('billing.ad-spend.transactions');
    Route::post('/billing/ad-spend/add-credit', [App\Http\Controllers\AdSpendBillingController::class, 'addCredit'])->name('billing.ad-spend.add-credit');
    Route::post('/billing/ad-spend/retry-payment', [App\Http\Controllers\AdSpendBillingController::class, 'retryPayment'])->name('billing.ad-spend.retry');
    Route::post('/billing/ad-spend/update-payment-method', [App\Http\Controllers\AdSpendBillingController::class, 'updatePaymentMethod'])->name('billing.ad-spend.update-payment-method');
    Route::get('/billing/ad-spend/reservations/{reservation}/confirm', [App\Http\Controllers\AdSpendBillingController::class, 'confirmReservation'])->whereNumber('reservation')->name('billing.ad-spend.confirm-reservation');
    Route::post('/billing/ad-spend/setup-for-deployment', [App\Http\Controllers\AdSpendBillingController::class, 'setupForDeployment'])->name('billing.ad-spend.setup-for-deployment');
});

/*
|--------------------------------------------------------------------------
| Admin Platform Management Routes
|--------------------------------------------------------------------------
*/
/*
|--------------------------------------------------------------------------
| Support Ticket Routes (User-Facing)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->group(function () {
    // In-app support chat. Throttled because each message costs an AI call and
    // fans out an email to every admin — a stuck client retrying would otherwise
    // spam the whole team.
    Route::get('/api/support/chat', [App\Http\Controllers\SupportChatController::class, 'session'])->name('support.chat.session');
    Route::post('/api/support/chat', [App\Http\Controllers\SupportChatController::class, 'send'])
        ->middleware('throttle:10,1')
        ->name('support.chat.send');

    Route::get('/support-tickets', [App\Http\Controllers\SupportTicketController::class, 'index'])->name('support-tickets.index');
    Route::get('/support-tickets/create', [App\Http\Controllers\SupportTicketController::class, 'create'])->name('support-tickets.create');
    Route::post('/support-tickets', [App\Http\Controllers\SupportTicketController::class, 'store'])->name('support-tickets.store');
    Route::get('/support-tickets/{supportTicket}', [App\Http\Controllers\SupportTicketController::class, 'show'])->name('support-tickets.show');
    Route::post('/support-tickets/{supportTicket}/reply', [App\Http\Controllers\SupportTicketController::class, 'reply'])->name('support-tickets.reply');
});

// Email inbox (only users with an assigned inbox can access)
Route::middleware(['auth'])->prefix('inbox')->name('inbox.')->group(function () {
    Route::get('/', [\App\Http\Controllers\EmailInboxController::class, 'index'])->name('index');
    Route::post('/send', [\App\Http\Controllers\EmailInboxController::class, 'send'])->name('send');
    Route::get('/attachments/{id}', [\App\Http\Controllers\EmailInboxController::class, 'attachment'])->name('attachment');
    Route::post('/threads/{threadId}/read', [\App\Http\Controllers\EmailInboxController::class, 'markRead'])->name('threads.read');
    Route::patch('/forwarding', [\App\Http\Controllers\EmailInboxController::class, 'updateForwarding'])->name('forwarding.update');
});

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::resource('platforms', App\Http\Controllers\Admin\EnabledPlatformController::class);
    Route::post('/platforms/{platform}/toggle', [App\Http\Controllers\Admin\EnabledPlatformController::class, 'toggle'])->name('platforms.toggle');
});

// Spectra own-site conversion event logger (public, throttled, fire-and-forget).
// Must NOT be auth-gated: the client fires it for anonymous visitors too
// (pricing_visit, try_now), so gating it hid every guest conversion from the
// admin dashboard. Event names are validated against a fixed allowlist.
Route::post('/spectra/conversion', function (\Illuminate\Http\Request $r) {
    $event = $r->input('event');
    $allowed = array_keys(array_filter(config('conversions.events', []), fn ($definition) => ($definition['mode'] ?? null) === 'client'));
    if (! in_array($event, $allowed, true)) {
        return response()->json(['ok' => false], 422);
    }
    // This browser endpoint feeds the event log beside the signup funnel.
    if (app(\App\Services\SignupFunnel::class)->ignoreBrowserTags($r)) {
        return response()->json(['ok' => true]);
    }
    $user = $r->user();
    // Click IDs come from the session first, then the user record. These events
    // fire mostly for anonymous visitors (pricing_visit, try_now), so reading
    // only $user->gclid stored null on every one of them and left us unable to
    // tell ad-driven conversions from organic ones.
    $clickIds = \App\Http\Middleware\CaptureClickIds::all();
    // Any Google identifier counts — on iOS it is gbraid/wbraid, not gclid.
    $identifiers = \App\Support\AdClickIdentifiers::google($clickIds);
    \App\Models\SpectraConversionEvent::record($event, $user?->id, [
        'gclid' => $identifiers ? reset($identifiers) : $user?->googleClickId(),
        'fbclid' => $clickIds['fbclid'] ?? $user?->fbclid,
    ]);

    return response()->json(['ok' => true]);
})->middleware('throttle:30,1')->name('spectra.conversion.log');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/customers/switch/{customer}', [App\Http\Controllers\CustomerController::class, 'switch'])->name('customers.switch');
    Route::get('/customers/create', [App\Http\Controllers\CustomerController::class, 'create'])->name('customers.create');
    Route::post('/customers', [App\Http\Controllers\CustomerController::class, 'store'])->name('customers.store');
    Route::get('/customers/{customer}/edit', [App\Http\Controllers\CustomerController::class, 'edit'])->name('customers.edit');
    Route::put('/customers/{customer}', [App\Http\Controllers\CustomerController::class, 'update'])->name('customers.update');

    // URL-first quick start onboarding
    Route::get('/quick-start', [App\Http\Controllers\QuickStartController::class, 'show'])->name('quick-start');
    // Throttled: every submission starts a full crawl + Gemini extraction.
    Route::post('/quick-start', [App\Http\Controllers\QuickStartController::class, 'process'])
        ->middleware('throttle:5,1')
        ->name('quick-start.process');
    // The post-QuickStart holding screen: narrates scan → brand extraction,
    // then hands off to the brand guidelines for sign-off.
    Route::post('/quick-start/business-brief', [App\Http\Controllers\QuickStartController::class, 'saveBrief'])
        ->middleware('throttle:5,1')->name('quick-start.business-brief');
    Route::get('/quick-start/scanning', [App\Http\Controllers\QuickStartController::class, 'scanning'])->name('quick-start.scanning');

    // One-and-done: a single USD setup fee instead of a subscription.
    Route::post('/setup-fee/checkout', [App\Http\Controllers\SetupFeeController::class, 'checkout'])->name('setup-fee.checkout');
    Route::get('/setup-fee/success', [App\Http\Controllers\SetupFeeController::class, 'success'])->name('setup-fee.success');
});

Route::middleware(['auth', 'can:update,customer'])->group(function () {
    // The controller additionally requires the *owner* role; this only
    // establishes that the customer in the URL is one of the caller's at all.
    Route::post('/customers/{customer}/invitations', [App\Http\Controllers\InvitationController::class, 'store'])->name('invitations.store');
});

Route::get('/invitations/accept/{token}', [App\Http\Controllers\InvitationController::class, 'accept'])->name('invitations.accept');

/*
|--------------------------------------------------------------------------
| Google Tag Manager (GTM) Routes
|--------------------------------------------------------------------------
*/
// can:update,customer at the group rather than a check inside each action:
// Customer is the one owned model the tenant scope cannot cover (it has no
// customer_id — it *is* the customer), so route-model binding here resolves any
// ID in the URL. CLAUDE.md asks for middleware over hand-rolled checks; this is
// the group where that matters most.
Route::middleware(['auth', 'can:update,customer'])->group(function () {
    // Show GTM setup page (snippet display + verification status)
    Route::get('/customers/{customer}/gtm/setup', [App\Http\Controllers\GTMSetupController::class, 'show'])->name('customers.gtm.setup');

    // Provision a platform-managed GTM container for the customer
    Route::post('/customers/{customer}/gtm/provision', [App\Http\Controllers\GTMSetupController::class, 'provision'])->name('customers.gtm.provision');

    // Verify the snippet is installed on the customer's website
    Route::post('/customers/{customer}/gtm/verify-installed', [App\Http\Controllers\GTMSetupController::class, 'verifyInstalled'])->name('customers.gtm.verify');

    // Re-scan website for any GTM detection
    Route::post('/customers/{customer}/gtm/rescan', [App\Http\Controllers\GTMSetupController::class, 'rescan'])->name('customers.gtm.rescan');

    // Email the snippet to whoever manages the customer's website. Throttled:
    // it sends mail to an address typed into the page.
    Route::post('/customers/{customer}/gtm/handoff', [App\Http\Controllers\GTMSetupController::class, 'handoff'])
        ->middleware('throttle:5,1')
        ->name('customers.gtm.handoff');

    // JSON: current GTM status
    Route::get('/customers/{customer}/gtm/status', [App\Http\Controllers\GTMSetupController::class, 'getStatus'])->name('customers.gtm.status');
});

/*
|--------------------------------------------------------------------------
| Facebook Ad Account Routes (Path A — Platform Business Manager)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'admin'])->group(function () {
    // Show the Facebook ad account setup page for a customer
    Route::get('/customers/{customer}/facebook/setup', [App\Http\Controllers\FacebookAdAccountController::class, 'show'])->name('customers.facebook.setup');

    // Assign a BM-managed ad account to the customer (System User token used for all ops)
    Route::post('/customers/{customer}/facebook/assign', [App\Http\Controllers\FacebookAdAccountController::class, 'assign'])->name('customers.facebook.assign');

    // Verify the platform System User still has access to the customer's ad account
    Route::post('/customers/{customer}/facebook/verify', [App\Http\Controllers\FacebookAdAccountController::class, 'verify'])->name('customers.facebook.verify');
});

/*
|--------------------------------------------------------------------------
| Ad Copy Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->group(function () {
    // Route to generate and store ad copy for a specific campaign and strategy.
    // POST /campaigns/{campaign}/strategies/{strategy}/ad-copy
    Route::post('/campaigns/{campaign}/strategies/{strategy}/ad-copy', [App\Http\Controllers\AdCopyController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('campaigns.ad-copy.store');

    // Route to generate and store an image for a specific campaign and strategy.
    // POST /campaigns/{campaign}/strategies/{strategy}/image
    Route::post('/campaigns/{campaign}/strategies/{strategy}/image', [App\Http\Controllers\ImageCollateralController::class, 'store'])
        ->middleware(['throttle:10,1', 'verified'])
        ->name('campaigns.collateral.image.store');

    // Route to refine an existing image collateral.
    // POST /image-collaterals/{image_collateral}
    Route::post('/image-collaterals/{image_collateral}', [App\Http\Controllers\ImageCollateralController::class, 'update'])->name('image-collaterals.update');

    Route::get('/image-collaterals/{image_collateral}/display-banners/{size}/{hash}', [App\Http\Controllers\ImageCollateralController::class, 'displayBanner'])
        ->where(['size' => '[0-9]+x[0-9]+', 'hash' => '[a-f0-9]{64}'])
        ->name('image-collaterals.display-banner');

    // Route to upload user-provided images for a specific campaign and strategy.
    Route::post('/campaigns/{campaign}/strategies/{strategy}/image/upload', [App\Http\Controllers\ImageCollateralController::class, 'upload'])
        ->middleware('throttle:20,1')
        ->name('campaigns.collateral.image.upload');

    // Route to delete an uploaded image collateral.
    Route::delete('/image-collaterals/{image_collateral}', [App\Http\Controllers\ImageCollateralController::class, 'destroy'])->name('image-collaterals.destroy');

    // Smart Asset Harvesting
    Route::get('/harvested-assets', [App\Http\Controllers\HarvestedAssetController::class, 'index'])->name('harvested-assets.index');
    Route::post('/harvested-assets/harvest', [App\Http\Controllers\HarvestedAssetController::class, 'harvest'])->name('harvested-assets.harvest');
    Route::post('/harvested-assets/{asset}/use', [App\Http\Controllers\HarvestedAssetController::class, 'useAsCollateral'])->name('harvested-assets.use');

    // Route to generate and store a video for a specific campaign and strategy.
    // POST /campaigns/{campaign}/strategies/{strategy}/video
    Route::post('/campaigns/{campaign}/strategies/{strategy}/video', [App\Http\Controllers\VideoCollateralController::class, 'store'])->name('campaigns.collateral.video.store');

    // Route to upload a user-provided video for a specific campaign and strategy.
    Route::post('/campaigns/{campaign}/strategies/{strategy}/video/upload', [App\Http\Controllers\VideoCollateralController::class, 'upload'])
        ->middleware('throttle:10,1')
        ->name('campaigns.collateral.video.upload');

    // Route to extend an existing Veo-generated video by up to 7 seconds
    // POST /video-collaterals/{video}/extend
    Route::post('/video-collaterals/{video}/extend', [App\Http\Controllers\VideoCollateralController::class, 'extend'])->name('video-collaterals.extend');

    // Route to delete an uploaded video collateral.
    Route::delete('/video-collaterals/{video}', [App\Http\Controllers\VideoCollateralController::class, 'destroy'])->name('video-collaterals.destroy');
});

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth:sanctum', 'verified'])->prefix('api')->group(function () {
    Route::get('/strategies/{strategy}/collateral', [App\Http\Controllers\CollateralController::class, 'getCollateralJson'])->name('api.collateral.show');
    Route::get('/campaigns/{campaign}/performance', [App\Http\Controllers\CampaignController::class, 'performance'])->name('api.campaigns.performance');
    Route::get('/campaigns/{campaign}/roi', [App\Http\Controllers\DashboardController::class, 'campaignRoi'])->name('api.campaigns.roi');
});

/*
|--------------------------------------------------------------------------
| Internal API Routes (Session Auth)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])->prefix('api')->group(function () {
    Route::get('/strategies/{strategy}/collateral', [\App\Http\Controllers\CollateralController::class, 'getCollateralJson'])
        ->name('api.collateral.show');

    Route::get('/campaigns/{campaign}', [\App\Http\Controllers\CampaignController::class, 'apiShow'])
        ->name('api.campaigns.show');

    Route::get('/customers/{customer}/pages', [\App\Http\Controllers\CustomerPageController::class, 'index'])
        ->name('api.customers.pages.index');

    // Notification routes
    Route::get('/notifications', [\App\Http\Controllers\NotificationController::class, 'index'])
        ->name('api.notifications.index');
    Route::post('/notifications/{notification}/read', [\App\Http\Controllers\NotificationController::class, 'markAsRead'])
        ->name('api.notifications.read');
    Route::post('/notifications/read-all', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead'])
        ->name('api.notifications.read-all');
    Route::delete('/notifications/{notification}', [\App\Http\Controllers\NotificationController::class, 'destroy'])
        ->name('api.notifications.destroy');
    Route::get('/notifications/preferences', [\App\Http\Controllers\NotificationController::class, 'preferences'])
        ->name('api.notifications.preferences');
    Route::post('/notifications/preferences', [\App\Http\Controllers\NotificationController::class, 'updatePreferences'])
        ->name('api.notifications.preferences.update');

    // Setup progress routes
    Route::get('/setup-progress', [\App\Http\Controllers\SetupProgressController::class, 'index'])
        ->name('api.setup-progress.index');

    // What this customer's market is worth. Throttled because a cache miss is
    // a pair of Keyword Planner calls against the shared MCC quota.
    Route::get('/forecast', [\App\Http\Controllers\ForecastController::class, 'show'])
        ->middleware('throttle:30,1')
        ->name('api.forecast.show');
    Route::post('/forecast/order-value', [\App\Http\Controllers\ForecastController::class, 'storeOrderValue'])
        ->middleware('throttle:20,1')
        ->name('api.forecast.order-value');

    // Deployment status polling
    Route::get('/campaigns/{campaign}/deployment-status', [\App\Http\Controllers\CampaignController::class, 'apiDeploymentStatus'])
        ->name('api.campaigns.deployment-status');

    // Agent activity feed
    Route::get('/agent-activities', [\App\Http\Controllers\AgentActivityController::class, 'index'])
        ->name('api.agent-activities.index');

    // Automation health summary (admin-only) — per-job run traces from agent_runs
    Route::get('/admin/agent-health', [\App\Http\Controllers\AgentActivityController::class, 'health'])
        ->middleware('admin')->name('admin.agent-health');
});

/*
|--------------------------------------------------------------------------
| Admin Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'admin'])->prefix('admin')->group(function () {
    // Previously sent reconciliation alerts linked to /admin.
    Route::get('/', fn () => redirect()->route('admin.revenue.index'))->name('admin.legacy');

    // The admin landing page. Also the post-2FA redirect target (see
    // Admin\TwoFactorController) and both nav links in AuthenticatedLayout, so
    // it must render rather than redirect.
    Route::get('dashboard', [App\Http\Controllers\Admin\UsageDashboardController::class, 'index'])->name('admin.dashboard');
    Route::get('agent-observatory', App\Http\Controllers\Admin\AgentObservatoryController::class)->name('admin.agent-observatory');
    Route::get('automation-health', [\App\Http\Controllers\AgentActivityController::class, 'healthPage'])->name('admin.automation-health');
    Route::get('help', fn () => \Inertia\Inertia::render('Admin/PlatformSetupGuide'))->name('admin.help');
    Route::get('users', [App\Http\Controllers\Admin\UserController::class, 'usersIndex'])->name('admin.users.index');
    Route::get('customers', [App\Http\Controllers\Admin\CustomerController::class, 'customersIndex'])->name('admin.customers.index');
    Route::get('customers/{customer}', [App\Http\Controllers\Admin\CustomerController::class, 'customerShow'])->name('admin.customers.show');
    Route::get('customers/{customer}/dashboard', [App\Http\Controllers\Admin\CustomerController::class, 'customerDashboard'])->name('admin.customers.dashboard');
    Route::get('customers/{customer}/workspace', [App\Http\Controllers\Admin\CustomerController::class, 'customerWorkspace'])->name('admin.customers.workspace');
    Route::get('customers/{customer}/knowledge-status', [App\Http\Controllers\Admin\CustomerController::class, 'knowledgeStatus'])->name('admin.customers.knowledge-status');
    Route::get('campaigns/{campaign}', [App\Http\Controllers\Admin\CampaignController::class, 'campaignShow'])->name('admin.campaigns.show');
    Route::get('campaigns/{campaign}/performance', [App\Http\Controllers\Admin\CampaignController::class, 'campaignPerformance'])->name('admin.campaigns.performance');
    Route::post('campaigns/{campaign}/pause', [App\Http\Controllers\Admin\CampaignController::class, 'pauseCampaign'])->name('admin.campaigns.pause');
    Route::post('campaigns/{campaign}/start', [App\Http\Controllers\Admin\CampaignController::class, 'startCampaign'])->name('admin.campaigns.start');
    Route::post('campaigns/{campaign}/admin-deploy', [App\Http\Controllers\Admin\CampaignController::class, 'adminDeployCampaign'])->name('admin.campaigns.admin-deploy');
    Route::put('campaigns/{campaign}', [App\Http\Controllers\Admin\CampaignController::class, 'updateCampaign'])->name('admin.campaigns.update');
    Route::get('notifications', [App\Http\Controllers\Admin\NotificationController::class, 'notificationsIndex'])->name('admin.notifications.index');
    Route::get('notification-templates', [App\Http\Controllers\Admin\NotificationController::class, 'notificationTemplatesIndex'])->name('admin.notification-templates.index');
    Route::post('notification-templates', [App\Http\Controllers\Admin\NotificationController::class, 'updateNotificationTemplate'])->name('admin.notification-templates.update');
    Route::post('notification-templates/preview', [App\Http\Controllers\Admin\NotificationController::class, 'previewNotificationTemplate'])->name('admin.notification-templates.preview');
    Route::post('notification-templates/test', [App\Http\Controllers\Admin\NotificationController::class, 'sendTestNotificationTemplate'])->name('admin.notification-templates.test');
    Route::get('settings', [App\Http\Controllers\Admin\SettingsController::class, 'settingsIndex'])->name('admin.settings.index');
    Route::get('conversions', [App\Http\Controllers\Admin\ConversionTrackingController::class, 'conversionTrackingIndex'])->name('admin.conversions.index');
    Route::post('settings', [App\Http\Controllers\Admin\SettingsController::class, 'updateSettings'])->name('admin.settings.update');
    Route::post('users/{user}/promote', [App\Http\Controllers\Admin\UserController::class, 'promoteToAdmin'])->name('admin.users.promote');
    Route::post('customers/{customer}/reconcile-spend', [App\Http\Controllers\Admin\CustomerBillingController::class, 'reconcileSpend'])->name('admin.customers.reconcile-spend');
    // One-time setup engagements: closes the engagement and emails the keys.
    Route::post('customers/{customer}/handover', [App\Http\Controllers\Admin\CustomerController::class, 'markHandedOver'])->name('admin.customers.handover');
    Route::get('customers/{customer}/credit-ledger', [App\Http\Controllers\Admin\CustomerBillingController::class, 'customerCreditLedger'])->name('admin.customers.credit-ledger');
    Route::put('customers/{customer}', [App\Http\Controllers\Admin\CustomerController::class, 'updateCustomerFacebook'])->name('admin.customers.update-facebook');
    Route::put('customers/{customer}/microsoft', [App\Http\Controllers\Admin\CustomerController::class, 'updateCustomerMicrosoft'])->name('admin.customers.update-microsoft');
    Route::put('customers/{customer}/google', [App\Http\Controllers\Admin\CustomerController::class, 'updateCustomerGoogle'])->name('admin.customers.update-google');
    Route::delete('customers/{customer}', [App\Http\Controllers\Admin\CustomerController::class, 'deleteCustomer'])->name('admin.customers.delete');
    Route::post('customers/{customer}/restore', [App\Http\Controllers\Admin\CustomerController::class, 'restoreCustomer'])->name('admin.customers.restore')->withTrashed();
    Route::post('users/{user}/ban', [App\Http\Controllers\Admin\UserController::class, 'banUser'])->name('admin.users.ban');
    Route::delete('users/{user}', [App\Http\Controllers\Admin\UserController::class, 'deleteUser'])->name('admin.users.delete');
    Route::post('users/{user}/assign-plan', [App\Http\Controllers\Admin\UserController::class, 'assignPlan'])->name('admin.users.assign-plan');

    // Execution Metrics Dashboard (Admin Only)
    // Two-factor. These stay reachable without having passed the challenge,
    // or the requirement becomes a locked door with the key behind it.
    Route::get('two-factor', [App\Http\Controllers\Admin\TwoFactorController::class, 'show'])->name('admin.two-factor.show');
    Route::post('two-factor/enrol', [App\Http\Controllers\Admin\TwoFactorController::class, 'enrol'])->name('admin.two-factor.enrol');
    Route::post('two-factor/confirm', [App\Http\Controllers\Admin\TwoFactorController::class, 'confirm'])->name('admin.two-factor.confirm');
    Route::get('two-factor/challenge', [App\Http\Controllers\Admin\TwoFactorController::class, 'challenge'])->name('admin.two-factor.challenge');
    Route::post('two-factor/verify', [App\Http\Controllers\Admin\TwoFactorController::class, 'verify'])->name('admin.two-factor.verify');
    Route::post('two-factor/disable', [App\Http\Controllers\Admin\TwoFactorController::class, 'disable'])->name('admin.two-factor.disable');

    // Global search — the one thing 71 admin routes had no way to do.
    Route::get('search', App\Http\Controllers\Admin\SearchController::class)->name('admin.search');

    Route::get('execution-metrics', [App\Http\Controllers\Admin\ExecutionMetricsController::class, 'index'])->name('admin.execution.metrics');
    Route::get('execution-metrics/{strategy}', [App\Http\Controllers\Admin\ExecutionMetricsController::class, 'show'])->name('admin.execution.detail');
    Route::post('users/{user}/unban', [App\Http\Controllers\Admin\UserController::class, 'unbanUser'])->name('admin.users.unban');
    Route::post('users/{user}/inbox', [App\Http\Controllers\Admin\UserController::class, 'assignInbox'])->name('admin.users.inbox.assign');
    Route::delete('users/{user}/inbox', [App\Http\Controllers\Admin\UserController::class, 'removeInbox'])->name('admin.users.inbox.remove');
    Route::post('notification', [App\Http\Controllers\Admin\NotificationController::class, 'sendNotification'])->name('admin.notification.send');

    // Impersonation. Only start is admin-gated — see the stop route below.
    // The customer route must be registered before the {user} route, or
    // "impersonate/customer/…" would bind "customer" as a user id.
    Route::post('impersonate/customer/{customer}', [App\Http\Controllers\Admin\ImpersonationController::class, 'startCustomer'])->name('admin.impersonation.start-customer');
    Route::post('impersonate/{user}', [App\Http\Controllers\Admin\ImpersonationController::class, 'start'])->name('admin.impersonation.start');

    // System Health Dashboard
    Route::get('system-health', [App\Http\Controllers\Admin\SystemHealthController::class, 'index'])->name('admin.health.index');
    Route::get('system-health/check', [App\Http\Controllers\Admin\SystemHealthController::class, 'check'])->name('admin.health.check');
    Route::post('system-health/retry-job/{id}', [App\Http\Controllers\Admin\SystemHealthController::class, 'retryJob'])->name('admin.health.retry-job');
    Route::delete('system-health/delete-job/{id}', [App\Http\Controllers\Admin\SystemHealthController::class, 'deleteJob'])->name('admin.health.delete-job');
    Route::post('system-health/flush-jobs', [App\Http\Controllers\Admin\SystemHealthController::class, 'flushFailedJobs'])->name('admin.health.flush-jobs');

    // Revenue Dashboard
    Route::get('revenue', [App\Http\Controllers\Admin\RevenueController::class, 'index'])->name('admin.revenue.index');
    Route::post('revenue/refund/{chargeId}', [App\Http\Controllers\Admin\RevenueController::class, 'refund'])->name('admin.revenue.refund');

    // AI Cost Dashboard
    Route::get('ai-costs', [App\Http\Controllers\Admin\AiCostController::class, 'index'])->name('admin.ai-costs.index');

    // Activity Logs
    Route::get('activity-logs', [App\Http\Controllers\Admin\ActivityLogController::class, 'index'])->name('admin.activity.index');
    Route::get('activity-logs/stats', [App\Http\Controllers\Admin\ActivityLogController::class, 'stats'])->name('admin.activity.stats');
    Route::get('activity-logs/export', [App\Http\Controllers\Admin\ActivityLogController::class, 'export'])->name('admin.activity.export');

    // Support Tickets (Admin)
    // Follow-up email chains — copy, timing and recipients, editable without a deploy.
    Route::get('email-sequences', [App\Http\Controllers\Admin\EmailSequenceController::class, 'index'])->name('admin.email-sequences.index');
    Route::put('email-sequences/{sequence}', [App\Http\Controllers\Admin\EmailSequenceController::class, 'updateSequence'])->name('admin.email-sequences.update');
    Route::put('email-sequence-steps/{step}', [App\Http\Controllers\Admin\EmailSequenceController::class, 'updateStep'])->name('admin.email-sequence-steps.update');
    Route::post('email-sequences/{sequence}/steps', [App\Http\Controllers\Admin\EmailSequenceController::class, 'storeStep'])->name('admin.email-sequence-steps.store');
    Route::delete('email-sequence-steps/{step}', [App\Http\Controllers\Admin\EmailSequenceController::class, 'destroyStep'])->name('admin.email-sequence-steps.destroy');
    // Preview and test send are deliberately outside the enabled/disabled
    // gate: reading the copy is what you do before going live.
    Route::post('email-sequence-steps/{step}/preview', [App\Http\Controllers\Admin\EmailSequenceController::class, 'previewStep'])->name('admin.email-sequence-steps.preview');
    Route::post('email-sequence-steps/{step}/test', [App\Http\Controllers\Admin\EmailSequenceController::class, 'sendTest'])->name('admin.email-sequence-steps.test');
    Route::post('email-sequences/image', [App\Http\Controllers\Admin\EmailSequenceController::class, 'uploadImage'])->name('admin.email-sequences.image');

    Route::get('support-tickets', [App\Http\Controllers\Admin\SupportTicketController::class, 'index'])->name('admin.support-tickets.index');
    Route::get('support-tickets/{supportTicket}', [App\Http\Controllers\Admin\SupportTicketController::class, 'show'])->name('admin.support-tickets.show');
    Route::put('support-tickets/{supportTicket}', [App\Http\Controllers\Admin\SupportTicketController::class, 'update'])->name('admin.support-tickets.update');

    // Plans Management
    Route::get('plans', [App\Http\Controllers\Admin\PlanController::class, 'index'])->name('admin.plans.index');
    Route::post('plans', [App\Http\Controllers\Admin\PlanController::class, 'store'])->name('admin.plans.store');
    Route::put('plans/{plan}', [App\Http\Controllers\Admin\PlanController::class, 'update'])->name('admin.plans.update');
    Route::delete('plans/{plan}', [App\Http\Controllers\Admin\PlanController::class, 'destroy'])->name('admin.plans.destroy');

    // MCC Accounts Management
    Route::get('mcc-accounts', [App\Http\Controllers\Admin\MccAccountController::class, 'index'])->name('admin.mcc-accounts.index');
    Route::post('mcc-accounts', [App\Http\Controllers\Admin\MccAccountController::class, 'store'])->name('admin.mcc-accounts.store');
    Route::put('mcc-accounts/{mccAccount}', [App\Http\Controllers\Admin\MccAccountController::class, 'update'])->name('admin.mcc-accounts.update');
    Route::post('mcc-accounts/{mccAccount}/activate', [App\Http\Controllers\Admin\MccAccountController::class, 'activate'])->name('admin.mcc-accounts.activate');
    Route::delete('mcc-accounts/{mccAccount}', [App\Http\Controllers\Admin\MccAccountController::class, 'destroy'])->name('admin.mcc-accounts.destroy');

    // Feature Flags
    Route::get('feature-flags', [App\Http\Controllers\Admin\FeatureFlagController::class, 'index'])->name('admin.feature-flags.index');
    Route::post('feature-flags/{feature}/toggle', [App\Http\Controllers\Admin\FeatureFlagController::class, 'toggle'])->name('admin.feature-flags.toggle');
    Route::post('feature-flags/{feature}/purge', [App\Http\Controllers\Admin\FeatureFlagController::class, 'purge'])->name('admin.feature-flags.purge');

    // Runtime Exceptions
    Route::get('runtime-exceptions', [App\Http\Controllers\Admin\RuntimeExceptionController::class, 'index'])->name('admin.runtime-exceptions.index');
    Route::get('runtime-exceptions/{runtimeException}', [App\Http\Controllers\Admin\RuntimeExceptionController::class, 'show'])->name('admin.runtime-exceptions.show');
    Route::delete('runtime-exceptions/{runtimeException}', [App\Http\Controllers\Admin\RuntimeExceptionController::class, 'destroy'])->name('admin.runtime-exceptions.destroy');
    Route::post('runtime-exceptions/flush', [App\Http\Controllers\Admin\RuntimeExceptionController::class, 'flush'])->name('admin.runtime-exceptions.flush');
});

/*
|--------------------------------------------------------------------------
| Strategy Routes
|--------------------------------------------------------------------------
|
| Routes for managing marketing strategies.
|
*/
Route::middleware(['auth'])->group(function () {
    // Route to display the strategy creation form.
    // GET /strategies/create
    Route::get('/strategies/create', [App\Http\Controllers\StrategyController::class, 'create'])->name('strategies.create');

    // Route to handle the form submission and create a new strategy.
    // POST /strategies
    Route::post('/strategies', [App\Http\Controllers\StrategyController::class, 'store'])->name('strategies.store');

    // Route to display a specific strategy for editing.
    // GET /strategies/{strategy}/edit
    Route::get('/strategies/{strategy}/edit', [App\Http\Controllers\StrategyController::class, 'edit'])->name('strategies.edit');

    // Route to update a strategy.
    // PUT /strategies/{strategy}
    Route::put('/strategies/{strategy}', [App\Http\Controllers\StrategyController::class, 'update'])->name('strategies.update');

    // Route to delete a strategy.
    // DELETE /strategies/{strategy}
    Route::delete('/strategies/{strategy}', [App\Http\Controllers\StrategyController::class, 'destroy'])->name('strategies.destroy');
});

/*
|--------------------------------------------------------------------------
| Report Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/status', [ReportController::class, 'status'])->name('reports.status');
    Route::post('/reports/generate', [ReportController::class, 'generate'])->name('reports.generate');
    Route::get('/reports/{period}/{date}/download', [ReportController::class, 'download'])->name('reports.download');
    Route::get('/reports/settings', [ReportController::class, 'settings'])->name('reports.settings');
    Route::post('/reports/branding', [ReportController::class, 'updateBranding'])->name('reports.branding.update');
});

/*
|--------------------------------------------------------------------------
| Keyword Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/keywords', [KeywordController::class, 'index'])->name('keywords.index');
    Route::get('/keywords/research', [KeywordController::class, 'research'])->name('keywords.research');
    Route::post('/keywords/research', [KeywordController::class, 'doResearch'])->name('keywords.do-research');
    Route::post('/keywords/inline-research', [KeywordController::class, 'inlineResearch'])->name('keywords.inline-research');
    Route::post('/keywords/add', [KeywordController::class, 'addToCampaign'])->name('keywords.add-to-campaign');
    Route::post('/keywords/bulk', [KeywordController::class, 'bulkAction'])->name('keywords.bulk');
    Route::get('/keywords/competitor-gap', [KeywordController::class, 'competitorGap'])->name('keywords.competitor-gap');
    Route::get('/keywords/negative-lists', [KeywordController::class, 'negativeLists'])->name('keywords.negative-lists');
    Route::post('/keywords/negative-lists', [KeywordController::class, 'storeNegativeList'])->name('keywords.negative-lists.store');
    Route::put('/keywords/negative-lists/{list}', [KeywordController::class, 'updateNegativeList'])->name('keywords.negative-lists.update');
    Route::delete('/keywords/negative-lists/{list}', [KeywordController::class, 'destroyNegativeList'])->name('keywords.negative-lists.destroy');
});

/*
|--------------------------------------------------------------------------
| Budget Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/budget', [BudgetController::class, 'allocator'])->name('budget.allocator');
    Route::put('/budget', [BudgetController::class, 'updateAllocation'])->name('budget.update');
    Route::post('/budget/rebalance', [BudgetController::class, 'rebalance'])->name('budget.rebalance');
    Route::get('/budget/history', [BudgetController::class, 'history'])->name('budget.history');
});

/*
|--------------------------------------------------------------------------
| Persona Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/personas', [PersonaController::class, 'index'])->name('personas.index');
    Route::post('/personas/generate', [PersonaController::class, 'generate'])->name('personas.generate');
    Route::post('/personas', [PersonaController::class, 'store'])->name('personas.store');
    Route::put('/personas/{persona}', [PersonaController::class, 'update'])->name('personas.update');
    Route::delete('/personas/{persona}', [PersonaController::class, 'destroy'])->name('personas.destroy');
});

/*
|--------------------------------------------------------------------------
| Integration Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
    Route::get('/integrations/status', [IntegrationController::class, 'status'])->name('integrations.status');
    Route::post('/integrations/connect', [IntegrationController::class, 'connect'])->name('integrations.connect');
    Route::post('/integrations/{integration}/disconnect', [IntegrationController::class, 'disconnect'])->name('integrations.disconnect');
    Route::post('/integrations/{integration}/sync', [IntegrationController::class, 'sync'])->name('integrations.sync');
    Route::get('/integrations/conversions', [IntegrationController::class, 'conversions'])->name('integrations.conversions');
    Route::get('/integrations/conversions/status', [IntegrationController::class, 'conversionStatus'])->name('integrations.conversions.status');
    Route::post('/integrations/retry-upload', [IntegrationController::class, 'retryUpload'])->name('integrations.retry-upload');
});

/*
|--------------------------------------------------------------------------
| Google API OAuth (for API verification / screen recording)
|--------------------------------------------------------------------------
|
| Admin-only, and it has to be.
|
| This is the flow Spectra walks Google through when submitting the app for API
| verification. It requests the `adwords` scope and writes a per-user Connection
| row holding the resulting tokens — which is a per-customer OAuth flow, the one
| thing the management-account rule in CLAUDE.md forbids outright. It sat behind
| `auth` alone under a /settings/ path, so any signed-in customer could reach it
| and hand us Google Ads access we must not hold.
|
| Nothing in the product links here; it is reached by typing the URL, which is
| what an admin doing a verification recording does.
*/
Route::middleware(['auth', 'admin'])->group(function () {
    Route::post('/settings/google-api/tracking-authorize', [App\Http\Controllers\GTMPlatformAuthorizationController::class, 'start'])->middleware('throttle:5,1')->name('google-api.tracking-authorize');
    Route::get('/settings/google-api', [App\Http\Controllers\GoogleApiOAuthController::class, 'show'])->name('google-api.show');
    Route::get('/settings/google-api/connect', [App\Http\Controllers\GoogleApiOAuthController::class, 'redirect'])->name('google-api.redirect');
    Route::get('/settings/google-api/callback', [App\Http\Controllers\GoogleApiOAuthController::class, 'callback'])->name('google-api.callback');
    Route::get('/settings/google-api/success', [App\Http\Controllers\GoogleApiOAuthController::class, 'success'])->name('google-api.success');
    Route::get('/settings/google-api/verify', [App\Http\Controllers\GoogleApiOAuthController::class, 'verify'])->name('google-api.verify');
    Route::post('/settings/google-api/disconnect', [App\Http\Controllers\GoogleApiOAuthController::class, 'disconnect'])->name('google-api.disconnect');
});

/*
|--------------------------------------------------------------------------
| Facebook API OAuth (for API verification / screen recording)
|--------------------------------------------------------------------------
|
| Admin-only, for the same reason as the Google group above: it asks for
| `ads_management` and `business_management` and stores the token on a per-user
| Connection row, which is the per-customer OAuth pattern the management-account
| rule forbids. This one also exposes a POST that creates a real test campaign.
*/
Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/settings/facebook-api', [App\Http\Controllers\FacebookApiOAuthController::class, 'show'])->name('facebook-api.show');
    Route::get('/settings/facebook-api/connect', [App\Http\Controllers\FacebookApiOAuthController::class, 'redirect'])->name('facebook-api.redirect');
    Route::get('/settings/facebook-api/callback', [App\Http\Controllers\FacebookApiOAuthController::class, 'callback'])->name('facebook-api.callback');
    Route::get('/settings/facebook-api/success', [App\Http\Controllers\FacebookApiOAuthController::class, 'success'])->name('facebook-api.success');
    Route::get('/settings/facebook-api/verify', [App\Http\Controllers\FacebookApiOAuthController::class, 'verify'])->name('facebook-api.verify');
    Route::post('/settings/facebook-api/disconnect', [App\Http\Controllers\FacebookApiOAuthController::class, 'disconnect'])->name('facebook-api.disconnect');
    Route::post('/settings/facebook-api/test-campaign', [App\Http\Controllers\FacebookApiOAuthController::class, 'createTestCampaign'])->name('facebook-api.test-campaign');
    Route::post('/settings/facebook-api/review-pixel', [App\Http\Controllers\FacebookApiOAuthController::class, 'provisionReviewPixel'])->middleware('throttle:4,1,meta-review-pixel:')->name('facebook-api.review-pixel');
});

/*
|--------------------------------------------------------------------------
| Product / Shopping Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/products', [ProductController::class, 'index'])->name('products.index');
    Route::post('/products/feeds', [ProductController::class, 'createFeed'])->name('products.feeds.create');
    Route::put('/products/feeds/{feed}', [ProductController::class, 'updateFeed'])->name('products.feeds.update');
    Route::post('/products/feeds/{feed}/sync', [ProductController::class, 'syncFeed'])->name('products.feeds.sync');
    Route::delete('/products/feeds/{feed}', [ProductController::class, 'deleteFeed'])->name('products.feeds.delete');
    Route::get('/products/list', [ProductController::class, 'products'])->name('products.list');
});

/*
|--------------------------------------------------------------------------
| SEO Tools Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/seo', [SeoController::class, 'index'])->name('seo.index');
    Route::get('/seo/work-status', [SeoController::class, 'workStatus'])->name('seo.work-status');
    Route::post('/seo/audit', [SeoController::class, 'runAudit'])->name('seo.audit');
    Route::post('/seo/search-console/verify', [SeoController::class, 'verifySearchConsole'])->middleware('throttle:4,60')->name('seo.search-console.verify');
    Route::post('/seo/indexing/check', [SeoController::class, 'checkIndexing'])->middleware('throttle:4,60')->name('seo.indexing.check');
    Route::get('/seo/audit/{audit}', [SeoController::class, 'auditDetail'])->name('seo.audit.detail');
    Route::get('/seo/rankings', [SeoController::class, 'rankings'])->name('seo.rankings');
    Route::post('/seo/rankings/track', [SeoController::class, 'trackKeywords'])->name('seo.rankings.track');
    Route::get('/seo/backlinks', [SeoController::class, 'backlinks'])->name('seo.backlinks');
    Route::get('/seo/backlinks/status', [SeoController::class, 'backlinkStatus'])->name('seo.backlinks.status');
    Route::post('/seo/backlinks/refresh', [SeoController::class, 'refreshBacklinks'])->middleware('throttle:4,60')->name('seo.backlinks.refresh');
    Route::get('/seo/competitors', [SeoController::class, 'competitorComparison'])->name('seo.competitors');
    Route::post('/seo/competitors/refresh', [SeoController::class, 'refreshCompetitors'])->name('seo.competitors.refresh');
    Route::get('/seo/competitors/actions', [SeoController::class, 'competitorActions'])->name('seo.competitors.actions');
    Route::post('/seo/competitors/review-campaigns', [SeoController::class, 'reviewCompetitorCampaigns'])->middleware('throttle:6,60')->name('seo.competitors.review-campaigns');

    // CRO Audits
    Route::get('/seo/cro', [App\Http\Controllers\CroController::class, 'index'])->name('seo.cro');
    Route::get('/seo/cro/{audit}', [App\Http\Controllers\CroController::class, 'show'])->name('seo.cro.show');
    Route::post('/seo/cro/run', [App\Http\Controllers\CroController::class, 'run'])->name('seo.cro.run');
});

/*
|--------------------------------------------------------------------------
| Strategy War Room
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    Route::get('/strategy/war-room', [App\Http\Controllers\WarRoomController::class, 'index'])->name('strategy.war-room');
    Route::post('/strategy/war-room/recommendations/{recommendation}/approve', [App\Http\Controllers\WarRoomController::class, 'approveRecommendation'])->name('strategy.war-room.recommendations.approve');
    Route::post('/strategy/war-room/recommendations/{recommendation}/reject', [App\Http\Controllers\WarRoomController::class, 'rejectRecommendation'])->name('strategy.war-room.recommendations.reject');
    Route::post('/strategy/war-room/competitors', [App\Http\Controllers\WarRoomController::class, 'addCompetitor'])->name('strategy.war-room.competitors.add');
    Route::delete('/strategy/war-room/competitors/{competitor}', [App\Http\Controllers\WarRoomController::class, 'removeCompetitor'])->name('strategy.war-room.competitors.remove');
});

/*
|--------------------------------------------------------------------------
| Advanced Analytics Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'ensureUserHasCustomer'])->group(function () {
    // Redirect old analytics pages to the unified dashboard
    Route::get('/analytics', fn () => redirect()->route('dashboard'))->name('analytics.index');
    Route::get('/analytics/cross-platform', fn () => redirect()->route('dashboard'))->name('analytics.cross-platform');
    Route::get('/analytics/roi', fn () => redirect()->route('dashboard'))->name('analytics.roi');
    // Attribution stays as its own page
    Route::get('/analytics/attribution', [AnalyticsController::class, 'attribution'])->name('analytics.attribution');
});

/*
|--------------------------------------------------------------------------
| Sandbox Simulation Routes
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'admin'])->group(function () {
    Route::get('/sandbox', [App\Http\Controllers\SandboxController::class, 'index'])->name('sandbox.index');
    Route::post('/sandbox/launch', [App\Http\Controllers\SandboxController::class, 'launch'])->name('sandbox.launch');
    Route::get('/sandbox/{customer}/results', [App\Http\Controllers\SandboxController::class, 'results'])->name('sandbox.results');
    Route::delete('/sandbox/{customer}', [App\Http\Controllers\SandboxController::class, 'destroy'])->name('sandbox.destroy');

    // One-time YouTube OAuth flow. Both halves are admin-only: the callback
    // writes GOOGLE_YOUTUBE_REFRESH_TOKEN, the single credential every
    // customer's ad videos are uploaded with, so an unauthenticated caller
    // could point the whole platform's uploads at their own channel. The
    // session does carry over — Google's redirect is a top-level GET, which
    // sends a SameSite=lax cookie — and the controller checks a state nonce
    // against it as well.
    Route::get('/youtube/auth', [App\Http\Controllers\YouTubeAuthController::class, 'redirect'])->name('youtube.auth');
    Route::get('/youtube/auth/callback', [App\Http\Controllers\YouTubeAuthController::class, 'callback'])->name('youtube.auth.callback');
});

// Follow-up sequence unsubscribe. Signed rather than authenticated: someone
// stopping email they did not want should never be asked to log in first.
Route::get('/email/sequences/unsubscribe/{type}/{id}', [App\Http\Controllers\EmailPreferenceController::class, 'unsubscribeFromSequences'])
    ->name('email.sequence.unsubscribe')
    ->middleware('signed')
    ->whereIn('type', ['lead', 'user']);

// Email unsubscribe — signed URL so it works without login
Route::get('/email/unsubscribe/{user}', [App\Http\Controllers\EmailPreferenceController::class, 'unsubscribe'])
    ->name('email.unsubscribe')
    ->middleware('signed');

Route::post('/customers/{customer}/setup/verify-access', [App\Http\Controllers\SetupAccountAccessController::class, 'verify'])
    ->middleware(['auth', App\Http\Middleware\AuthorizeSetupCustomer::class, 'can:update,customer', 'throttle:5,1'])
    ->name('customers.setup.verify-access');

Route::post('/customers/{customer}/gtm/connect', [App\Http\Controllers\GTMSetupController::class, 'connect'])
    ->middleware(['auth', App\Http\Middleware\AuthorizeSetupCustomer::class, 'can:update,customer', 'throttle:5,1'])
    ->name('customers.gtm.connect');
