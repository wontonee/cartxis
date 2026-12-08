<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Cartxis\Core\Services\ExtensionService;
use Cartxis\Core\Services\ThemeService;
use Illuminate\Support\Facades\File;

function runtimeWriteFiles(string $root, array $files): void
{
    foreach ($files as $relative => $contents) {
        File::ensureDirectoryExists(dirname($root.'/'.$relative));
        File::put($root.'/'.$relative, is_array($contents) ? json_encode($contents) : $contents);
    }
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/cartxis-runtime-'.uniqid();
    $this->namespace = 'CartxisRuntime'.str_replace('.', '', uniqid('', true));
    $this->originalPublicPath = public_path();

    File::ensureDirectoryExists($this->root.'/extension');
    File::ensureDirectoryExists($this->root.'/public');

    config([
        'core.extensions_path' => $this->root.'/extension',
        'core.extensions_public_path' => $this->root.'/public/extension',
        'theme.catalog_path' => $this->root.'/templates',
    ]);
});

afterEach(function () {
    app()->usePublicPath($this->originalPublicPath);
    File::deleteDirectory($this->root);
});

test('extension classes autoload from the extension composer.json at runtime', function () {
    $ns = $this->namespace.'\\Demo';

    runtimeWriteFiles($this->root.'/extension/cartxis-demo', [
        'extension.json' => ['code' => 'cartxis-demo', 'name' => 'Demo', 'version' => '1.0.0'],
        'composer.json' => ['autoload' => ['psr-4' => [$ns.'\\' => 'src/']]],
        'src/Greeter.php' => "<?php namespace {$ns}; class Greeter { public static function hi(): string { return 'hi'; } }",
    ]);

    $service = app(ExtensionService::class);
    $registered = $service->registerAutoload($service->discover()->firstWhere('manifest.code', 'cartxis-demo'));

    expect($registered)->toHaveKey($ns.'\\')
        ->and(class_exists($ns.'\\Greeter'))->toBeTrue()
        ->and(($ns.'\\Greeter')::hi())->toBe('hi');
});

test('extension.json autoload key registers namespaces and boots the provider without provider_file', function () {
    $ns = $this->namespace.'\\Shop';

    runtimeWriteFiles($this->root.'/extension/cartxis-shop-demo', [
        'extension.json' => [
            'code' => 'cartxis-shop-demo',
            'name' => 'Shop demo',
            'version' => '1.0.0',
            'provider' => $ns.'\\Providers\\ShopDemoServiceProvider',
            'autoload' => ['psr-4' => [$ns.'\\' => 'lib/']],
        ],
        'lib/Providers/ShopDemoServiceProvider.php' => "<?php namespace {$ns}\\Providers; class ShopDemoServiceProvider extends \\Illuminate\\Support\\ServiceProvider { public function register(): void { \$this->app->instance('runtime-autoload.booted', true); } }",
    ]);

    Extension::create(['code' => 'cartxis-shop-demo', 'name' => 'Shop demo', 'version' => '1.0.0', 'active' => true, 'installed' => true]);

    app(ExtensionService::class)->bootActive();

    expect(app()->bound('runtime-autoload.booted'))->toBeTrue();
});

test('theme classes autoload from theme.json before hooks.php runs', function () {
    $ns = $this->namespace.'\\Theme';

    runtimeWriteFiles($this->root.'/templates/storefront/general/runtime-theme', [
        'theme.json' => ['name' => 'Runtime', 'slug' => 'runtime-theme', 'version' => '1.0.0', 'autoload' => ['psr-4' => [$ns.'\\' => 'src/']]],
        'src/Hooks.php' => "<?php namespace {$ns}; class Hooks { public static function register(): void { app()->instance('runtime-theme.hooked', true); } }",
        'hooks.php' => "<?php \\{$ns}\\Hooks::register();",
        'resources/views/pages/.gitkeep' => '',
        'resources/views/components/.gitkeep' => '',
        'resources/views/layouts/.gitkeep' => '',
    ]);

    $theme = Theme::create(['name' => 'Runtime', 'slug' => 'runtime-theme', 'version' => '1.0.0', 'category' => 'general', 'is_active' => false]);

    app(ThemeService::class)->loadAssets($theme);

    expect(class_exists($ns.'\\Hooks'))->toBeTrue()
        ->and(app()->bound('runtime-theme.hooked'))->toBeTrue();
});

