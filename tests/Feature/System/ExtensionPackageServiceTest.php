<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\User;
use Cartxis\Core\Models\Extension;
use Cartxis\System\Services\ExtensionPackageService;
use Cartxis\System\Support\VersionConstraint;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * @param  array<string, string|array<mixed>>  $files
 */
function makeExtensionZip(array $files, string $prefix = ''): string
{
    $path = sys_get_temp_dir().'/cartxis-ext-'.uniqid().'.zip';
    $zip = new \ZipArchive;
    $zip->open($path, \ZipArchive::CREATE);

    foreach ($files as $name => $contents) {
        $zip->addFromString($prefix.$name, is_array($contents) ? json_encode($contents) : $contents);
    }

    $zip->close();

    return $path;
}

/**
 * @param  array<string, mixed>  $manifest
 */
function demoExtensionZip(string $version = '1.0.0', array $manifest = [], string $code = 'cartxis-demo'): string
{
    return makeExtensionZip([
        'extension.json' => ['code' => $code, 'name' => 'Demo', 'version' => $version] + $manifest,
        'src/Resources/js/pages/Index.vue' => '<template><div>'.$version.'</div></template>',
        'build/manifest.json' => ['src/main.ts' => ['file' => 'assets/main-'.$version.'.js']],
        'build/assets/main-'.$version.'.js' => str_repeat('// demo '.$version."\n", 20),
        'Database/Migrations/2026_01_01_000000_create_demo_table.php' => '<?php return new class extends \Illuminate\Database\Migrations\Migration {};',
        'VERSION.txt' => $version,
    ], $code.'/');
}

function ranProcess(string $needle): bool
{
    $ran = false;

    Process::assertRan(function (PendingProcess $process) use ($needle, &$ran) {
        $line = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return $ran = $ran || str_contains($line, $needle);
    });

    return $ran;
}

/**
 * @param  list<array<string, mixed>>  $items
 */
function fakeCatalog(array $items, array $extra = []): void
{
    Http::fake($extra + [
        'catalog.test/*' => Http::response(['data' => $items], 200),
    ]);
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/cartxis-ext-pkg-'.uniqid();
    File::ensureDirectoryExists($this->root.'/extension');

    config([
        'core.extensions_path' => $this->root.'/extension',
        'core.extensions_public_path' => $this->root.'/public/extension',
        'cartxis.extensions.catalog_url' => 'https://catalog.test/extensions',
        'cartxis.extensions.backup_path' => 'framework/testing/extension-backups-'.basename($this->root),
    ]);

    $this->zips = [];
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('framework/testing/extension-backups-'.basename($this->root)));

    foreach ($this->zips as $zip) {
        @unlink($zip);
    }
});

test('installs a valid extension zip inactive, runs its migrations and publishes its build', function () {
    Process::fake();
    fakeCatalog([]);
    $this->zips[] = $zip = demoExtensionZip('1.0.0', ['requires' => ['cartxis' => '>=1.0']]);

    $result = app(ExtensionPackageService::class)->installZip($zip);

    expect($result)->toMatchArray(['code' => 'cartxis-demo', 'version' => '1.0.0', 'activated' => false])
        ->and(File::exists($this->root.'/extension/cartxis-demo/extension.json'))->toBeTrue()
        ->and(File::exists($this->root.'/public/extension/cartxis-demo/build/manifest.json'))->toBeTrue()
        ->and(Extension::where('code', 'cartxis-demo')->first())
        ->installed->toBeTrue()
        ->active->toBeFalse();

    expect(ranProcess('--path='.$this->root.'/extension/cartxis-demo/Database/Migrations'))->toBeTrue();
});

test('install and activate runs a health check and activates the extension', function () {
    Process::fake();
    fakeCatalog([]);
    $this->zips[] = $zip = demoExtensionZip();

    $result = app(ExtensionPackageService::class)->installZip($zip, null, true);

    expect($result['activated'])->toBeTrue()
        ->and($result['warning'])->toBeNull()
        ->and(Extension::where('code', 'cartxis-demo')->value('active'))->toBeTrue()
        ->and(ranProcess('cartxis:health'))->toBeTrue();
});

test('rejects a zip without extension.json', function () {
    Process::fake();
    $this->zips[] = $zip = makeExtensionZip(['readme.txt' => 'hello']);

    expect(fn () => app(ExtensionPackageService::class)->installZip($zip))
        ->toThrow(\RuntimeException::class, 'extension.json');

    expect(File::directories($this->root.'/extension'))->toBe([]);
    Process::assertNothingRan();
});

test('rejects a file that is not a zip archive', function () {
    $path = sys_get_temp_dir().'/cartxis-not-a-zip-'.uniqid().'.zip';
    File::put($path, 'not a zip');
    $this->zips[] = $path;

    expect(fn () => app(ExtensionPackageService::class)->installZip($path))
        ->toThrow(\RuntimeException::class, 'not a valid zip');
});

