<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Cartxis\Core\Services\RemoteUpdateClient;
use Cartxis\System\Services\CoreUpdater;
use Cartxis\System\Services\UpdateCompatibilityChecker;
use Cartxis\System\Services\UpdateService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

function putFixtureFile(string $root, string $relative, string $contents): void
{
    File::ensureDirectoryExists(dirname($root.'/'.$relative));
    File::put($root.'/'.$relative, $contents);
}

function makeSiteFixture(): string
{
    $site = sys_get_temp_dir().'/cartxis-core-site-'.uniqid();

    foreach ([
        '.env' => 'APP_KEY=site',
        'storage/app/keep.txt' => 'site storage',
        'extension/cartxis-demo/extension.json' => '{"code":"cartxis-demo","name":"Demo","version":"1.0.0"}',
        'templates/storefront/general/itgeniee/theme.json' => '{"slug":"itgeniee"}',
        'templates/storefront/general/cartxis-default/theme.json' => '{"slug":"cartxis-default","edited":true}',
        'public/extension/cartxis-demo/build/manifest.json' => '{"site":true}',
        'public/templates/itgeniee/build/manifest.json' => '{"site":true}',
        'public/storage/.gitignore' => '*',
        'bootstrap/cache/.gitignore' => '*',
        'bootstrap/cache/packages.php' => '<?php return [];',
        'packages/Cartxis/Enquiry/src/Foo.php' => '<?php // site package',
        'packages/Cartxis/Core/src/Old.php' => '<?php // removed upstream',
        'database/database.sqlite' => 'site database',
        'app/Same.php' => '<?php // same',
        'app/Edited.php' => '<?php // edited by the merchant',
        'app/Old.php' => '<?php // removed upstream',
        'config/app.php' => '<?php return ["site" => true];',
        'vendor/autoload.php' => '<?php // old vendor',
        'vendor/old/package.php' => '<?php // old dependency',
        'public/build/manifest.json' => '{"old":true}',
        'public/index.php' => '<?php // index',
        'artisan' => '#!/usr/bin/env php',
        'composer.json' => '{"version":"1.0.0"}',
    ] as $relative => $contents) {
        putFixtureFile($site, $relative, $contents);
    }

    return $site;
}

function makeReleaseFixture(): string
{
    $release = sys_get_temp_dir().'/cartxis-core-release-'.uniqid();

    foreach ([
        '.env' => 'APP_KEY=release',
        'storage/app/keep.txt' => 'release storage',
        'extension/cartxis-demo/extension.json' => '{"code":"cartxis-demo","name":"Demo","version":"9.9.9"}',
        'templates/storefront/general/cartxis-default/theme.json' => '{"slug":"cartxis-default"}',
        'templates/storefront/general/cartxis-default/resources/views/pages/Home.vue' => '<template />',
        'packages/Cartxis/Core/src/New.php' => '<?php // new core file',
        'packages/Cartxis/Enquiry/src/Foo.php' => '<?php // release must not touch this',
        'app/Same.php' => '<?php // same',
        'app/Edited.php' => '<?php // release version',
        'app/Brand/NewFile.php' => '<?php // added upstream',
        'config/app.php' => '<?php return ["release" => true];',
        'vendor/autoload.php' => '<?php // new vendor',
        'public/build/manifest.json' => '{"new":true}',
        'public/index.php' => '<?php // index',
        'artisan' => '#!/usr/bin/env php',
        'composer.json' => '{"version":"9.9.5"}',
    ] as $relative => $contents) {
        putFixtureFile($release, $relative, $contents);
    }

    return $release;
}

function ranArtisan(string $command): bool
{
    $ran = false;

    Process::assertRan(function (PendingProcess $process) use ($command, &$ran) {
        $line = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return $ran = $ran || str_contains($line, 'artisan '.$command);
    });

    return $ran;
}

beforeEach(function () {
    $this->site = makeSiteFixture();
    $this->release = makeReleaseFixture();
    $this->updater = app(CoreUpdater::class)->forBasePath($this->site);
});

