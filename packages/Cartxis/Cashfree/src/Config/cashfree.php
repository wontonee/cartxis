<?php

/*
|--------------------------------------------------------------------------
| Cashfree Technical Defaults
|--------------------------------------------------------------------------
|
| Only non-secret technical defaults live here. API credentials, mode, and
| currency are stored in the database (payment_methods.configuration) and are
| managed from Admin → Settings → Payment Methods → Cashfree. Never put keys
| in .env or in this file.
|
*/

return [
    // Cashfree PG API version sent in the `x-api-version` header.
    'api_version' => '2025-01-01',

    // REST hosts per environment.
    'hosts' => [
        'test' => 'https://sandbox.cashfree.com/pg',
        'production' => 'https://api.cashfree.com/pg',
    ],

    // Cashfree.js v3 SDK (loaded by the hosted launch page).
    'sdk_url' => 'https://sdk.cashfree.com/js/v3/cashfree.js',

    // HTTP timeout (seconds) for Cashfree API calls.
    'timeout' => 30,

    // Cashfree requires a 10 digit customer phone. Used only when the order
    // carries no usable phone number.
    'fallback_phone' => '9999999999',
];
