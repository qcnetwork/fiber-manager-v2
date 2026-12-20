<?php

use App\Http\Controllers\Api\NetworkController;
use App\Http\Controllers\ProvoltWebhookController;
use App\Http\Middleware\EnsureIntegrationToken;
use Illuminate\Support\Facades\Route;

// Read-only network data for the Ticketing app, under /api/v1. FiberMap is the reference for this data.
Route::middleware([EnsureIntegrationToken::class, 'throttle:60,1'])->group(function () {
    Route::get('customers/{code}/network', [NetworkController::class, 'customer'])->name('api.customers.network');
    Route::get('odps/{code}/customers', [NetworkController::class, 'odpCustomers'])->name('api.odps.customers');
    Route::get('coverage', [NetworkController::class, 'coverage'])->name('api.coverage');
});

// ONU status changes pushed by the Provolt NMS; authenticated by its HMAC signature, not by a token.
Route::post('webhooks/provolt', ProvoltWebhookController::class)->middleware('throttle:60,1')->name('api.webhooks.provolt');
