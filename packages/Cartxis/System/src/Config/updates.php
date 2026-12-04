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
];
