<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Cartxis\Core\Services\RemoteUpdateClient;
use Cartxis\System\Services\UpdateCompatibilityChecker;
use Cartxis\System\Services\UpdateService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

function makeCoreInstallFixture(): string
{
    $dir = sys_get_temp_dir().'/cartxis-update-fixture-'.uniqid();
    $packages = config('cartxis.updates.core_packages');

    $psr4 = [
        'App\\' => 'app/',
        'Database\\Factories\\' => 'database/factories/',
        'Database\\Seeders\\' => 'database/seeders/',
    ];

    foreach ($packages as $package) {
        $psr4['Cartxis\\'.$package.'\\'] = 'packages/Cartxis/'.$package.'/src/';
        File::ensureDirectoryExists($dir.'/packages/Cartxis/'.$package.'/src');
    }

    File::put($dir.'/composer.json', json_encode(['autoload' => ['psr-4' => $psr4]], JSON_PRETTY_PRINT));

    File::ensureDirectoryExists($dir.'/bootstrap');
    File::put($dir.'/bootstrap/providers.php', '<?php return '.var_export(config('cartxis.updates.core_providers'), true).';');

    $defaultPages = $dir.'/templates/storefront/general/cartxis-default/resources/views/pages';
    File::ensureDirectoryExists($defaultPages);
    File::put($defaultPages.'/Home.vue', '<template><div /></template>');

    return $dir;
}

function useUpdateFixture(string $dir): void
{
    app()->instance(UpdateCompatibilityChecker::class, new UpdateCompatibilityChecker($dir));
    app()->forgetInstance(UpdateService::class);
}

function fakeAvailableUpdate(string $version = '9.9.5'): void
{
    Http::fake([
        'cartxis.com/api/updates/latest*' => Http::response([
            'data' => [
                'version' => $version,
                'download_url' => 'https://example.test/cartxis-'.$version.'-shared-hosting.zip',
                'source' => 'cartxis.com',
            ],
        ], 200),
    ]);

    app(RemoteUpdateClient::class)->clearCache();
}

beforeEach(function () {
    $this->fixture = makeCoreInstallFixture();
    useUpdateFixture($this->fixture);
});

afterEach(function () {
    File::deleteDirectory($this->fixture);
});

test('current version is read from composer.json', function () {
    $version = app(UpdateService::class)->currentVersion();

    expect($version)->toMatch('/^\d+\.\d+\.\d+/');
});

