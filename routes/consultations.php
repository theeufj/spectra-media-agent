<?php

use App\Http\Controllers\ConsultationController;
use Illuminate\Support\Facades\Route;

Route::post('/book-a-consultation', [ConsultationController::class, 'store'])
    ->middleware('throttle:5,1,consultation')->name('consultations.store');

Route::middleware(['auth', 'verified', 'admin'])->prefix('admin/agents/consultations')
    ->name('admin.agents.consultations.')->group(function () {
        Route::get('/', [ConsultationController::class, 'index'])->name('index');
        Route::post('/{id}/contacted', [ConsultationController::class, 'contacted'])
            ->whereNumber('id')->middleware('throttle:30,1,consultation-contacted')->name('contacted');
    });
