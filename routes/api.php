<?php

use Illuminate\Support\Facades\Route;

Route::post('/agent-sources/{uuid}/days', \App\Http\Controllers\Api\AgentSourceDayController::class)
    ->whereUuid('uuid')->middleware('throttle:120,1,agent-sources')->name('agent-sources.days.store');

Route::post('/agent-sources/{uuid}/booking-days/{website}', [\App\Http\Controllers\Api\AgentSourceDayController::class, 'bookings'])
    ->whereUuid('uuid')->whereUuid('website')->middleware('throttle:120,1,agent-sources')->name('agent-sources.booking-days.store');

if (config('agent_work.legacy')) {
    require __DIR__.'/legacy/api.php';
}