test('shouldPreserve treats everything outside the core paths as site-owned', function () {
    $service = app(UpdateService::class);

    expect($service->shouldPreserve('.env'))->toBeTrue()
        ->and($service->shouldPreserve('storage/logs/laravel.log'))->toBeTrue()
        ->and($service->shouldPreserve('extension/cartxis-multivendor/extension.json'))->toBeTrue()
        ->and($service->shouldPreserve('packages/Cartxis/Core/src/Services/LocaleService.php'))->toBeFalse()
        ->and($service->shouldPreserve('templates/storefront/general/itgeniee/theme.json'))->toBeTrue()
        ->and($service->shouldPreserve('public/extension/cartxis-demo/build/manifest.json'))->toBeTrue()
        ->and($service->shouldPreserve('packages/Cartxis/Enquiry/src/Foo.php'))->toBeTrue()
        ->and($service->shouldPreserve('bootstrap/cache/config.php'))->toBeTrue()
        ->and($service->shouldPreserve('vendor/autoload.php'))->toBeFalse()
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

test('plain core install is not blocked by compatibility checks', function () {
    fakeAvailableUpdate();

    $status = app(UpdateService::class)->check(bustCache: true);

    expect($status['update_available'])->toBeTrue()
        ->and($status['blocked_reason'])->toBeNull()
        ->and($status['compatibility']['safe'])->toBeTrue()
        ->and($status['compatibility']['issues'])->toBe([]);
});

test('repository core files match the configured core reference lists', function () {
    $checker = new UpdateCompatibilityChecker(base_path());

    expect($checker->autoloadIssue())->toBeNull()
        ->and($checker->providersIssue())->toBeNull();
});

function makeFixtureExtension(string $fixture, string $code, bool $withVue = true, bool $withBuild = false): string
{
    $dir = $fixture.'/extension/'.$code;
    File::ensureDirectoryExists($dir);
    File::put($dir.'/extension.json', json_encode(['code' => $code, 'name' => ucfirst($code), 'version' => '1.0.0']));

    if ($withVue) {
        File::ensureDirectoryExists($dir.'/src/Resources/js/pages');
        File::put($dir.'/src/Resources/js/pages/Index.vue', '<template><div /></template>');
    }

    if ($withBuild) {
        File::ensureDirectoryExists($dir.'/build');
        File::put($dir.'/build/manifest.json', '{}');
    }

    Extension::create(['code' => $code, 'name' => ucfirst($code), 'version' => '1.0.0', 'active' => true, 'installed' => true]);

    return $dir;
}

function makeFixtureTheme(string $fixture, string $slug, bool $withBuild = false, bool $active = true): string
{
    $dir = $fixture.'/templates/storefront/general/'.$slug;
    File::ensureDirectoryExists($dir.'/resources/views/pages');
    File::put($dir.'/resources/views/pages/Home.vue', '<template><div /></template>');

    if ($withBuild) {
        File::ensureDirectoryExists($dir.'/build');
        File::put($dir.'/build/manifest.json', '{}');
    }

    if ($active) {
        Theme::query()->update(['is_active' => false]);
    }

    Theme::create(['name' => ucfirst($slug), 'slug' => $slug, 'version' => '1.0.0', 'category' => 'general', 'is_active' => $active]);

    return $dir;
}

test('check blocks when an active extension has vue pages but no own build', function () {
    fakeAvailableUpdate();
    makeFixtureExtension($this->fixture, 'cartxis-demo');

    $status = app(UpdateService::class)->check(bustCache: true);
    $issue = collect($status['compatibility']['issues'])->firstWhere('code', 'extension_without_build');

    expect($status['blocked_reason'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and($issue['items'] ?? [])->toBe(['cartxis-demo'])
        ->and($issue['fix'] ?? '')->toContain('build/');
});

test('an active extension that ships its own build does not block the update', function () {
    fakeAvailableUpdate();
    makeFixtureExtension($this->fixture, 'cartxis-demo', withBuild: true);

    $status = app(UpdateService::class)->check(bustCache: true);

    expect($status['blocked_reason'])->toBeNull()
        ->and($status['compatibility']['safe'])->toBeTrue();
});

test('an active extension without vue pages does not block the update', function () {
    fakeAvailableUpdate();
    makeFixtureExtension($this->fixture, 'cartxis-api-only', withVue: false);

    expect(app(UpdateService::class)->check(bustCache: true)['blocked_reason'])->toBeNull();
});

test('check blocks when the active custom theme has vue pages but no own build', function () {
    fakeAvailableUpdate();
    makeFixtureTheme($this->fixture, 'itgeniee');

    $status = app(UpdateService::class)->check(bustCache: true);
    $issue = collect($status['compatibility']['issues'])->firstWhere('code', 'theme_without_build');

    expect($status['blocked_reason'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and($issue['items'] ?? [])->toBe(['itgeniee']);
});

test('an active custom theme with its own build does not block the update', function () {
    fakeAvailableUpdate();
    makeFixtureTheme($this->fixture, 'itgeniee', withBuild: true);

    expect(app(UpdateService::class)->check(bustCache: true)['compatibility']['safe'])->toBeTrue();
});

test('an inactive custom theme does not block the update', function () {
    fakeAvailableUpdate();
    makeFixtureTheme($this->fixture, 'itgeniee', active: false);

    expect(app(UpdateService::class)->check(bustCache: true)['compatibility']['safe'])->toBeTrue();
});

test('active extensions bundled inside core packages do not block the update', function () {
    fakeAvailableUpdate();

    File::put($this->fixture.'/packages/Cartxis/Stripe/extension.json', json_encode([
        'code' => 'cartxis-stripe',
        'name' => 'Stripe',
        'version' => '1.0.0',
    ]));

    Extension::create([
        'code' => 'cartxis-stripe',
        'name' => 'Stripe',
        'version' => '1.0.0',
        'active' => true,
        'installed' => true,
    ]);

    $status = app(UpdateService::class)->check(bustCache: true);

    expect($status['blocked_reason'])->toBeNull()
        ->and($status['compatibility']['safe'])->toBeTrue();
});

test('check blocks when composer.json has extra psr-4 entries', function () {
    fakeAvailableUpdate();

    $composer = json_decode(File::get($this->fixture.'/composer.json'), true);
    $composer['autoload']['psr-4']['Theme\\Itgeniee\\'] = 'templates/storefront/general/itgeniee/src/';
    $composer['autoload']['psr-4']['Cartxis\\Enquiry\\'] = 'packages/Cartxis/Enquiry/src/';
    File::put($this->fixture.'/composer.json', json_encode($composer));

    $status = app(UpdateService::class)->check(bustCache: true);
    $issue = collect($status['compatibility']['issues'])->firstWhere('code', 'custom_autoload');

    expect($status['blocked_reason'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and($issue['items'] ?? [])->toBe([
            'Theme\\Itgeniee\\ => templates/storefront/general/itgeniee/src/',
            'Cartxis\\Enquiry\\ => packages/Cartxis/Enquiry/src/',
        ]);
});

test('check blocks when a core namespace points outside core packages', function () {
    fakeAvailableUpdate();

    $composer = json_decode(File::get($this->fixture.'/composer.json'), true);
    $composer['autoload']['psr-4']['Cartxis\\Shop\\Custom\\'] = 'templates/storefront/general/itgeniee/src/';
    File::put($this->fixture.'/composer.json', json_encode($composer));

    $issues = app(UpdateCompatibilityChecker::class)->issues();

    expect(array_column($issues, 'code'))->toContain('custom_autoload');
});

test('check blocks when bootstrap/providers.php has extra providers', function () {
    fakeAvailableUpdate();

    $providers = config('cartxis.updates.core_providers');
    $providers[] = 'Cartxis\\Enquiry\\Providers\\EnquiryServiceProvider';
    File::put($this->fixture.'/bootstrap/providers.php', '<?php return '.var_export($providers, true).';');

    $status = app(UpdateService::class)->check(bustCache: true);
    $issue = collect($status['compatibility']['issues'])->firstWhere('code', 'custom_providers');

    expect($status['blocked_reason'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and($issue['items'] ?? [])->toBe(['Cartxis\\Enquiry\\Providers\\EnquiryServiceProvider']);
});

test('check blocks when a custom package exists under packages/Cartxis', function () {
    fakeAvailableUpdate();

    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Enquiry/src');

    $status = app(UpdateService::class)->check(bustCache: true);
    $issue = collect($status['compatibility']['issues'])->firstWhere('code', 'custom_packages');

    expect($status['blocked_reason'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and($issue['items'] ?? [])->toBe(['packages/Cartxis/Enquiry']);
});

test('apply refuses when compatibility checks block the update', function () {
    fakeAvailableUpdate();
    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Enquiry/src');

    $result = app(UpdateService::class)->apply();

    expect($result['success'])->toBeFalse()
        ->and($result['dry_run'])->toBeFalse()
        ->and($result['message'])->toBe(UpdateService::COMPATIBILITY_BLOCKED_MESSAGE)
        ->and(app()->isDownForMaintenance())->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'shared-hosting.zip'));
});

test('admin apply endpoint cannot bypass compatibility checks', function () {
    fakeAvailableUpdate();
    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Enquiry/src');

    $admin = User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'admin')
        ->post('/admin/system/updates/apply', ['confirm' => true, 'force_unsafe' => true])
        ->assertRedirect()
        ->assertSessionHas('error', UpdateService::COMPATIBILITY_BLOCKED_MESSAGE);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'shared-hosting.zip'));
});

test('cli check prints compatibility reasons', function () {
    fakeAvailableUpdate();
    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Enquiry/src');

    $this->artisan('cartxis:update', ['--check' => true])
        ->expectsOutputToContain('Core update is blocked')
        ->expectsOutputToContain('packages/Cartxis/Enquiry')
        ->expectsOutputToContain('Move each package into extension/')
        ->assertSuccessful();
});

test('cli force-unsafe requires the typed confirmation', function () {
    fakeAvailableUpdate();
    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Enquiry/src');

    $this->artisan('cartxis:update', ['--dry-run' => true, '--force-unsafe' => true])
        ->expectsQuestion('Type "overwrite my customizations" to continue', 'yes')
        ->expectsOutput('Cancelled.')
        ->assertFailed();

    $this->artisan('cartxis:update', ['--dry-run' => true, '--force-unsafe' => true])
        ->expectsQuestion('Type "overwrite my customizations" to continue', 'overwrite my customizations')
        ->expectsOutputToContain('Dry-run passed')
        ->assertSuccessful();
});

test('admin updates page renders for authenticated admin', function () {
    Http::fake([
        'cartxis.com/api/*' => Http::response(['data' => ['version' => '1.0.0', 'download_url' => null]], 200),
        'api.github.com/*' => Http::response(['tag_name' => '1.0.0', 'assets' => []], 200),
    ]);

    $admin = User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'admin')
        ->get('/admin/system/updates')
        ->assertOk();
});
