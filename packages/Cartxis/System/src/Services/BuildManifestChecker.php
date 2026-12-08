<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;

/**
 * Verifies that public/build/manifest.json exists and that the active storefront
 * theme and active filesystem extensions have compiled pages: either their own
 * published build (public/templates/{slug}/build, public/extension/{code}/build)
 * or entries in the core manifest.
 */
class BuildManifestChecker
{
    protected string $basePath;

    public function __construct(?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? base_path(), '/\\');
    }

    /**
     * @return list<string>
     */
    public function issues(): array
    {
        $manifestPath = $this->basePath.'/public/build/manifest.json';

        if (! is_file($manifestPath)) {
            return ['public/build/manifest.json is missing. Run npm run build.'];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);

        if (! is_array($manifest)) {
            return ['public/build/manifest.json could not be parsed.'];
        }

        $keys = array_keys($manifest);
        $issues = [];

        $themeDir = $this->activeThemeDirectory();
        if ($themeDir !== null) {
            $slug = basename($themeDir);

            if (is_file($this->basePath.'/'.$themeDir.'/build/manifest.json')) {
                if (! is_file($this->basePath.'/public/templates/'.$slug.'/build/manifest.json')) {
                    $issues[] = 'Active theme build is not published to public/templates/'.$slug.'/build. Re-activate the theme.';
                }
            } elseif ($this->hasVueFiles($this->basePath.'/'.$themeDir.'/resources/views') && ! $this->hasKeyUnder($keys, $themeDir.'/')) {
                $issues[] = 'Active theme pages ('.$themeDir.') are not in public/build/manifest.json.';
            }
        }

        foreach ($this->activeExtensionDirectories() as $code => $directory) {
            if (is_file($this->basePath.'/'.$directory.'/build/manifest.json')) {
                if (! is_file($this->basePath.'/public/extension/'.$code.'/build/manifest.json')) {
                    $issues[] = 'Extension "'.$code.'" build is not published to public/extension/'.$code.'/build. Run php artisan cartxis:extensions:sync.';
                }
            } elseif ($this->hasVueFiles($this->basePath.'/'.$directory.'/src/Resources/js/pages') && ! $this->hasKeyUnder($keys, $directory.'/')) {
                $issues[] = 'Extension "'.$code.'" pages ('.$directory.') are not in public/build/manifest.json.';
            }
        }

        return $issues;
    }

    protected function activeThemeDirectory(): ?string
    {
        try {
            $slug = Theme::active()?->slug;
        } catch (\Throwable) {
            return null;
        }

        if (! $slug) {
            return null;
        }

        foreach (glob($this->basePath.'/templates/storefront/*/'.$slug, GLOB_ONLYDIR) ?: [] as $path) {
            return 'templates/storefront/'.basename(dirname($path)).'/'.$slug;
        }

        return null;
    }

    /**
     * @return array<string, string> extension code => relative directory
     */
    protected function activeExtensionDirectories(): array
    {
        try {
            $active = Extension::active()->pluck('code')->map(fn ($code) => (string) $code)->all();
        } catch (\Throwable) {
            return [];
        }

        $directories = [];

        foreach (glob($this->basePath.'/extension/*/extension.json') ?: [] as $manifestPath) {
            $manifest = json_decode((string) @file_get_contents($manifestPath), true);
            $code = is_array($manifest) ? (string) ($manifest['code'] ?? '') : '';

            if ($code !== '' && in_array($code, $active, true)) {
                $directories[$code] = 'extension/'.basename(dirname($manifestPath));
            }
        }

        return $directories;
    }

    /**
     * @param  list<string>  $keys
     */
    protected function hasKeyUnder(array $keys, string $prefix): bool
    {
        foreach ($keys as $key) {
            if (str_starts_with((string) $key, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function hasVueFiles(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'vue') {
                return true;
            }
        }

        return false;
    }
}
