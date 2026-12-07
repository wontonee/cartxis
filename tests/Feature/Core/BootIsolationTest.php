<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Models\User;
use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Cartxis\Core\Providers\CoreServiceProvider;
use Cartxis\Core\Services\BootErrorRegistry;
use Cartxis\Core\Services\ThemeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class BrokenRegisterExtensionProvider extends ServiceProvider
{
    public function register(): void
    {
        throw new \RuntimeException('Broken extension provider');
    }
}

class HealthyExtensionProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('boot-isolation.healthy-extension', true);
    }
}

function bootIsolationCall(string $method): void
{
    $provider = app()->getProvider(CoreServiceProvider::class);

    (fn () => $this->{$method}())->call($provider);
}

function bootIsolationWriteExtension(string $root, string $code, array $manifest, array $files = []): void
{
    $path = $root.'/'.$code;
    File::ensureDirectoryExists($path);
    File::put($path.'/extension.json', json_encode(['code' => $code, 'name' => $code, 'version' => '1.0.0'] + $manifest));

    foreach ($files as $relative => $contents) {
        File::ensureDirectoryExists(dirname($path.'/'.$relative));
        File::put($path.'/'.$relative, $contents);
    }

    Extension::create([
        'code' => $code,
        'name' => $code,
        'version' => '1.0.0',
        'active' => true,
        'installed' => true,
    ]);
}

beforeEach(function () {
    $this->themeCategoryPath = base_path('templates/storefront/boot-isolation-tests');
    $this->themeSlug = 'broken-theme-'.Str::lower(Str::random(8));
    $this->extensionsRoot = sys_get_temp_dir().'/cartxis-boot-isolation-'.uniqid();
});

afterEach(function () {
    File::deleteDirectory($this->themeCategoryPath);
    File::deleteDirectory(public_path('templates/'.$this->themeSlug));
    File::deleteDirectory($this->extensionsRoot);
    app()->forgetInstance('cartxis.extension');
});

test('theme hooks referencing a missing class fall back to the default theme', function () {
    $themePath = $this->themeCategoryPath.'/'.$this->themeSlug;

    foreach (['pages', 'components', 'layouts'] as $dir) {
        File::ensureDirectoryExists($themePath.'/resources/views/'.$dir);
    }

    File::put($themePath.'/theme.json', json_encode([
        'name' => 'Broken Theme',
        'slug' => $this->themeSlug,
        'version' => '1.0.0',
    ]));
    File::put($themePath.'/hooks.php', "<?php\n\napp()->register(\\Theme\\BootIsolationMissing\\Providers\\MissingShopServiceProvider::class);\n");

    app(ThemeService::class)->discover();
    Theme::where('slug', $this->themeSlug)->firstOrFail()->activate();

    bootIsolationCall('bootThemes');

    $registry = app(BootErrorRegistry::class);
    $error = $registry->forType('theme')[0] ?? null;

    expect(config('theme.active'))->toBe('cartxis-default')
        ->and(app('cartxis.theme.resolver')->getActiveTheme())->toBe('cartxis-default')
        ->and(Theme::active()?->slug)->toBe($this->themeSlug)
        ->and($error)->not->toBeNull()
        ->and($error['key'])->toBe($this->themeSlug)
        ->and($error['fallback'])->toBe('cartxis-default')
        ->and($error['message'])->toContain('MissingShopServiceProvider')
        ->and(Cache::get(BootErrorRegistry::THEME_CACHE_KEY)['key'] ?? null)->toBe($this->themeSlug);

    $this->get(route('admin.login'))->assertOk();
    expect($this->get(route('shop.home'))->status())->toBeLessThan(500);

    $admin = User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);

    $this->actingAs($admin, 'admin')
        ->get('/admin/dashboard')
        ->assertOk();
});

test('a broken extension provider is skipped while other extensions still boot', function () {
    config(['core.extensions_path' => $this->extensionsRoot]);
    app()->forgetInstance('cartxis.extension');

    bootIsolationWriteExtension($this->extensionsRoot, 'broken-register', [
        'provider' => BrokenRegisterExtensionProvider::class,
    ]);

    bootIsolationWriteExtension($this->extensionsRoot, 'missing-parent', [
        'provider' => 'BootIsolation\\MissingParent\\Provider',
        'provider_file' => 'src/Provider.php',
    ], [
        'src/Provider.php' => "<?php\n\nnamespace BootIsolation\\MissingParent;\n\nclass Provider extends \\BootIsolation\\DoesNotExist\\BaseProvider {}\n",
    ]);

    bootIsolationWriteExtension($this->extensionsRoot, 'healthy', [
        'provider' => HealthyExtensionProvider::class,
    ]);

    bootIsolationCall('bootExtensions');

    $registry = app(BootErrorRegistry::class);

    expect(app()->bound('boot-isolation.healthy-extension'))->toBeTrue()
        ->and(app()->getProvider(HealthyExtensionProvider::class))->not->toBeNull()
        ->and(app()->getProvider(BrokenRegisterExtensionProvider::class))->toBeNull()
        ->and($registry->has('extension', 'broken-register'))->toBeTrue()
        ->and($registry->has('extension', 'missing-parent'))->toBeTrue()
        ->and($registry->has('extension', 'healthy'))->toBeFalse()
        ->and(Cache::get(BootErrorRegistry::EXTENSIONS_CACHE_KEY))->toHaveCount(2);

    $this->get(route('admin.login'))->assertOk();
});
