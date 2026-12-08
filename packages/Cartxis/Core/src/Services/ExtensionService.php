<?php

namespace Cartxis\Core\Services;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Support\RuntimeAutoloader;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class ExtensionService
{
    /**
     * Directory where extensions are located.
     */
    protected string $extensionsPath;

    /**
     * Directory where bundled (first-party) extensions are located.
     */
    protected string $bundledExtensionsPath;

    /**
     * Hook service instance.
     */
    protected HookService $hookService;

    /**
     * Menu service instance.
     */
    protected MenuService $menuService;

    /**
     * Setting service instance.
     */
    protected SettingService $settingService;

    public function __construct(
        HookService $hookService,
        MenuService $menuService,
        SettingService $settingService
    ) {
        $this->extensionsPath = config('core.extensions_path', base_path('extension'));
        $this->bundledExtensionsPath = config('core.bundled_extensions_path', base_path('packages/Cartxis'));
        $this->hookService = $hookService;
        $this->menuService = $menuService;
        $this->settingService = $settingService;
    }

    /**
     * Discover all available extensions from filesystem.
     */
    public function discover(): Collection
    {
        $extensions = collect();

        // 1) User-installed extensions (filesystem: /extensions)
        $extensions = $extensions->merge($this->discoverFromPath($this->extensionsPath, 'filesystem'));

        // 2) Bundled first-party extensions (packages: /packages/Cartxis/*)
        $extensions = $extensions->merge($this->discoverFromPath($this->bundledExtensionsPath, 'bundled'));

        return $extensions;
    }

    /**
     * Discover extensions from a directory.
     *
     * - filesystem extensions: expected at <dir>/<extension>/extension.json
     * - bundled extensions: expected at <dir>/<package>/extension.json
     */
    protected function discoverFromPath(string $path, string $source): Collection
    {
        $extensions = collect();

        if (! File::isDirectory($path)) {
            return $extensions;
        }

        foreach (File::directories($path) as $directory) {
            $manifestPath = $directory.'/extension.json';

            if (! File::exists($manifestPath)) {
                continue;
            }

            $manifest = json_decode(File::get($manifestPath), true);

            if (! $this->isValidManifest($manifest)) {
                continue;
            }

            $extensions->push([
                'path' => $directory,
                'source' => $source,
                'manifest' => $manifest,
                'installed' => Extension::where('code', $manifest['code'])->exists(),
            ]);
        }

        return $extensions;
    }

    /**
     * Validate extension manifest.
     */
    protected function isValidManifest(array $manifest): bool
    {
        return isset($manifest['code'])
            && isset($manifest['name'])
            && isset($manifest['version']);
    }

    /**
     * Install an extension.
     */
    public function install(string $code): Extension
    {
        $extension = Extension::where('code', $code)->first();

        if ($extension && $extension->installed) {
            throw new Exception("Extension {$code} is already installed.");
        }

        $discovered = $this->discover()->firstWhere('manifest.code', $code);

        if (! $discovered) {
            throw new Exception("Extension {$code} not found.");
        }

        $manifest = $discovered['manifest'];

        if ($extension) {
            $extension->update([
                'installed' => true,
                'installed_at' => now(),
            ]);
        } else {
            $extension = Extension::create([
                'code' => $manifest['code'],
                'name' => $manifest['name'],
                'description' => $manifest['description'] ?? null,
                'version' => $manifest['version'],
                'author' => $manifest['author'] ?? null,
                'author_url' => $manifest['author_url'] ?? null,
                'icon' => $manifest['icon'] ?? null,
                'requires' => $manifest['requires'] ?? [],
                'config' => $manifest['config'] ?? [],
                'installed' => true,
                'active' => false,
                'installed_at' => now(),
            ]);
        }

        // Run install hook
        $this->runExtensionMethod($code, 'install');

        $this->publishBuild($code);

        $this->hookService->doAction('extension.installed', $extension);

        return $extension;
    }

