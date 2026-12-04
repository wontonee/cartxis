<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Cartxis\Core\Services\RemoteUpdateClient;
use Cartxis\System\Services\UpdateService;
use Illuminate\Support\Facades\Http;

test('current version is read from composer.json', function () {
    $version = app(UpdateService::class)->currentVersion();

    expect($version)->toMatch('/^\d+\.\d+\.\d+/');
});

test('shouldPreserve protects env storage and extension paths', function () {
    $service = app(UpdateService::class);

    expect($service->shouldPreserve('.env'))->toBeTrue()
        ->and($service->shouldPreserve('storage/logs/laravel.log'))->toBeTrue()
        ->and($service->shouldPreserve('extension/cartxis-multivendor/extension.json'))->toBeTrue()
        ->and($service->shouldPreserve('packages/Cartxis/Core/src/Services/LocaleService.php'))->toBeFalse()
        ->and($service->shouldPreserve('resources/js/app.ts'))->toBeFalse();
});

test('remote update client picks shared-hosting zip from github assets', function () {
    $client = app(RemoteUpdateClient::class);

    $asset = $client->pickSharedHostingAsset([
        'assets' => [
            ['name' => 'source.zip', 'browser_download_url' => 'https://example.test/source.zip'],
            ['name' => 'cartxis-1.0.20-shared-hosting.zip', 'browser_download_url' => 'https://example.test/sh.zip'],
        ],
    ]);

    expect($asset['name'] ?? null)->toBe('cartxis-1.0.20-shared-hosting.zip');
});

test('check uses cartxis api when available', function () {
    Http::fake([
        'cartxis.com/api/updates/latest*' => Http::response([
            'data' => [
                'version' => '9.9.9',
                'download_url' => 'https://example.test/cartxis-9.9.9-shared-hosting.zip',
                'channel' => 'stable',
                'changelog_url' => 'https://example.test/changelog',
            ],
        ], 200),
        'api.github.com/*' => Http::response(['message' => 'not used'], 500),
    ]);

    app(RemoteUpdateClient::class)->clearCache();

    $status = app(UpdateService::class)->check(bustCache: true);

    expect($status['latest']['version'] ?? null)->toBe('9.9.9')
        ->and($status['latest']['source'] ?? null)->toBe('cartxis.com')
        ->and($status['update_available'])->toBeTrue();
});

test('check falls back to github releases', function () {
    Http::fake([
        'cartxis.com/api/*' => Http::response(['error' => 'down'], 503),
        'api.github.com/repos/*/releases/latest' => Http::response([
            'tag_name' => '9.9.8',
            'html_url' => 'https://github.com/wontonee/cartxis/releases/tag/9.9.8',
            'published_at' => '2026-12-04T00:00:00Z',
            'assets' => [
                [
                    'name' => 'cartxis-9.9.8-shared-hosting.zip',
                    'browser_download_url' => 'https://github.com/wontonee/cartxis/releases/download/9.9.8/cartxis-9.9.8-shared-hosting.zip',
                ],
            ],
        ], 200),
    ]);

    app(RemoteUpdateClient::class)->clearCache();

    $status = app(UpdateService::class)->check(bustCache: true);

    expect($status['latest']['version'] ?? null)->toBe('9.9.8')
        ->and($status['latest']['source'] ?? null)->toBe('github')
        ->and($status['latest']['download_url'] ?? null)->toContain('shared-hosting.zip');
});

test('dry-run apply does not download when blocked without download url', function () {
    Http::fake([
        'cartxis.com/api/updates/latest*' => Http::response([
            'data' => [
                'version' => '9.9.7',
                'download_url' => null,
            ],
        ], 200),
    ]);

    app(RemoteUpdateClient::class)->clearCache();

    $result = app(UpdateService::class)->apply(dryRun: true);

    expect($result['success'])->toBeFalse()
        ->and($result['dry_run'])->toBeTrue()
        ->and($result['message'])->toContain('downloadable');
});

test('dry-run apply succeeds when update is available', function () {
    Http::fake([
        'cartxis.com/api/updates/latest*' => Http::response([
            'data' => [
                'version' => '9.9.6',
                'download_url' => 'https://example.test/cartxis-9.9.6-shared-hosting.zip',
                'source' => 'cartxis.com',
            ],
        ], 200),
    ]);

    app(RemoteUpdateClient::class)->clearCache();

    $result = app(UpdateService::class)->apply(dryRun: true);

    expect($result['success'])->toBeTrue()
        ->and($result['dry_run'])->toBeTrue()
        ->and($result['version'])->toBe('9.9.6')
        ->and($result['message'])->toContain('Dry-run');
});

test('admin updates page renders for authenticated admin', function () {
    Http::fake([
        'cartxis.com/api/*' => Http::response(['data' => ['version' => '1.0.0', 'download_url' => null]], 200),
        'api.github.com/*' => Http::response(['tag_name' => '1.0.0', 'assets' => []], 200),
    ]);

    $admin = \App\Models\User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'admin')
        ->get('/admin/system/updates')
        ->assertOk();
});