test('extension build is published on install and activate and removed on uninstall', function () {
    runtimeWriteFiles($this->root.'/extension/cartxis-built', [
        'extension.json' => ['code' => 'cartxis-built', 'name' => 'Built', 'version' => '1.0.0'],
        'src/Resources/js/pages/Index.vue' => '<template><div /></template>',
        'build/manifest.json' => ['src/main.ts' => ['file' => 'assets/main-abc.js', 'isEntry' => true]],
        'build/assets/main-abc.js' => 'console.log(1)',
    ]);

    $service = app(ExtensionService::class);
    $published = $this->root.'/public/extension/cartxis-built/build';

    expect($service->hasOwnBuild('cartxis-built'))->toBeTrue()
        ->and($service->hasVuePages('cartxis-built'))->toBeTrue()
        ->and($service->publicBuildPath('cartxis-built'))->toBe($published);

    $service->install('cartxis-built');

    expect(File::exists($published.'/manifest.json'))->toBeTrue()
        ->and(File::exists($published.'/assets/main-abc.js'))->toBeTrue();

    File::put($this->root.'/extension/cartxis-built/build/assets/main-abc.js', 'console.log(2)');
    File::put($published.'/assets/stale.js', 'old');
    $service->activate('cartxis-built');

    expect(File::get($published.'/assets/main-abc.js'))->toBe('console.log(2)')
        ->and(File::exists($published.'/assets/stale.js'))->toBeFalse();

    $service->deactivate('cartxis-built');
    $service->uninstall('cartxis-built');

    expect(File::isDirectory($published))->toBeFalse()
        ->and(File::isDirectory($this->root.'/public/extension/cartxis-built'))->toBeFalse();
});

test('unpublishing keeps files an extension placed beside its build', function () {
    runtimeWriteFiles($this->root.'/extension/cartxis-widget', [
        'extension.json' => ['code' => 'cartxis-widget', 'name' => 'Widget', 'version' => '1.0.0'],
        'build/manifest.json' => '{}',
    ]);
    runtimeWriteFiles($this->root.'/public/extension/cartxis-widget', ['widget.js' => 'legacy bundle']);

    $service = app(ExtensionService::class);
    $service->publishBuild('cartxis-widget');
    $service->unpublishBuild('cartxis-widget');

    expect(File::exists($this->root.'/public/extension/cartxis-widget/widget.js'))->toBeTrue()
        ->and(File::isDirectory($this->root.'/public/extension/cartxis-widget/build'))->toBeFalse();
});

test('an extension without a build reports no own build and publishes nothing', function () {
    runtimeWriteFiles($this->root.'/extension/cartxis-plain', [
        'extension.json' => ['code' => 'cartxis-plain', 'name' => 'Plain', 'version' => '1.0.0'],
    ]);

    $service = app(ExtensionService::class);

    expect($service->hasOwnBuild('cartxis-plain'))->toBeFalse()
        ->and($service->hasVuePages('cartxis-plain'))->toBeFalse()
        ->and($service->publishBuild('cartxis-plain'))->toBeFalse()
        ->and(File::isDirectory($this->root.'/public/extension/cartxis-plain'))->toBeFalse();
});

test('theme build is published to public/templates/{slug}/build', function () {
    app()->usePublicPath($this->root.'/public');

    runtimeWriteFiles($this->root.'/templates/storefront/general/built-theme', [
        'theme.json' => ['name' => 'Built theme', 'slug' => 'built-theme', 'version' => '1.0.0'],
        'resources/views/pages/Home.vue' => '<template><div /></template>',
        'build/manifest.json' => ['resources/views/pages/Home.vue' => ['file' => 'assets/Home-1.js']],
        'build/assets/Home-1.js' => 'export default {}',
        'resources/views/components/.gitkeep' => '',
        'resources/views/layouts/.gitkeep' => '',
    ]);

    $themes = app(ThemeService::class);
    $theme = Theme::create(['name' => 'Built theme', 'slug' => 'built-theme', 'version' => '1.0.0', 'category' => 'general', 'is_active' => false]);

    expect($themes->hasOwnBuild($theme))->toBeTrue()
        ->and($themes->hasOwnBuild('built-theme'))->toBeTrue()
        ->and($themes->hasVuePages($theme))->toBeTrue();

    $themes->publishPublicAssets($theme->getPath(), 'built-theme');

    expect(File::exists($this->root.'/public/templates/built-theme/build/manifest.json'))->toBeTrue()
        ->and(File::exists($this->root.'/public/templates/built-theme/build/assets/Home-1.js'))->toBeTrue()
        ->and($themes->publicBuildPath('built-theme'))->toBe($this->root.'/public/templates/built-theme/build');
});