    /**
     * Uninstall an extension.
     */
    public function uninstall(string $code): bool
    {
        $extension = Extension::where('code', $code)->first();

        if (! $extension || ! $extension->installed) {
            throw new Exception("Extension {$code} is not installed.");
        }

        if ($extension->active) {
            $this->deactivate($code);
        }

        // Run uninstall hook
        $this->runExtensionMethod($code, 'uninstall');

        // Remove extension menus and settings
        $this->menuService->removeByExtension($code);
        $this->settingService->deleteByExtension($code);

        $this->unpublishBuild($code);

        $this->hookService->doAction('extension.uninstalled', $extension);

        return $extension->delete();
    }

    /**
     * Activate an extension.
     */
    public function activate(string $code): Extension
    {
        $extension = Extension::where('code', $code)->firstOrFail();

        if (! $extension->canActivate()) {
            throw new Exception("Extension {$code} cannot be activated.");
        }

        $extension->update(['active' => true]);

        $this->publishBuild($code);

        // Run activate hook
        $this->runExtensionMethod($code, 'activate');

        $this->hookService->doAction('extension.activated', $extension);

        return $extension;
    }

    /**
     * Deactivate an extension.
     */
    public function deactivate(string $code): Extension
    {
        $extension = Extension::where('code', $code)->firstOrFail();

        if (! $extension->canDeactivate()) {
            throw new Exception("Extension {$code} cannot be deactivated.");
        }

        $extension->update(['active' => false]);

        // Run deactivate hook
        $this->runExtensionMethod($code, 'deactivate');

        $this->hookService->doAction('extension.deactivated', $extension);

        return $extension;
    }

    /**
     * Run extension lifecycle method.
     */
    protected function runExtensionMethod(string $code, string $method): void
    {
        $discovered = $this->discover()->firstWhere('manifest.code', $code);

        if (! $discovered) {
            return;
        }

        $providerClass = $discovered['manifest']['provider'] ?? null;

        if (! $providerClass) {
            return;
        }

        $this->requireProviderIfNeeded($discovered);

        if (class_exists($providerClass) && method_exists($providerClass, $method)) {
            $provider = new $providerClass(app());
            $provider->{$method}();
        }
    }

    /**
     * Require provider file if the provider class is not autoloadable after the
     * extension's own PSR-4 namespaces are registered.
     *
     * Supports:
     * - manifest.provider_file: explicit relative file path
     * - legacy behavior: derive file path from class name under <path>/src/
     */
    protected function requireProviderIfNeeded(array $discovered): void
    {
        $this->registerAutoload($discovered);

        $providerClass = $discovered['manifest']['provider'] ?? null;
        if (! $providerClass || class_exists($providerClass)) {
            return;
        }

        $providerFile = $discovered['manifest']['provider_file'] ?? null;
        if ($providerFile) {
            $providerPath = rtrim($discovered['path'], '/\\').'/'.ltrim($providerFile, '/\\');
            if (File::exists($providerPath)) {
                require_once $providerPath;
            }

            return;
        }

        // Legacy fallback
        $legacyProviderPath = $discovered['path'].'/src/'.str_replace('\\', '/', $providerClass).'.php';
        if (File::exists($legacyProviderPath)) {
            require_once $legacyProviderPath;
        }
    }

    /**
     * Register the extension's PSR-4 namespaces (composer.json / extension.json `autoload`).
     *
     * @param  array{path: string, manifest: array<string, mixed>}  $discovered
     * @return array<string, list<string>>
     */
    public function registerAutoload(array $discovered): array
    {
        return RuntimeAutoloader::register($discovered['path'], (array) ($discovered['manifest'] ?? []));
    }

    /**
     * Directory that holds filesystem extensions (extension/).
     */
    public function extensionsPath(): string
    {
        return rtrim($this->extensionsPath, '/\\');
    }

    /**
     * Directory of a discovered extension.
     */
    public function path(string $code): ?string
    {
        $discovered = $this->discover()->firstWhere('manifest.code', $code);

        return $discovered['path'] ?? null;
    }

