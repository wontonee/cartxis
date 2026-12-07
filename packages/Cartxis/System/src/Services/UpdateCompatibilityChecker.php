<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Illuminate\Support\Facades\File;

/**
 * Detects customised sites that a one-click core update would break. The update
 * overlays the whole release zip (only .env, storage/ and extension/ are kept)
 * and ships a freshly built core frontend bundle, so custom extensions, custom
 * themes and site code added to core files would be overwritten or stop loading.
 */
class UpdateCompatibilityChecker
{
    protected string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? base_path(), DIRECTORY_SEPARATOR);
    }

    /**
     * @return list<array{code: string, message: string, items: list<string>, fix: string}>
     */
    public function issues(): array
    {
        return array_values(array_filter([
            $this->extensionsIssue(),
            $this->themeIssue(),
            $this->autoloadIssue(),
            $this->providersIssue(),
            $this->packagesIssue(),
        ]));
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function extensionsIssue(): ?array
    {
        try {
            $codes = Extension::active()->orderBy('code')->pluck('code')->map(fn ($code) => (string) $code)->all();
        } catch (\Throwable) {
            return null;
        }

        $custom = array_values(array_diff($codes, $this->bundledExtensionCodes()));

        if ($custom === []) {
            return null;
        }

        return $this->issue(
            'custom_extensions',
            'Active extensions that are not shipped with Cartxis core are installed. Their admin and storefront pages are compiled into the current frontend bundle, which a one-click update replaces.',
            $custom,
            'Update manually: download the release, keep extension/ as it is, run composer install and npm run build, then php artisan migrate. Alternatively deactivate these extensions before using one-click update.',
        );
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function themeIssue(): ?array
    {
        $default = $this->defaultThemeSlug();
        $items = [];

        try {
            $active = Theme::active();
        } catch (\Throwable) {
            $active = null;
        }

        if ($active !== null && $active->slug !== $default) {
            $items[] = 'Active theme: '.$active->slug;
        }

        foreach (glob($this->path('templates/storefront/*/*'), GLOB_ONLYDIR) ?: [] as $directory) {
            if (basename($directory) === $default || ! $this->containsVueFile($directory)) {
                continue;
            }

            $relative = 'templates/storefront/'.basename(dirname($directory)).'/'.basename($directory);

            if (! in_array('Active theme: '.basename($directory), $items, true)) {
                $items[] = 'Custom theme with Vue pages: '.$relative;
            }
        }

        if ($items === []) {
            return null;
        }

        return $this->issue(
            'custom_theme',
            'A custom storefront theme is active or installed. Its Vue pages are compiled into the current frontend bundle, which a one-click update replaces.',
            $items,
            'Update manually: download the release, keep your theme folder under templates/storefront/, run composer install and npm run build, then php artisan migrate. Keep theme changes in your own theme folder; never edit cartxis-default or other core files.',
        );
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function autoloadIssue(): ?array
    {
        $composerPath = $this->path('composer.json');

        if (! is_file($composerPath)) {
            return null;
        }

        try {
            $composer = json_decode((string) file_get_contents($composerPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return $this->issue('custom_autoload', 'composer.json could not be parsed.', ['composer.json'], 'Fix the JSON syntax in composer.json.');
        }

        $custom = [];

        foreach ((array) ($composer['autoload']['psr-4'] ?? []) as $namespace => $paths) {
            $paths = array_map('strval', (array) $paths);
            $corePaths = array_filter($paths, fn (string $path) => $this->isCorePath($path));

            if (! $this->isCoreNamespace((string) $namespace) || count($corePaths) !== count($paths)) {
                $custom[] = $namespace.' => '.implode(', ', $paths);
            }
        }

        if ($custom === []) {
            return null;
        }

        return $this->issue(
            'custom_autoload',
            'composer.json has PSR-4 autoload entries that are not part of Cartxis core. A one-click update replaces composer.json and vendor/, so these classes would stop loading.',
            $custom,
            'Move this code into an extension (extension/{code}/ with an extension.json) or a theme, then remove the entries from the root composer.json. Never edit core files.',
        );
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function providersIssue(): ?array
    {
        $providersPath = $this->path('bootstrap/providers.php');

        if (! is_file($providersPath)) {
            return null;
        }

        try {
            $providers = (static fn (string $file) => require $file)($providersPath);
        } catch (\Throwable) {
            return $this->issue('custom_providers', 'bootstrap/providers.php could not be read.', ['bootstrap/providers.php'], 'Fix the PHP syntax in bootstrap/providers.php.');
        }

        $core = array_map(
            fn ($class) => ltrim((string) $class, '\\'),
            (array) config('cartxis.updates.core_providers', []),
        );

        $custom = array_values(array_filter(
            array_map(fn ($class) => ltrim((string) $class, '\\'), is_array($providers) ? $providers : []),
            fn (string $class) => ! in_array($class, $core, true),
        ));

        if ($custom === []) {
            return null;
        }

        return $this->issue(
            'custom_providers',
            'bootstrap/providers.php registers providers that are not part of Cartxis core. A one-click update replaces this file.',
            $custom,
            'Register the provider from an extension (the `provider` key in extension.json) or from a theme\'s hooks.php, then remove it from bootstrap/providers.php. Never edit core files.',
        );
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function packagesIssue(): ?array
    {
        $root = $this->path('packages/Cartxis');

        if (! is_dir($root)) {
            return null;
        }

        $custom = [];

        foreach (File::directories($root) as $packagePath) {
            if (! $this->isCorePackage(basename($packagePath))) {
                $custom[] = 'packages/Cartxis/'.basename($packagePath);
            }
        }

        if ($custom === []) {
            return null;
        }

        return $this->issue(
            'custom_packages',
            'Custom packages exist under packages/Cartxis. Their autoload and provider registration would be dropped by a one-click update.',
            $custom,
            'Move each package into extension/{code}/ with an extension.json (or into a theme), then delete it from packages/Cartxis. Never edit core files.',
        );
    }

    /**
     * Extensions shipped inside core packages (e.g. bundled payment gateways) are part of the release.
     *
     * @return list<string>
     */
    protected function bundledExtensionCodes(): array
    {
        $codes = [];

        foreach (glob($this->path('packages/Cartxis/*/extension.json')) ?: [] as $manifestPath) {
            if (! $this->isCorePackage(basename(dirname($manifestPath)))) {
                continue;
            }

            $manifest = json_decode((string) @file_get_contents($manifestPath), true);

            if (is_array($manifest) && ! empty($manifest['code'])) {
                $codes[] = (string) $manifest['code'];
            }
        }

        return $codes;
    }

    protected function isCoreNamespace(string $namespace): bool
    {
        if (str_starts_with($namespace, 'App\\') || str_starts_with($namespace, 'Database\\')) {
            return true;
        }

        $parts = explode('\\', $namespace);

        return $parts[0] === 'Cartxis' && isset($parts[1]) && $this->isCorePackage($parts[1]);
    }

    protected function isCorePath(string $path): bool
    {
        $path = ltrim(str_replace('\\', '/', $path), './');

        if (str_starts_with($path, 'app/') || str_starts_with($path, 'database/')) {
            return true;
        }

        if (! str_starts_with($path, 'packages/Cartxis/')) {
            return false;
        }

        $package = explode('/', substr($path, strlen('packages/Cartxis/')))[0];

        return $this->isCorePackage($package);
    }

    protected function isCorePackage(string $name): bool
    {
        $core = array_map('strtolower', (array) config('cartxis.updates.core_packages', []));

        return $name !== '' && in_array(strtolower($name), $core, true);
    }

    protected function containsVueFile(string $directory): bool
    {
        try {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                fn (\SplFileInfo $file) => ! ($file->isDir() && in_array($file->getFilename(), ['node_modules', 'vendor', 'build', '.git', '__MACOSX'], true)),
            ));

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'vue') {
                    return true;
                }
            }
        } catch (\Throwable) {
            return true;
        }

        return false;
    }

    protected function defaultThemeSlug(): string
    {
        return (string) config('theme.default', 'cartxis-default');
    }

    protected function path(string $relative): string
    {
        return $this->basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * @param  list<string>  $items
     * @return array{code: string, message: string, items: list<string>, fix: string}
     */
    protected function issue(string $code, string $message, array $items, string $fix): array
    {
        return ['code' => $code, 'message' => $message, 'items' => $items, 'fix' => $fix];
    }
}
