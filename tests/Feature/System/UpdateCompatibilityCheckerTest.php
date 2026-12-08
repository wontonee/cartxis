<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Cartxis\System\Services\UpdateCompatibilityChecker;
use Illuminate\Support\Facades\File;

/**
 * A copy of this release's core layout: composer.json, bootstrap/providers.php,
 * packages/Cartxis/* (with bundled extension manifests) and the default theme.
 */
function updateCompatFixture(): string
{
    $root = sys_get_temp_dir().'/cartxis-update-compat-'.uniqid();

    File::ensureDirectoryExists($root.'/bootstrap');
    File::copy(base_path('composer.json'), $root.'/composer.json');
    File::copy(base_path('bootstrap/providers.php'), $root.'/bootstrap/providers.php');

    foreach (File::directories(base_path('packages/Cartxis')) as $package) {
        $target = $root.'/packages/Cartxis/'.basename($package);
        File::ensureDirectoryExists($target);

        if (is_file($package.'/extension.json')) {
            File::copy($package.'/extension.json', $target.'/extension.json');
        }
    }

    File::ensureDirectoryExists($root.'/templates/storefront/general/cartxis-default/resources/views/pages');
    File::put($root.'/templates/storefront/general/cartxis-default/resources/views/pages/Home.vue', '<template><div /></template>');

    return $root;
}

/**
 * @return list<string>
 */
function updateCompatCodes(UpdateCompatibilityChecker $checker): array
{
    return array_column($checker->issues(), 'code');
}

function updateCompatIssue(UpdateCompatibilityChecker $checker, string $code): ?array
{
    foreach ($checker->issues() as $issue) {
        if ($issue['code'] === $code) {
            return $issue;
        }
    }

    return null;
}

beforeEach(function () {
    $this->fixture = updateCompatFixture();
    $this->checker = new UpdateCompatibilityChecker($this->fixture);
});

afterEach(function () {
    File::deleteDirectory($this->fixture);
});

test('a stock install has no compatibility issues', function () {
    expect($this->checker->issues())->toBe([])
        ->and((new UpdateCompatibilityChecker)->issues())->toBe([]);
});

test('an active custom extension with vue pages and no build blocks the update', function () {
    Extension::create(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0', 'active' => true, 'installed' => true]);
    File::ensureDirectoryExists($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages');
    File::put($this->fixture.'/extension/acme-loyalty/extension.json', json_encode(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0']));
    File::put($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages/Index.vue', '<template><div /></template>');

    $issue = updateCompatIssue($this->checker, 'extension_without_build');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['acme-loyalty'])
        ->and($issue['message'])->not->toBe('')
        ->and($issue['fix'])->not->toBe('');
});

test('an active custom extension that ships its own build does not block the update', function () {
    Extension::create(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0', 'active' => true, 'installed' => true]);
    File::ensureDirectoryExists($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages');
    File::put($this->fixture.'/extension/acme-loyalty/extension.json', json_encode(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0']));
    File::put($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages/Index.vue', '<template><div /></template>');
    File::ensureDirectoryExists($this->fixture.'/extension/acme-loyalty/build');
    File::put($this->fixture.'/extension/acme-loyalty/build/manifest.json', '{}');

    expect(updateCompatCodes($this->checker))->not->toContain('extension_without_build');
});

test('inactive custom extensions do not block the update', function () {
    Extension::create(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0', 'active' => false, 'installed' => true]);
    File::ensureDirectoryExists($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages');
    File::put($this->fixture.'/extension/acme-loyalty/extension.json', json_encode(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0']));
    File::put($this->fixture.'/extension/acme-loyalty/src/Resources/js/pages/Index.vue', '<template><div /></template>');

    expect(updateCompatCodes($this->checker))->not->toContain('extension_without_build');
});

test('extensions bundled inside core packages are exempt', function () {
    $codes = [];

    foreach (glob(base_path('packages/Cartxis/*/extension.json')) as $manifestPath) {
        $codes[] = json_decode((string) file_get_contents($manifestPath), true)['code'];
    }

    expect($codes)->not->toBe([]);

    foreach ($codes as $code) {
        Extension::create(['code' => $code, 'name' => $code, 'version' => '1.0.0', 'active' => true, 'installed' => true]);
    }

    expect(updateCompatCodes($this->checker))->not->toContain('extension_without_build');
});

test('an active custom theme with vue pages and no build blocks the update', function () {
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages/Home.vue', '<template><div /></template>');

    $theme = Theme::create(['name' => 'Acme', 'slug' => 'acme-theme', 'version' => '1.0.0', 'category' => 'fashion']);
    $theme->activate();

    $issue = updateCompatIssue($this->checker, 'theme_without_build');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['acme-theme']);
});

test('an active custom theme with its own build does not block the update', function () {
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages/Home.vue', '<template><div /></template>');
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme/build');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/build/manifest.json', '{}');

    $theme = Theme::create(['name' => 'Acme', 'slug' => 'acme-theme', 'version' => '1.0.0', 'category' => 'fashion']);
    $theme->activate();

    expect(updateCompatCodes($this->checker))->not->toContain('theme_without_build');
});

test('the default theme being active does not block the update', function () {
    $theme = Theme::where('slug', 'cartxis-default')->first()
        ?? Theme::create(['name' => 'Default', 'slug' => 'cartxis-default', 'version' => '1.0.0', 'category' => 'general']);
    $theme->activate();

    expect(updateCompatCodes($this->checker))->not->toContain('theme_without_build');
});

test('an inactive custom theme folder with vue files does not block the update', function () {
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages/Home.vue', '<template><div /></template>');

    expect(updateCompatCodes($this->checker))->not->toContain('theme_without_build');
});

test('extra psr-4 entries in composer.json block the update', function () {
    $composer = json_decode((string) file_get_contents($this->fixture.'/composer.json'), true);
    $composer['autoload']['psr-4']['Acme\\Shop\\'] = 'custom/Acme/src/';
    $composer['autoload']['psr-4']['Cartxis\\Core\\'] = ['packages/Cartxis/Core/src/', 'custom/core-overrides/'];
    file_put_contents($this->fixture.'/composer.json', json_encode($composer));

    $issue = updateCompatIssue($this->checker, 'custom_autoload');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toContain('Acme\\Shop\\ => custom/Acme/src/')
        ->and($issue['items'])->toContain('Cartxis\\Core\\ => packages/Cartxis/Core/src/, custom/core-overrides/')
        ->and($issue['fix'])->toContain('extension');
});

test('providers outside core in bootstrap/providers.php block the update', function () {
    $providers = (string) file_get_contents($this->fixture.'/bootstrap/providers.php');
    file_put_contents(
        $this->fixture.'/bootstrap/providers.php',
        str_replace('];', "    'Acme\\\\Shop\\\\AcmeServiceProvider',\n];", $providers),
    );

    $issue = updateCompatIssue($this->checker, 'custom_providers');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['Acme\\Shop\\AcmeServiceProvider']);
});

test('a non-core folder under packages/Cartxis blocks the update', function () {
    File::ensureDirectoryExists($this->fixture.'/packages/Cartxis/Loyalty/src');

    $issue = updateCompatIssue($this->checker, 'custom_packages');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['packages/Cartxis/Loyalty']);
});
