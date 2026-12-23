<?php

use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\LegacyGoogleController;
use App\Http\Controllers\Auth\RegisteredUserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);
    Route::post('/auth/google/register', [GoogleController::class, 'redirect'])->name('register.google.redirect');
});

Route::post('/customers/{customer}/setup/google-identity', [LegacyGoogleController::class, 'setupIdentity'])
    ->middleware(['auth', \App\Http\Middleware\AuthorizeSetupCustomer::class, 'can:update,customer', 'throttle:6,1'])
    ->name('customers.setup.google-identity');
