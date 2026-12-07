<?php

use Cartxis\Cashfree\Http\Controllers\CashfreeController;
use Illuminate\Support\Facades\Route;

// Cashfree storefront routes. Both URLs carry an unguessable per-order token.
Route::middleware(['web'])->group(function () {
    // Launch page that opens Cashfree Checkout (cashfree.js v3)
    Route::get('cashfree/pay/{order}/{token}', [CashfreeController::class, 'pay'])
        ->name('cashfree.pay');

    // Customer return after payment attempt (return_url)
    Route::get('cashfree/return/{order}/{token}', [CashfreeController::class, 'paymentReturn'])
        ->name('cashfree.return');
});
