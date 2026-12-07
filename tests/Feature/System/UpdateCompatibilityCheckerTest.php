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

test('an active extension that is not shipped with core blocks the update', function () {
    Extension::create(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0', 'active' => true, 'installed' => true]);

    $issue = updateCompatIssue($this->checker, 'custom_extensions');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['acme-loyalty'])
        ->and($issue['message'])->not->toBe('')
        ->and($issue['fix'])->not->toBe('');
});

test('inactive custom extensions do not block the update', function () {
    Extension::create(['code' => 'acme-loyalty', 'name' => 'Acme Loyalty', 'version' => '1.0.0', 'active' => false, 'installed' => true]);

    expect(updateCompatCodes($this->checker))->not->toContain('custom_extensions');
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

    expect(updateCompatCodes($this->checker))->not->toContain('custom_extensions');
});

test('an active theme other than cartxis-default blocks the update', function () {
    $theme = Theme::create(['name' => 'Acme', 'slug' => 'acme-theme', 'version' => '1.0.0', 'category' => 'fashion']);
    $theme->activate();

    $issue = updateCompatIssue($this->checker, 'custom_theme');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toContain('Active theme: acme-theme')
        ->and($issue['fix'])->toContain('never edit');
});

test('the default theme being active does not block the update', function () {
    $theme = Theme::where('slug', 'cartxis-default')->first()
        ?? Theme::create(['name' => 'Default', 'slug' => 'cartxis-default', 'version' => '1.0.0', 'category' => 'general']);
    $theme->activate();

    expect(updateCompatCodes($this->checker))->not->toContain('custom_theme');
});

test('an installed custom theme folder with vue files blocks the update', function () {
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/resources/views/pages/Home.vue', '<template><div /></template>');

    $issue = updateCompatIssue($this->checker, 'custom_theme');

    expect($issue)->not->toBeNull()
        ->and($issue['items'])->toBe(['Custom theme with Vue pages: templates/storefront/fashion/acme-theme']);
});

test('a custom theme folder without vue files does not block the update', function () {
    File::ensureDirectoryExists($this->fixture.'/templates/storefront/fashion/acme-theme');
    File::put($this->fixture.'/templates/storefront/fashion/acme-theme/theme.json', '{}');

    expect(updateCompatCodes($this->checker))->not->toContain('custom_theme');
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