afterEach(function () {
    File::deleteDirectory($this->site);
    File::deleteDirectory($this->release);
});

test('core update replaces only core paths and never touches site paths', function () {
    Process::fake();

    $result = $this->updater->update($this->release);

    expect(File::get($this->site.'/.env'))->toBe('APP_KEY=site')
        ->and(File::get($this->site.'/storage/app/keep.txt'))->toBe('site storage')
        ->and(File::get($this->site.'/extension/cartxis-demo/extension.json'))->toContain('"1.0.0"')
        ->and(File::get($this->site.'/templates/storefront/general/itgeniee/theme.json'))->toBe('{"slug":"itgeniee"}')
        ->and(File::get($this->site.'/templates/storefront/general/cartxis-default/theme.json'))->toContain('edited')
        ->and(File::get($this->site.'/public/extension/cartxis-demo/build/manifest.json'))->toBe('{"site":true}')
        ->and(File::get($this->site.'/public/templates/itgeniee/build/manifest.json'))->toBe('{"site":true}')
        ->and(File::exists($this->site.'/public/storage/.gitignore'))->toBeTrue()
        ->and(File::exists($this->site.'/bootstrap/cache/.gitignore'))->toBeTrue()
        ->and(File::get($this->site.'/packages/Cartxis/Enquiry/src/Foo.php'))->toBe('<?php // site package')
        ->and(File::get($this->site.'/database/database.sqlite'))->toBe('site database');

    expect(File::get($this->site.'/app/Edited.php'))->toBe('<?php // release version')
        ->and(File::get($this->site.'/config/app.php'))->toContain('release')
        ->and(File::get($this->site.'/vendor/autoload.php'))->toBe('<?php // new vendor')
        ->and(File::get($this->site.'/public/build/manifest.json'))->toBe('{"new":true}')
        ->and(File::exists($this->site.'/app/Brand/NewFile.php'))->toBeTrue()
        ->and(File::exists($this->site.'/packages/Cartxis/Core/src/New.php'))->toBeTrue();

    expect(File::exists($this->site.'/app/Old.php'))->toBeFalse()
        ->and(File::exists($this->site.'/vendor/old/package.php'))->toBeFalse()
        ->and(File::isDirectory($this->site.'/vendor/old'))->toBeFalse()
        ->and(File::exists($this->site.'/packages/Cartxis/Core/src/Old.php'))->toBeFalse()
        ->and(File::exists($this->site.'/bootstrap/cache/packages.php'))->toBeFalse();

    expect($result['replaced'])->toContain('app/Edited.php', 'config/app.php', 'composer.json')
        ->not->toContain('app/Same.php')
        ->and($result['removed'])->toContain('app/Old.php', 'vendor/old/package.php', 'packages/Cartxis/Core/src/Old.php')
        ->and($result['added'])->toContain('app/Brand/NewFile.php')
        ->and($result['default_theme_installed'])->toBeFalse();

    $backup = $this->site.'/'.$result['backup'].'/files';

    expect(File::get($backup.'/app/Edited.php'))->toBe('<?php // edited by the merchant')
        ->and(File::get($backup.'/app/Old.php'))->toBe('<?php // removed upstream')
        ->and(File::exists($backup.'/app/Same.php'))->toBeFalse()
        ->and(File::exists($backup.'/.env'))->toBeFalse();

    expect(ranArtisan('down'))->toBeTrue()
        ->and(ranArtisan('migrate --force'))->toBeTrue()
        ->and(ranArtisan('optimize:clear'))->toBeTrue()
        ->and(ranArtisan('cartxis:health'))->toBeTrue()
        ->and(ranArtisan('up'))->toBeTrue();
});

test('core update installs the bundled default theme only when it is missing', function () {
    Process::fake();
    File::deleteDirectory($this->site.'/templates/storefront/general/cartxis-default');

    $result = $this->updater->update($this->release);

    expect($result['default_theme_installed'])->toBeTrue()
        ->and(File::exists($this->site.'/templates/storefront/general/cartxis-default/resources/views/pages/Home.vue'))->toBeTrue()
        ->and(File::exists($this->site.'/templates/storefront/general/itgeniee/theme.json'))->toBeTrue();
});

