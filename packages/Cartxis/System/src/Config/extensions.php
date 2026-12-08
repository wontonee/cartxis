<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Extension catalog
    |--------------------------------------------------------------------------
    |
    | List of installable extensions. Defaults to {cartxis.updates.url}/extensions
    | (https://cartxis.com/api/extensions). Each entry: code, name, description,
    | version, download_url, sha256, min_cartxis, commercial, homepage,
    | changelog_url. An extension can also point at its own feed with
    | `update_url` in extension.json returning {version, download_url, sha256,
    | min_cartxis, changelog_url}.
    |
    */
    'catalog_url' => env('CARTXIS_EXTENSIONS_CATALOG_URL', ''),

    'cache_minutes' => (int) env('CARTXIS_EXTENSIONS_CACHE_MINUTES', 360),

    /*
    | Previous extension folders are moved here before an update and kept so
    | an update can be undone by hand.
    */
    'backup_path' => 'app/extensions/backups',
];