test('rejects a zip with unsafe paths', function () {
    $this->zips[] = $zip = makeExtensionZip([
        'extension.json' => ['code' => 'cartxis-evil', 'name' => 'Evil', 'version' => '1.0.0'],
        '../../evil.php' => '<?php',
    ]);

    expect(fn () => app(ExtensionPackageService::class)->installZip($zip))
        ->toThrow(\RuntimeException::class, 'unsafe');
});

test('rejects a catalog download whose code does not match the catalog entry', function () {
    Process::fake();
    $this->zips[] = $zip = demoExtensionZip('1.0.0', [], 'cartxis-other');

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.0.0', 'download_url' => 'https://downloads.test/demo.zip']],
        ['downloads.test/*' => Http::response((string) file_get_contents($zip), 200)],
    );

    expect(fn () => app(ExtensionPackageService::class)->install('cartxis-demo'))
        ->toThrow(\RuntimeException::class, 'expected "cartxis-demo"');

    expect(File::directories($this->root.'/extension'))->toBe([]);
});

test('rejects an extension that needs a newer Cartxis', function (array $manifest) {
    Process::fake();
    $this->zips[] = $zip = demoExtensionZip('1.0.0', $manifest);

    expect(fn () => app(ExtensionPackageService::class)->installZip($zip))
        ->toThrow(\RuntimeException::class, 'requires Cartxis');

    expect(File::exists($this->root.'/extension/cartxis-demo'))->toBeFalse();
})->with([
    'min_cartxis' => [['min_cartxis' => '99.0.0']],
    'requires.cartxis' => [['requires' => ['cartxis' => '^99.0']]],
]);

test('installs from the catalog with the stored license key as bearer token', function () {
    Process::fake();
    $this->zips[] = $zip = demoExtensionZip();

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.0.0', 'commercial' => true, 'download_url' => 'https://downloads.test/demo.zip', 'sha256' => hash_file('sha256', $zip)]],
        ['downloads.test/*' => Http::response((string) file_get_contents($zip), 200)],
    );

    $result = app(ExtensionPackageService::class)->install('cartxis-demo', false, 'LICENSE-123');

    expect($result['code'])->toBe('cartxis-demo')
        ->and(app(ExtensionPackageService::class)->licenseKey('cartxis-demo'))->toBe('LICENSE-123');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'downloads.test')
        && $request->hasHeader('Authorization', 'Bearer LICENSE-123'));
});

test('updates an extension, keeps the previous folder and republishes the build', function () {
    Process::fake();
    $this->zips[] = $old = demoExtensionZip('1.0.0');
    $this->zips[] = $new = demoExtensionZip('1.1.0');

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.1.0', 'download_url' => 'https://downloads.test/demo-1.1.0.zip', 'sha256' => hash_file('sha256', $new)]],
        ['downloads.test/*' => Http::response((string) file_get_contents($new), 200)],
    );

    $service = app(ExtensionPackageService::class);
    $service->installZip($old);

    $row = collect($service->updates())->firstWhere('code', 'cartxis-demo');
    expect($row)->toMatchArray(['installed_version' => '1.0.0', 'latest_version' => '1.1.0', 'update_available' => true, 'source' => 'catalog']);

    $result = $service->update('cartxis-demo');

    expect($result)->toMatchArray(['from' => '1.0.0', 'to' => '1.1.0'])
        ->and(File::get($this->root.'/extension/cartxis-demo/VERSION.txt'))->toBe('1.1.0')
        ->and(File::exists($this->root.'/public/extension/cartxis-demo/build/assets/main-1.1.0.js'))->toBeTrue()
        ->and(File::exists($this->root.'/public/extension/cartxis-demo/build/assets/main-1.0.0.js'))->toBeFalse()
        ->and(File::get(base_path($result['backup']).'/VERSION.txt'))->toBe('1.0.0')
        ->and(Extension::where('code', 'cartxis-demo')->value('version'))->toBe('1.1.0')
        ->and(ranProcess('cartxis:health'))->toBeTrue();
});

test('restores the previous extension folder when the update fails its health check', function () {
    Process::fake([
        '*cartxis:health*' => Process::result(errorOutput: 'admin returned 500', exitCode: 1),
        '*' => Process::result(),
    ]);
    $this->zips[] = $old = demoExtensionZip('1.0.0');
    $this->zips[] = $new = demoExtensionZip('1.1.0');

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.1.0', 'download_url' => 'https://downloads.test/demo-1.1.0.zip']],
        ['downloads.test/*' => Http::response((string) file_get_contents($new), 200)],
    );

    $service = app(ExtensionPackageService::class);
    $service->installZip($old);

    expect(fn () => $service->update('cartxis-demo'))
        ->toThrow(\RuntimeException::class, 'previous version was restored');

    expect(File::get($this->root.'/extension/cartxis-demo/VERSION.txt'))->toBe('1.0.0')
        ->and(File::exists($this->root.'/public/extension/cartxis-demo/build/assets/main-1.0.0.js'))->toBeTrue()
        ->and(File::exists($this->root.'/public/extension/cartxis-demo/build/assets/main-1.1.0.js'))->toBeFalse()
        ->and(Extension::where('code', 'cartxis-demo')->value('version'))->toBe('1.0.0');
});

