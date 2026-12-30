<?php

use App\Http\Controllers\Admin\AgentOperationsController;
use App\Http\Controllers\Admin\AgentSourceController;
use App\Http\Controllers\Admin\LearnEditorController;
use App\Http\Controllers\AgentConnectionController;
use App\Http\Controllers\AgentFollowUpController;
use App\Http\Controllers\AgentHubSpotController;
use App\Http\Controllers\AgentInvestigationController;
use App\Http\Controllers\AgentInvitationController;
use App\Http\Controllers\AgentKnowledgeController;
use App\Http\Controllers\AgentMcpOAuthController;
use App\Http\Controllers\AgentMonitoringController;
use App\Http\Controllers\AgentOnboardingController;
use App\Http\Controllers\AgentPortalController;
use App\Http\Controllers\AgentSuggestionsController;
use App\Http\Controllers\AgentToolAccessController;
use App\Http\Controllers\AgentToolsController;
use App\Http\Controllers\CommercialController;
use App\Http\Controllers\CreativeReviewController;
use App\Http\Controllers\CreativeStudioController;
use App\Http\Controllers\KnowledgeCloudController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\LearnController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\MarketingExecutionController;
use App\Http\Controllers\MarketingPlanController;
use App\Http\Controllers\PublishingAccessController;
use App\Http\Middleware\RequireAgentMcp;
use App\Models\LearnArticle;
use App\Services\Commercial\Website;
use Illuminate\Support\Facades\Route;

require __DIR__.'/auth.php';

Route::get('/agent-post-image.jpg', [\App\Http\Controllers\AgentPostImageController::class, '__invoke'])
    ->withoutMiddleware('web')->middleware('throttle:60,1,agent-post-image')->name('agents.post-image');

Route::get('/terms-of-service', [LegalController::class, 'terms'])->name('terms');
Route::get('/privacy-policy', [LegalController::class, 'privacy'])->name('privacy');

if (config('agent_work.legacy')) {
    Route::get('/', [LandingController::class, 'index'])->name('landing');
    require __DIR__.'/legacy/web.php';
} else {
    Route::get('/', [AgentPortalController::class, 'home'])->name('landing');
    Route::controller(CommercialController::class)->name('commercial.')->group(function () {
        Route::get('/services', 'services')->name('services');
        Route::get('/services/{slug}', 'service')->whereIn('slug', array_keys(Website::SERVICES))->name('service');
        Route::get('/meet-our-agents', 'agents')->name('agents');
        Route::get('/book-a-consultation', 'consultation')->name('consultation');
    });
    require __DIR__.'/consultations.php';
    Route::get('/robots.txt', [LearnController::class, 'robots'])->name('robots');
    Route::get('/sitemap.xml', [LearnController::class, 'sitemap'])->name('sitemap');
    Route::get('/learn/{section?}', [LearnController::class, 'index'])
        ->whereIn('section', array_keys(LearnArticle::SECTIONS))->name('learn.index');
    Route::get('/learn/{section}/{slug}', [LearnController::class, 'show'])
        ->whereIn('section', array_keys(LearnArticle::SECTIONS))->where('slug', '[a-z0-9-]+')->name('learn.show');

    Route::middleware(['auth', 'verified', 'admin'])->prefix('admin/agents/learn')->name('admin.learn.')->group(function () {
        Route::get('/', [LearnEditorController::class, 'index'])->name('index');
        Route::get('/{article}', [LearnEditorController::class, 'index'])->whereNumber('article')->name('edit');
        Route::post('/', [LearnEditorController::class, 'store'])->middleware('throttle:10,1,learn-create')->name('store');
        Route::post('/{article}', [LearnEditorController::class, 'update'])->whereNumber('article')->middleware('throttle:30,1,learn-edit')->name('update');
    });
    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/dashboard', [AgentPortalController::class, 'dashboard'])->name('dashboard');
        Route::post('/customers/switch/{customer}', [AgentPortalController::class, 'switchBusiness'])
            ->whereUuid('customer')->name('customers.switch');
        Route::middleware('admin')->group(function () {
            Route::get('/admin', [AgentPortalController::class, 'admin']);
            Route::get('/admin/dashboard', [AgentPortalController::class, 'admin'])->name('admin.dashboard');
        });
    });
}

