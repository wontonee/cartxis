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
    |--------------------------------------------------------------------------
    | Core-owned paths
    |--------------------------------------------------------------------------
    |
    | A core update replaces exactly these paths from the release zip; files
    | the release no longer ships are removed from them. Every other path
    | (.env, storage/, extension/, templates/, public/extension/,
    | public/templates/, public/storage, bootstrap/cache/, non-core
    | packages/Cartxis/*) is never touched. "packages/Cartxis/*" expands to
    | each entry of `core_packages`. `core_path_keep` lists fnmatch patterns
    | inside core paths that belong to the site and are carried over.
    |
    */
    'core_paths' => [
        'app',
        'bootstrap/app.php',
        'bootstrap/providers.php',
        'config',
        'database',
        'lang',
        'packages/Cartxis/*',
        'public/build',
        'public/index.php',
        'resources',
        'routes',
        'vendor',
        'artisan',
        'composer.json',
        'composer.lock',
        'package.json',
        'package-lock.json',
    ],

    'core_path_keep' => [
        'database/*.sqlite',
        'database/*.sqlite-journal',
        'database/*.sqlite-wal',
        'database/*.sqlite-shm',
    ],

    'bundled_theme_path' => 'templates/storefront/general/cartxis-default',

    /*
    | PHP binary for the fresh processes that run migrate / optimize:clear /
    | cartxis:health after files are replaced (defaults to the running PHP).
    */
    'php_binary' => env('CARTXIS_PHP_BIN'),

    'process_timeout' => (int) env('CARTXIS_UPDATE_PROCESS_TIMEOUT', 600),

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
