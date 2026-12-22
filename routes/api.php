<?php

use Illuminate\Support\Facades\Route;

Route::post('/agent-sources/{uuid}/days', \App\Http\Controllers\Api\AgentSourceDayController::class)
    ->whereUuid('uuid')->middleware('throttle:120,1,agent-sources')->name('agent-sources.days.store');

// Stripe webhook endpoint — signature-verified (STRIPE_WEBHOOK_SECRET). Cashier's
// verification lives entirely in this middleware; our custom route must attach it
// or the endpoint accepts forged events.
Route::post('/stripe/webhook', [\App\Http\Controllers\StripeWebhookController::class, 'handleWebhook'])
    ->middleware(\Laravel\Cashier\Http\Middleware\VerifyWebhookSignature::class)
    ->name('stripe.webhook');

// Resend inbound email webhook (no auth middleware, HMAC-verified internally)
Route::post('/resend/inbound', [\App\Http\Controllers\ResendInboundWebhookController::class, 'handle'])
    ->name('resend.inbound');

// Browser-only website telemetry. The public site ID is restricted by the
// registered website's Origin; no secret is ever sent to browser JavaScript.
Route::middleware('throttle:600,1')->group(function () {
    Route::post('/tracking/touchpoint', [\App\Http\Controllers\TrackingController::class, 'touchpoint'])
        ->name('tracking.touchpoint');
    Route::post('/tracking/conversion', [\App\Http\Controllers\TrackingController::class, 'conversion'])
        ->name('tracking.conversion');
});

Route::post('/outcomes/{strategy}', [\App\Http\Controllers\CampaignOutcomeController::class, 'record'])
    ->whereUuid('strategy')->middleware('throttle:120,1')->name('outcomes.record');

// Preview generation has its own quota so funnel events cannot exhaust it.
Route::middleware(['web', 'throttle:3,1,ad-preview:'])->group(function () {
    Route::post('/demo/generate-full', [\App\Http\Controllers\Api\DemoController::class, 'generateFull'])
        ->name('demo.generate-full');
});

Route::post('/demo/follow-up', [\App\Http\Controllers\Api\DemoController::class, 'followUp'])
    ->middleware(['web', 'throttle:3,1,ad-preview-follow-up:'])
    ->name('demo.follow-up');
