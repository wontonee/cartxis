<?php

use Cartxis\Cashfree\Http\Controllers\CashfreeController;
use Illuminate\Support\Facades\Route;

// Webhook route (public, no CSRF/session; authenticated by HMAC signature)
Route::post('webhooks/cashfree', [CashfreeController::class, 'webhook'])
    ->name('cashfree.webhook');

// Note: Cashfree configuration is handled by PaymentMethodsController
// at admin/settings/payment-methods/{type}/configure
