<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Extension Directory
    |--------------------------------------------------------------------------
    |
    | This value determines the directory where extensions are stored.
    |
    */
    'extensions_path' => base_path('extension'),

    /*
    |--------------------------------------------------------------------------
    | Published Extension Builds
    |--------------------------------------------------------------------------
    |
    | extension/{code}/build is copied to {this}/{code}/build and served from
    | /extension/{code}/build/.
    |
    */
    'extensions_public_path' => public_path('extension'),

    /*
    |--------------------------------------------------------------------------
    | Bundled Extensions Directory
    |--------------------------------------------------------------------------
    |
    | This value determines the directory where bundled (first-party) extensions
    | are stored. These are discoverable via extension.json manifests.
    |
    */
    'bundled_extensions_path' => base_path('packages/Cartxis'),

    /*
    |--------------------------------------------------------------------------
    | Cache Configuration
    |--------------------------------------------------------------------------
    |
    | Configure caching behavior for settings and other core features.
    |
    */
    'cache' => [
        'enabled' => true,
        'duration' => 3600, // 1 hour in seconds
        'prefix' => 'cartxis:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Menu Locations
    |--------------------------------------------------------------------------
    |
    | Define the available menu locations in your application.
    |
    */
    'menu_locations' => [
        'admin' => 'Admin Panel Menu',
        'storefront' => 'Storefront Menu',
        'customer_account' => 'Customer Account Menu',
    ],

    /*
    |--------------------------------------------------------------------------
    | Icon Libraries
    |--------------------------------------------------------------------------
    |
    | Configure which icon libraries are available for use.
    |
    */
    'icon_libraries' => [
        'heroicons' => 'Heroicons',
        'fontawesome' => 'Font Awesome',
        'custom' => 'Custom Icons',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Groups
    |--------------------------------------------------------------------------
    |
    | Define permission groups for better organization.
    |
    */
    'permission_groups' => [
        'dashboard' => 'Dashboard',
        'catalog' => 'Catalog Management',
        'sales' => 'Sales Management',
        'customers' => 'Customer Management',
        'marketing' => 'Marketing',
        'cms' => 'Content Management',
        'extensions' => 'Extensions',
        'settings' => 'Settings',
        'reports' => 'Reports',
    ],
];
