<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Illuminate\Support\Facades\File;

/**
 * Detects sites a core update would break. A core update replaces only core
 * paths (see cartxis.updates.core_paths), so it is blocked only when site code
 * lives in core-owned files (root composer.json, bootstrap/providers.php,
 * packages/Cartxis) or when an active extension / theme relies on the core
 * bundle for its Vue pages instead of shipping its own build.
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
            $this->extensionsWithoutBuildIssue(),
            $this->themeWithoutBuildIssue(),
            $this->autoloadIssue(),
            $this->providersIssue(),
            $this->packagesIssue(),
        ]));
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function extensionsWithoutBuildIssue(): ?array
    {
        try {
            $codes = Extension::active()->orderBy('code')->pluck('code')->map(fn ($code) => (string) $code)->all();
        } catch (\Throwable) {
            return null;
        }

        $directories = $this->extensionDirectories();
        $missing = [];

        foreach (array_diff($codes, $this->bundledExtensionCodes()) as $code) {
            $directory = $directories[$code] ?? null;

            if ($directory !== null && ! is_file($directory.'/build/manifest.json') && $this->containsVueFile($directory)) {
                $missing[] = $code;
            }
        }

        if ($missing === []) {
            return null;
        }

        return $this->issue(
            'extension_without_build',
            'Active extensions have Vue pages but no prebuilt frontend (build/manifest.json). Their pages are only in the current core bundle, which the update replaces.',
            array_values($missing),
            'Install a release of each extension that ships its build/ folder (or build it as described in docs/EXTENSION_FRONTEND.md), or deactivate the extension, then update.',
        );
    }

    /**
     * @return array{code: string, message: string, items: list<string>, fix: string}|null
     */
    public function themeWithoutBuildIssue(): ?array
    {
        try {
            $active = Theme::active();
        } catch (\Throwable) {
            return null;
        }

        if ($active === null || $active->slug === $this->defaultThemeSlug()) {
            return null;
        }

        $directory = $this->themeDirectory((string) $active->slug, $active->category ? (string) $active->category : null);

        if ($directory === null || is_file($directory.'/build/manifest.json') || ! $this->containsVueFile($directory)) {
            return null;
        }

        return $this->issue(
            'theme_without_build',
            'The active storefront theme has Vue pages but no prebuilt frontend (build/manifest.json). Its pages are only in the current core bundle, which the update replaces.',
            [(string) $active->slug],
            'Install a release of the theme that ships its build/ folder, or switch to the default theme, then update.',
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

    /**
     * @return array<string, string> extension code => directory
     */
    protected function extensionDirectories(): array
    {
        $directories = [];

        foreach (glob($this->path('extension/*/extension.json')) ?: [] as $manifestPath) {
            $manifest = json_decode((string) @file_get_contents($manifestPath), true);
            $code = is_array($manifest) && ! empty($manifest['code']) ? (string) $manifest['code'] : basename(dirname($manifestPath));
            $directories[$code] = dirname($manifestPath);
        }

        return $directories;
    }

    protected function themeDirectory(string $slug, ?string $category): ?string
    {
        if ($category !== null && is_dir($direct = $this->path('templates/storefront/'.$category.'/'.$slug))) {
            return $direct;
        }

        foreach (glob($this->path('templates/storefront/*/'.$slug), GLOB_ONLYDIR) ?: [] as $directory) {
            return $directory;
        }

        return null;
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
            'composer.json has PSR-4 autoload entries that are not part of Cartxis core. The update replaces composer.json and vendor/, so these classes would stop loading.',
            $custom,
            'Move this code into an extension or theme and declare the namespace in its own composer.json (or the `autoload` key of extension.json / theme.json); Cartxis registers it at runtime. Then remove the entries from the root composer.json.',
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
            'bootstrap/providers.php registers providers that are not part of Cartxis core. The update replaces this file.',
            $custom,
            'Register the provider from an extension (the `provider` key in extension.json) or from a theme\'s hooks.php, then remove it from bootstrap/providers.php.',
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
            'Custom packages exist under packages/Cartxis. Their autoload and provider registration would be dropped by the update.',
            $custom,
            'Move each package into extension/{code}/ with an extension.json (or into a theme), then delete it from packages/Cartxis.',
        );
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