Route::middleware('throttle:15,1')->group(function () {
    Route::get('/agent-invitations/{token}', [AgentInvitationController::class, 'show'])->name('agents.invitation');
    Route::post('/agent-invitations/{token}', [AgentInvitationController::class, 'accept'])->name('agents.accept');
});
Route::middleware(['auth', 'verified', \App\Http\Middleware\EnsureAgentBusiness::class])->group(function () {
    Route::middleware([RequireAgentMcp::class, 'throttle:30,1,mcp-owner'])->group(function () {
        Route::get('/mcp/authorize', [AgentMcpOAuthController::class, 'consent'])->name('agents.mcp.authorize');
        Route::post('/mcp/authorize', [AgentMcpOAuthController::class, 'decide'])->name('agents.mcp.decide');
        Route::get('/businesses/{customer}/agents/investigations/{investigation}/review', [AgentFollowUpController::class, 'show'])
            ->whereUuid('investigation')->name('agents.follow-ups.show');
        Route::post('/businesses/{customer}/agents/investigations/{investigation}/review', [AgentFollowUpController::class, 'approve'])
            ->whereUuid('investigation')->name('agents.follow-ups.approve');
        Route::get('/businesses/{customer}/agents/connections', [AgentConnectionController::class, 'index'])->name('agents.connections.index');
        Route::post('/businesses/{customer}/agents/connections/tokens', [AgentConnectionController::class, 'storeToken'])
            ->middleware('throttle:5,1,mcp-tokens')->name('agents.connections.tokens.store');
        Route::get('/businesses/{customer}/agents/connections/{connection}/test', [AgentConnectionController::class, 'test'])
            ->whereUuid('connection')->name('agents.connections.test');
        Route::delete('/businesses/{customer}/agents/connections/{connection}', [AgentConnectionController::class, 'destroy'])
            ->whereUuid('connection')->name('agents.connections.destroy');
    });
    Route::get('/auth/hubspot/callback', [AgentHubSpotController::class, 'callback'])->middleware('throttle:15,1,agent-hubspot')->name('agents.hubspot.callback');
    Route::get('/auth/agents/ads/{tool}/callback', [AgentToolAccessController::class, 'callback'])
        ->whereIn('tool', ['google_ads', 'microsoft_ads'])->middleware('throttle:15,1,agent-ads')->name('agents.ads.callback');
    Route::get('/auth/knowledge/{provider}/callback', [KnowledgeCloudController::class, 'callback'])
        ->whereIn('provider', ['notion', 'onedrive'])->middleware('throttle:15,1,knowledge-auth')->name('agents.knowledge.cloud.callback');
    Route::prefix('/businesses/{customer}/agents/knowledge/cloud')->name('agents.knowledge.cloud.')
        ->middleware('throttle:40,1,knowledge-cloud')->group(function () {
            Route::post('/{provider}/connect', [KnowledgeCloudController::class, 'connect'])->whereIn('provider', ['google', 'notion', 'onedrive'])->name('connect');
            Route::post('/{connection}/browse', [KnowledgeCloudController::class, 'browse'])->whereUuid('connection')->name('browse');
            Route::post('/{connection}/import', [AgentKnowledgeController::class, 'import'])->whereUuid('connection')->middleware('throttle:12,1,knowledge-import')->name('import');
            Route::post('/{source}/refresh', [KnowledgeCloudController::class, 'refresh'])->whereUuid('source')->middleware('throttle:12,1,knowledge-refresh')->name('refresh');
            Route::delete('/{connection}', [KnowledgeCloudController::class, 'disconnect'])->whereUuid('connection')->name('disconnect');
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
    Route::prefix('/businesses/{customer}/agents/creative-reviews')->name('agents.creative-reviews.')
        ->controller(CreativeReviewController::class)->whereUuid('review')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{review}/preview', 'preview')->name('preview');
            Route::post('/', 'store')->middleware('throttle:30,1,creative-review-share')->name('store');
            Route::post('/{review}/feedback', 'feedback')->middleware('throttle:30,1,creative-review-feedback')->name('feedback');
            Route::post('/{review}/revision', 'revision')->middleware('throttle:10,1,studio-generate')->name('revision');
            Route::delete('/{review}', 'destroy')->name('destroy');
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
        Route::post('/baseline', [\App\Http\Controllers\AgentPilotController::class, 'accept'])->name('baseline.accept');
        Route::post('/import/competitors', [AgentSuggestionsController::class, 'competitors'])->middleware('throttle:4,1,agent-search')->name('import.competitors');
        Route::post('/import/brief', [AgentSuggestionsController::class, 'brief'])->middleware('throttle:6,1,agent-brief')->name('import.brief');
        Route::post('/hubspot/start', [AgentHubSpotController::class, 'start'])->name('hubspot.start');
        Route::post('/hubspot/compare', [AgentHubSpotController::class, 'compare'])->middleware('throttle:6,1,agent-hubspot-compare')->name('hubspot.compare');
        Route::post('/business-feeds', [AgentToolsController::class, 'feeds'])->name('feeds.save');
        Route::post('/business-feeds/sample', [\App\Http\Controllers\AgentFeedCheckController::class, 'sample'])->name('feeds.sample');
        Route::post('/business-feeds/compare', [\App\Http\Controllers\AgentFeedCheckController::class, 'compare'])->name('feeds.compare');
        Route::post('/tools/{tool}/refresh', [AgentToolsController::class, 'refresh'])->middleware('throttle:6,1,agent-refresh')->name('tools.refresh');
        Route::post('/tools/{tool}/authorize', [AgentToolsController::class, 'authorizeConnection'])->name('tools.authorize');
        Route::post('/google/group/start', [AgentToolAccessController::class, 'startGroup'])->name('google.group.start');
        Route::post('/google/group/select', [AgentToolAccessController::class, 'selectGroup'])->name('google.group.select');
        Route::post('/google/group/cancel', [AgentToolAccessController::class, 'cancelGroup'])->name('google.group.cancel');
        Route::post('/google/{tool}/start', [AgentToolAccessController::class, 'start'])->whereIn('tool', ['ga4', 'gtm', 'search_console'])->name('google.start');
        Route::post('/google/{tool}/select', [AgentToolAccessController::class, 'select'])->whereIn('tool', ['ga4', 'gtm', 'search_console'])->name('google.select');
        Route::post('/ads/{tool}/start', [AgentToolAccessController::class, 'start'])->whereIn('tool', ['google_ads', 'microsoft_ads'])->name('ads.start');
        Route::post('/ads/{tool}/select', [AgentToolAccessController::class, 'select'])->whereIn('tool', ['google_ads', 'microsoft_ads'])->name('ads.select');
        Route::post('/setup', [AgentToolsController::class, 'setup'])->name('setup');
        Route::post('/{hire}/website', [AgentToolsController::class, 'website'])->name('website');
        Route::post('/tools/{tool}', [AgentToolsController::class, 'share'])->name('tools.share');
        Route::delete('/tools/{tool}', [AgentToolsController::class, 'disconnect'])->name('tools.disconnect');
    });
    Route::controller(PublishingAccessController::class)->name('agents.publishing.')->middleware('throttle:20,1,publishing-access')->group(function () {
        Route::get('/auth/publishing/{provider}/callback', 'callback')->whereIn('provider', ['google', 'meta'])->name('callback');
        Route::prefix('/businesses/{customer}/agents/content/access')->group(function () {
            Route::post('/{provider}/connect', 'connect')->whereIn('provider', ['google', 'meta'])->name('connect');
            Route::post('/select', 'select')->name('select');
            Route::post('/cancel', 'cancel')->name('cancel');
            Route::post('/disconnect', 'disconnect')->name('disconnect');
        });
    });
    Route::prefix('/businesses/{customer}/agents/content')->name('agents.content.')->middleware('throttle:65,1,agent-content')
        ->controller(\App\Http\Controllers\ContentStudioController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('/{post}', 'update')->whereUuid('post')->name('update');
            Route::delete('/{post}', 'destroy')->whereUuid('post')->name('destroy');
            Route::post('/prepare-week', 'prepareWeek')->name('prepare-week');
            Route::post('/{post}/performance', 'performance')->whereUuid('post')->middleware('throttle:12,1,content-performance')->name('performance');
            Route::post('/{post}/preview', 'preview')->whereUuid('post')->middleware('throttle:12,1,content-preview')->name('preview');
            Route::get('/{post}/review-image/{executionUuid}', 'reviewImage')->whereUuid(['post', 'executionUuid'])->name('review-image');
            Route::post('/{post}/decision', 'decide')->whereUuid('post')->name('decide');
        });
    Route::prefix('/businesses/{customer}/agents/execution')->name('agents.execution.')->middleware('throttle:35,1,marketing-execution')->group(function () {
        Route::get('/', [MarketingExecutionController::class, 'index'])->name('index');
        Route::get('/hubspot/deals', [\App\Http\Controllers\HubSpotDealsController::class, 'index'])->middleware('throttle:12,1,hubspot-deals')->name('hubspot.deals');
        Route::get('/wordpress/{execution}/experiment', [\App\Http\Controllers\WordPressExperimentController::class, '__invoke'])->whereUuid('execution')->middleware('throttle:12,1,wordpress-experiment')->name('wordpress.experiment');
        Route::get('/google-ads/performance/{execution?}', [MarketingExecutionController::class, 'performance'])->whereUuid('execution')->middleware('throttle:12,1,paid-performance')->name('google.performance');
        Route::get('/mailchimp/drafts', [MarketingExecutionController::class, 'drafts'])->middleware('throttle:12,1,mailchimp-reads')->name('mailchimp.drafts');
        Route::get('/mailchimp/{execution}/results', [MarketingExecutionController::class, 'results'])->whereUuid('execution')->middleware('throttle:12,1,mailchimp-reads')->name('mailchimp.results');
        Route::post('/', [MarketingExecutionController::class, 'preview'])->middleware('throttle:6,1,marketing-previews')->name('preview');
        Route::post('/{execution}', [MarketingExecutionController::class, 'decide'])->whereUuid('execution')->name('decide');
    });
    Route::prefix('/businesses/{customer}/agents/weekly-review')->name('agents.weekly-review.')
        ->controller(\App\Http\Controllers\AgentWeeklyReviewController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('/', 'store')->middleware('throttle:20,1,weekly-review')->name('store');
        });
    Route::prefix('/businesses/{customer}/agents/marketing-plan')->name('agents.marketing-plan.')->middleware('throttle:40,1,marketing-plan')->group(function () {
        Route::get('/', [MarketingPlanController::class, 'show'])->name('show');
        Route::post('/', [MarketingPlanController::class, 'save'])->name('save');
        Route::post('/activate', [MarketingPlanController::class, 'activate'])->name('activate');
        Route::post('/pause', [MarketingPlanController::class, 'pause'])->name('pause');
        Route::post('/run', [MarketingPlanController::class, 'run'])->middleware('throttle:5,1,marketing-run')->name('run');
    });
    Route::post('/businesses/{customer}/agents/investigations', [AgentInvestigationController::class, 'store'])
        ->middleware('throttle:8,1,agent-investigations')->name('agents.investigations.store');
    Route::post('/businesses/{customer}/agents/investigations/{investigation}/weekly-decision', [AgentInvestigationController::class, 'decide'])
        ->whereUuid('investigation')->middleware('throttle:20,1,weekly-decision')->name('agents.investigations.decide');
    Route::delete('/businesses/{customer}/agents/investigations/{investigation}/sharing', [AgentInvestigationController::class, 'destroySharing'])
        ->whereUuid('investigation')->name('agents.investigations.sharing.destroy');
    Route::post('/businesses/{customer}/agents/reports/{item}/plan', [AgentOnboardingController::class, 'reviewPlan'])
        ->middleware('throttle:30,1,agent-plan')->name('agents.plan.decide');
    Route::get('/businesses/{customer}/agents', [AgentOnboardingController::class, 'workspace'])->name('agents.workspace');
    Route::get('/businesses/{customer}/agents/reports/{item}/pdf', [AgentOnboardingController::class, 'pdf'])->middleware('throttle:10,1')->name('agents.pdf');
    Route::post('/businesses/{customer}/agents/{hire}/monitor', [AgentMonitoringController::class, 'scope'])
        ->middleware('throttle:10,1,site-monitor')->name('agents.monitor');
    Route::post('/businesses/{customer}/agents/reports/{item}/receipt', [AgentMonitoringController::class, 'receipt'])
        ->middleware('throttle:20,1,tag-receipt')->name('agents.receipt');
    Route::post('/businesses/{customer}/agents/requests/{item}', [AgentOnboardingController::class, 'decide'])->name('agents.decide');
});
Route::middleware(['auth', 'verified', 'admin', \App\Http\Middleware\EnsureAgentBusiness::class])->prefix('admin/agents')->name('admin.agents.')->group(function () {
    Route::get('/', [AgentOperationsController::class, 'index'])->name('index');
    Route::post('/', [AgentOperationsController::class, 'store'])->name('store');
    Route::post('/invitations', [AgentOperationsController::class, 'invite'])->middleware('throttle:10,1')->name('invitations.store');
    Route::post('/{customer}/brief', [\App\Http\Controllers\AgentPilotController::class, 'record'])->middleware('throttle:30,1')->name('brief');
    Route::post('/{customer}/delivery-recovery', [\App\Http\Controllers\Admin\AgentDeliveryController::class, 'recovery'])->middleware('throttle:20,1')->name('delivery.recovery');
    Route::post('/{customer}/delivery-deadline', [\App\Http\Controllers\Admin\AgentDeliveryController::class, 'deadline'])->name('delivery.deadline');
    Route::post('/{customer}/deliveries/{delivery}', [\App\Http\Controllers\Admin\AgentDeliveryController::class, 'update'])
        ->where('delivery', '[a-f0-9]{64}')->middleware('throttle:30,1')->name('delivery.update');
    Route::post('/{customer}/pilot', [AgentOperationsController::class, 'pilot'])->middleware('throttle:30,1')->name('pilot');
    Route::get('/{customer}/weekly-review', [\App\Http\Controllers\AgentWeeklyReviewController::class, 'show'])->name('weekly-review');
    Route::post('/{customer}/weekly-review/costs', [\App\Http\Controllers\AgentWeeklyReviewController::class, 'costs'])
        ->middleware('throttle:30,1,delivery-costs')->name('weekly-review.costs');
    Route::get('/{customer}', [AgentOnboardingController::class, 'workspace'])->name('show');
    Route::post('/{customer}/invitations', [AgentInvitationController::class, 'send'])->middleware('throttle:10,1')->name('invite');
    Route::delete('/{customer}/members/{member}', [AgentInvitationController::class, 'removeMember'])->whereUuid('member')->name('members.remove');
    Route::delete('/{customer}/invitations/{id}', [AgentInvitationController::class, 'revoke'])->whereNumber('id')->name('revoke');
    Route::get('/{customer}/reports/{item}/pdf', [AgentOnboardingController::class, 'pdf'])->middleware('throttle:10,1')->name('pdf');
    Route::post('/{customer}/requests/{item}/change', [AgentOperationsController::class, 'requestChange'])->middleware('throttle:10,1')->name('change');
    Route::post('/{customer}/requests/{item}/minutes', [AgentOperationsController::class, 'minutes'])->name('minutes');
    Route::post('/{customer}/assign', [AgentOperationsController::class, 'assign'])->name('assign');
    Route::post('/{customer}/sources', [AgentSourceController::class, 'store'])->name('sources.store');
    Route::post('/{customer}/sources/meta', [AgentSourceController::class, 'meta'])->middleware('throttle:5,1,agent-meta-import')->name('sources.meta');
    Route::post('/{customer}/sources/{source}/rotate', [AgentSourceController::class, 'rotate'])->whereUuid('source')->name('sources.rotate');
    Route::delete('/{customer}/sources/{source}/schedule', [AgentSourceController::class, 'stopSchedule'])->whereUuid('source')->name('sources.schedule');
    Route::delete('/{customer}/sources/{source}', [AgentSourceController::class, 'revoke'])->whereUuid('source')->name('sources.revoke');
    Route::post('/{customer}/{hire}/run', [AgentOperationsController::class, 'run'])->middleware('throttle:20,1')->name('run');
    Route::post('/{customer}/{hire}/status', [AgentOperationsController::class, 'transition'])->name('transition');
});
