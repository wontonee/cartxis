<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Updates API base URL
    |--------------------------------------------------------------------------
    |
    | Defaults to the Theme Directory host (https://cartxis.com/api). When the
    | Cartxis updates API is unreachable, RemoteUpdateClient falls back to
    | GitHub Releases for wontonee/cartxis.
    |
    */
    'url' => env('CARTXIS_UPDATES_URL', ''),

    'api_key' => env('CARTXIS_THEME_API_KEY', ''),

    'github_repo' => env('CARTXIS_UPDATES_GITHUB_REPO', 'wontonee/cartxis'),

    /*
    | Relative paths that must never be overwritten by an update zip.
    */
    'preserve' => [
        '.env',
        'storage',
        'extension',
    ],

    /*
    |--------------------------------------------------------------------------
    | Core reference lists (one-click update compatibility)
    |--------------------------------------------------------------------------
    |
    | Core updates replace composer.json and bootstrap/providers.php, so they
    | are refused when a site has packages, PSR-4 entries or providers outside
    | these lists. Keep them in sync with each release.
    |
    */
    'core_packages' => [
        'API',
        'Admin',
        'Blog',
        'CMS',
        'Cart',
        'Cashfree',
        'Core',
        'Customer',
        'Marketing',
        'PayPal',
        'PayUMoney',
        'PhonePe',
        'Product',
        'Razorpay',
        'Reports',
        'Sales',
        'Settings',
        'Setup',
        'Shop',
        'Stripe',
        'System',
        'UIEditor',
    ],

    'core_providers' => [
        'App\Providers\AppServiceProvider',
        'App\Providers\FortifyServiceProvider',
        'Cartxis\Core\Providers\ThemeServiceProvider',
        'Cartxis\Core\Providers\CoreServiceProvider',
        'Cartxis\Core\Providers\MailConfigServiceProvider',
        'Cartxis\Admin\Providers\AdminServiceProvider',
        'Cartxis\Product\Providers\ProductServiceProvider',
        'Cartxis\Cart\Providers\CartServiceProvider',
        'Cartxis\Shop\Providers\ShopServiceProvider',
        'Cartxis\Settings\Providers\SettingsServiceProvider',
        'Cartxis\Stripe\Providers\StripeServiceProvider',
        'Cartxis\Razorpay\Providers\RazorpayServiceProvider',
        'Cartxis\PhonePe\Providers\PhonePeServiceProvider',
        'Cartxis\Cashfree\Providers\CashfreeServiceProvider',
        'Cartxis\Sales\Providers\SalesServiceProvider',
        'Cartxis\Customer\Providers\CustomerServiceProvider',
        'Cartxis\Setup\Providers\SetupServiceProvider',
        'Cartxis\Blog\Providers\BlogServiceProvider',
        'Cartxis\CMS\Providers\CMSServiceProvider',
        'Cartxis\UIEditor\Providers\UIEditorServiceProvider',
        'Cartxis\System\Providers\SystemServiceProvider',
        'Cartxis\Reports\ReportsServiceProvider',
        'Cartxis\Marketing\MarketingServiceProvider',
        'Cartxis\API\Providers\APIServiceProvider',
    ],
];