test('an update_url in extension.json takes precedence over the catalog', function () {
    Process::fake();
    $this->zips[] = $old = demoExtensionZip('1.0.0', ['update_url' => 'https://feed.test/demo.json']);

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.0.5', 'download_url' => 'https://downloads.test/demo-1.0.5.zip']],
        ['feed.test/*' => Http::response(['version' => '2.0.0', 'download_url' => 'https://downloads.test/demo-2.0.0.zip', 'min_cartxis' => '99.0.0', 'changelog_url' => 'https://feed.test/changelog'], 200)],
    );

    $service = app(ExtensionPackageService::class);
    $service->installZip($old);

    $row = collect($service->updates())->firstWhere('code', 'cartxis-demo');

    expect($row)->toMatchArray([
        'latest_version' => '2.0.0',
        'source' => 'update_url',
        'update_available' => true,
        'compatible' => false,
        'changelog_url' => 'https://feed.test/changelog',
    ]);

    expect(fn () => $service->update('cartxis-demo'))->toThrow(\RuntimeException::class, 'requires Cartxis 99.0.0');
});

test('an unreachable catalog degrades gracefully', function () {
    Process::fake();
    Http::fake([
        'catalog.test/*' => Http::response('Not Found', 404),
        'cartxis.com/api/*' => Http::response('Not Found', 404),
        'api.github.com/*' => Http::response(['message' => 'down'], 500),
    ]);

    $this->zips[] = $zip = demoExtensionZip();
    $service = app(ExtensionPackageService::class);
    $service->installZip($zip);

    $catalog = $service->catalog(bustCache: true);
    $row = collect($service->updates())->firstWhere('code', 'cartxis-demo');

    expect($catalog['items'])->toBe([])
        ->and($catalog['error'])->toContain('could not be reached')
        ->and($service->available())->toBe([])
        ->and($row)->toMatchArray(['latest_version' => null, 'update_available' => false]);

    expect(fn () => $service->install('cartxis-unknown'))->toThrow(\RuntimeException::class, 'not a zip file, a URL or an extension in the catalog');

    $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin', 'is_active' => true]);

    $this->actingAs($admin, 'admin')
        ->get('/admin/system/updates')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/System/Updates/Index')
            ->where('extensions.catalog_error', $catalog['error'])
            ->where('extensions.updates.0.code', 'cartxis-demo'));

    $this->artisan('cartxis:extension:update', ['--check' => true])
        ->expectsOutputToContain('could not be reached')
        ->assertSuccessful();
});

test('cli installs an extension from a zip path', function () {
    Process::fake();
    fakeCatalog([]);
    $this->zips[] = $zip = demoExtensionZip();

    $this->artisan('cartxis:extension:install', ['source' => $zip])
        ->expectsOutputToContain('Installed Demo 1.0.0 (cartxis-demo)')
        ->assertSuccessful();

    expect(File::exists($this->root.'/extension/cartxis-demo/extension.json'))->toBeTrue();
});

test('cli lists and applies extension updates', function () {
    Process::fake();
    $this->zips[] = $old = demoExtensionZip('1.0.0');
    $this->zips[] = $new = demoExtensionZip('1.2.0');

    fakeCatalog(
        [['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.2.0', 'download_url' => 'https://downloads.test/demo-1.2.0.zip']],
        ['downloads.test/*' => Http::response((string) file_get_contents($new), 200)],
    );

    app(ExtensionPackageService::class)->installZip($old);

    $this->artisan('cartxis:extension:update', ['--check' => true])
        ->expectsOutputToContain('update available')
        ->assertSuccessful();

    expect(File::get($this->root.'/extension/cartxis-demo/VERSION.txt'))->toBe('1.0.0');

    $this->artisan('cartxis:extension:update', ['code' => 'cartxis-demo'])
        ->expectsOutputToContain('Updated cartxis-demo to 1.2.0')
        ->assertSuccessful();

    expect(File::get($this->root.'/extension/cartxis-demo/VERSION.txt'))->toBe('1.2.0');
});

test('version constraints follow composer semantics', function (string $version, string $constraint, bool $expected) {
    expect(VersionConstraint::satisfies($version, $constraint))->toBe($expected);
})->with([
    ['1.0.20', '>=1.0', true],
    ['1.0.20', '^1.0', true],
    ['2.0.0', '^1.0', false],
    ['1.0.20', '~1.0.10', true],
    ['1.1.0', '~1.0.10', false],
    ['1.0.20', '>=1.0 <1.0.10', false],
    ['1.0.20', '>=1.0,<2.0', true],
    ['1.0.20', '1.0.*', true],
    ['1.1.0', '1.0.*', false],
    ['1.0.20', '^2.0 || ^1.0', true],
    ['1.0.20', '*', true],
    ['1.0.20', '1.0.20', true],
]);
