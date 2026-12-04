<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\Mpesa\Mpesa;

// Called by Safaricom, so there is no session and no CSRF token.
Route::post('/extensions/gateways/mpesa/webhook', [Mpesa::class, 'webhook'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('extensions.gateways.mpesa.webhook');

Route::middleware(['web', 'auth'])->group(function () {
    Route::post('/extensions/gateways/mpesa/initiate/{invoice}', [Mpesa::class, 'initiate'])
        ->name('extensions.gateways.mpesa.initiate');

    Route::get('/extensions/gateways/mpesa/status/{invoice}', [Mpesa::class, 'status'])
        ->name('extensions.gateways.mpesa.status');
});