test('core update restores the previous files when the health check fails', function () {
    Process::fake([
        '*cartxis:health*' => Process::result(output: '', errorOutput: 'storefront returned 500', exitCode: 1),
        '*' => Process::result(),
    ]);

    expect(fn () => $this->updater->update($this->release))
        ->toThrow(\RuntimeException::class, 'storefront returned 500');

    expect(File::get($this->site.'/app/Edited.php'))->toBe('<?php // edited by the merchant')
        ->and(File::get($this->site.'/app/Old.php'))->toBe('<?php // removed upstream')
        ->and(File::get($this->site.'/vendor/autoload.php'))->toBe('<?php // old vendor')
        ->and(File::get($this->site.'/vendor/old/package.php'))->toBe('<?php // old dependency')
        ->and(File::get($this->site.'/config/app.php'))->toContain('site')
        ->and(File::get($this->site.'/public/build/manifest.json'))->toBe('{"old":true}')
        ->and(File::exists($this->site.'/app/Brand/NewFile.php'))->toBeFalse()
        ->and(File::isDirectory($this->site.'/app/Brand'))->toBeFalse()
        ->and(File::exists($this->site.'/packages/Cartxis/Core/src/New.php'))->toBeFalse()
        ->and(File::get($this->site.'/.env'))->toBe('APP_KEY=site');

    expect(ranArtisan('up'))->toBeTrue();
});

test('core update refuses a package that is not a shared-hosting release', function () {
    Process::fake();
    File::deleteDirectory($this->release.'/vendor');

    expect(fn () => $this->updater->update($this->release))
        ->toThrow(\RuntimeException::class, 'vendor/autoload.php');

    expect(File::get($this->site.'/app/Edited.php'))->toBe('<?php // edited by the merchant');
    Process::assertNothingRan();
});

test('update service applies a release zip through the core updater', function () {
    Process::fake();

    $zipPath = sys_get_temp_dir().'/cartxis-release-'.uniqid().'.zip';
    $zip = new \ZipArchive;
    $zip->open($zipPath, \ZipArchive::CREATE);
    foreach (File::allFiles($this->release, true) as $file) {
        $zip->addFile($file->getPathname(), 'cartxis-9.9.5/'.$file->getRelativePathname());
    }
    $zip->close();

    Http::fake([
        'cartxis.com/api/updates/latest*' => Http::response(['data' => [
            'version' => '9.9.5',
            'download_url' => 'https://example.test/cartxis-9.9.5-shared-hosting.zip',
            'sha256' => hash_file('sha256', $zipPath),
        ]], 200),
        'example.test/*' => Http::response((string) file_get_contents($zipPath), 200),
    ]);
    app(RemoteUpdateClient::class)->clearCache();

    app()->instance(UpdateCompatibilityChecker::class, new UpdateCompatibilityChecker(sys_get_temp_dir().'/cartxis-empty-'.uniqid()));
    app()->instance(CoreUpdater::class, $this->updater);
    app()->forgetInstance(UpdateService::class);

    $result = app(UpdateService::class)->apply(skipBackup: true);

    expect($result['success'])->toBeTrue()
        ->and($result['version'])->toBe('9.9.5')
        ->and($result['changes']['replaced'])->toContain('app/Edited.php')
        ->and($result['changes']['replaced'])->not->toContain('vendor/autoload.php')
        ->and($result['changes']['removed'])->toContain('app/Old.php')
        ->and(File::get($this->site.'/app/Edited.php'))->toBe('<?php // release version')
        ->and(File::get($this->site.'/.env'))->toBe('APP_KEY=site')
        ->and(app(UpdateService::class)->lastResult()['to'] ?? null)->toBe('9.9.5');

    @unlink($zipPath);
    @unlink(storage_path('app/updates/last-update.json'));
});