    public function isBundled(string $code): bool
    {
        return ($this->discover()->firstWhere('manifest.code', $code)['source'] ?? null) === 'bundled';
    }

    /**
     * Whether the extension ships its own prebuilt frontend (build/manifest.json).
     */
    public function hasOwnBuild(string $code): bool
    {
        $path = $this->path($code);

        return $path !== null && is_file($path.'/build/manifest.json');
    }

    /**
     * Whether the extension contains Vue pages that need compiling.
     */
    public function hasVuePages(string $code): bool
    {
        $path = $this->path($code);

        if ($path === null) {
            return false;
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            fn (\SplFileInfo $file) => ! ($file->isDir() && in_array($file->getFilename(), ['node_modules', 'vendor', 'build', '.git', '__MACOSX'], true)),
        ));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'vue') {
                return true;
            }
        }

        return false;
    }

    /**
     * Where an extension's prebuilt frontend is served from: public/extension/{code}/build.
     */
    public function publicBuildPath(string $code): string
    {
        return rtrim((string) config('core.extensions_public_path', public_path('extension')), '/\\').'/'.$code.'/build';
    }

    /**
     * Copy extension/{code}/build into public/extension/{code}/build (replacing an older copy).
     */
    public function publishBuild(string $code): bool
    {
        $path = $this->path($code);
        $target = $this->publicBuildPath($code);

        if ($path === null || ! is_file($path.'/build/manifest.json')) {
            if (is_dir($target)) {
                File::deleteDirectory($target);
            }

            return false;
        }

        if (is_dir($target)) {
            File::deleteDirectory($target);
        }

        File::ensureDirectoryExists(dirname($target));

        return File::copyDirectory($path.'/build', $target);
    }

    public function unpublishBuild(string $code): void
    {
        $target = $this->publicBuildPath($code);

        if (is_dir($target)) {
            File::deleteDirectory($target);
        }

        $parent = dirname($target);

        if (is_dir($parent) && (scandir($parent) ?: []) === ['.', '..']) {
            @rmdir($parent);
        }
    }

    /**
     * Republish the build of every discovered extension.
     */
    public function publishBuilds(): void
    {
        foreach ($this->discover() as $item) {
            $code = (string) ($item['manifest']['code'] ?? '');

            if ($code !== '' && (is_file($item['path'].'/build/manifest.json') || is_dir($this->publicBuildPath($code)))) {
                $this->publishBuild($code);
            }
        }
    }

    /**
     * Get all installed extensions.
     */
    public function getInstalled(): Collection
    {
        return Extension::installed()->get();
    }

    /**
     * Get all active extensions.
     */
    public function getActive(): Collection
    {
        return Extension::active()->get();
    }

    /**
     * Register service providers of all active extensions. A failing extension is
     * recorded and skipped so the rest of the site keeps booting.
     */
    public function bootActive(): void
    {
        $active = $this->getActive();

        if ($active->isEmpty()) {
            return;
        }

        $discovered = $this->discover();

        foreach ($active as $extension) {
            try {
                $this->registerProvider($discovered->firstWhere('manifest.code', $extension->code));
            } catch (\Throwable $e) {
                app(BootErrorRegistry::class)->record('extension', $extension->code, $e);
            }
        }
    }

    /**
     * @param  array{path: string, manifest: array<string, mixed>}|null  $discovered
     */
    protected function registerProvider(?array $discovered): void
    {
        if (! $discovered || ! isset($discovered['manifest']['provider'])) {
            return;
        }

        $providerClass = $discovered['manifest']['provider'];

        $this->requireProviderIfNeeded($discovered);

        if (class_exists($providerClass)) {
            app()->register($providerClass);
        }
    }

    /**
     * Update extension configuration.
     */
    public function updateConfig(string $code, array $config): Extension
    {
        $extension = Extension::where('code', $code)->firstOrFail();
        $extension->config = array_merge($extension->config ?? [], $config);
        $extension->save();

        return $extension;
    }
}
