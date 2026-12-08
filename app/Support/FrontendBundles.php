<?php

namespace App\Support;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Models\Theme;
use Illuminate\Support\Facades\Vite;

/**
 * Runtime wiring for prebuilt extension/theme frontends.
 *
 * Core exposes its shared runtime (Vue, Inertia, Pinia, vue-i18n, axios) and SDK
 * modules as ESM entry chunks through an import map. Extensions and themes ship
 * their own Vite build (extension/{code}/build, templates/storefront/{category}/{slug}/build),
 * published under public/, and the browser loads their pages from there.
 */
class FrontendBundles
{
    public const SDK_PREFIX = '@cartxis/sdk/';

    /** @var array<string, mixed>|null */
    protected static ?array $registry = null;

    /** @var array<string, array<string, mixed>> */
    protected static array $manifests = [];

    /**
     * @return array{runtime: array<string, string>, modules: array<string, string>}
     */
    public static function registry(): array
    {
        if (static::$registry === null) {
            $path = resource_path('js/sdk/registry.json');
            $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            static::$registry = [
                'runtime' => (array) ($decoded['runtime'] ?? []),
                'modules' => (array) ($decoded['modules'] ?? []),
            ];
        }

        return static::$registry;
    }

    /**
     * Specifier => source path for every SDK entry.
     *
     * @return array<string, string>
     */
    public static function sdkEntries(): array
    {
        $registry = static::registry();
        $entries = $registry['runtime'];

        foreach ($registry['modules'] as $key => $src) {
            $entries[static::SDK_PREFIX.$key] = $src;
        }

        return $entries;
    }

    /**
     * Import map entries pointing at the core-built SDK chunks.
     *
     * @return array<string, string>
     */
    public static function importMap(): array
    {
        $imports = [];

        foreach (static::sdkEntries() as $specifier => $src) {
            try {
                $imports[$specifier] = Vite::asset($src);
            } catch (\Throwable) {
                // Core bundle predates this SDK entry; bundles importing it fall back to the core globs.
            }
        }

        return $imports;
    }

    /**
     * Stylesheets each SDK module needs. Vite only injects chunk CSS at dynamic-import
     * sites inside the core bundle, so bundles importing an SDK module through the
     * import map must load it themselves. Empty while the dev server is running.
     *
     * @return array<string, list<string>>
     */
    public static function sdkCss(): array
    {
        if (Vite::isRunningHot()) {
            return [];
        }

        $manifest = static::readManifest(public_path('build/manifest.json'));

        if ($manifest === []) {
            return [];
        }

        $css = [];

        foreach (static::sdkEntries() as $specifier => $src) {
            $files = static::collectCss($manifest, $src);

            if ($files !== []) {
                $css[$specifier] = array_map(fn (string $file) => static::publicUrl('build/'.$file), $files);
            }
        }

        return $css;
    }

    /**
     * Shared Inertia prop describing the prebuilt bundles of the active extensions and theme.
     *
     * @return array{extensions: array<string, array<string, mixed>>, theme: array<string, mixed>|null}
     */
    public static function bundles(): array
    {
        return [
            'extensions' => static::extensionBundles(),
            'theme' => static::themeBundle(),
        ];
    }

    /**
     * @return array<string, array{base: string, manifest: string, pages: list<string>}>
     */
    protected static function extensionBundles(): array
    {
        try {
            $codes = Extension::active()->pluck('code')->all();
        } catch (\Throwable) {
            return [];
        }

        $publicRoot = rtrim((string) config('core.extensions_public_path', public_path('extension')), '/\\');
        $bundles = [];

        foreach ($codes as $code) {
            $code = (string) $code;
            $manifestPath = "{$publicRoot}/{$code}/build/manifest.json";
            $manifest = static::readManifest($manifestPath);

            if ($manifest === []) {
                continue;
            }

            $bundles[$code] = [
                'base' => static::publicUrl("extension/{$code}/build").'/',
                'manifest' => static::publicUrl("extension/{$code}/build/manifest.json").'?v='.filemtime($manifestPath),
                'pages' => static::extensionPagePrefixes($code, $manifest),
            ];
        }

        return $bundles;
    }

    /**
     * @return array{slug: string, base: string, manifest: string}|null
     */
    protected static function themeBundle(): ?array
    {
        try {
            $slug = Theme::active()?->slug;
        } catch (\Throwable) {
            return null;
        }

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $manifestPath = public_path("templates/{$slug}/build/manifest.json");

        if (static::readManifest($manifestPath) === []) {
            return null;
        }

        return [
            'slug' => $slug,
            'base' => static::publicUrl("templates/{$slug}/build").'/',
            'manifest' => static::publicUrl("templates/{$slug}/build/manifest.json").'?v='.filemtime($manifestPath),
        ];
    }

    /**
     * Inertia page prefixes served by an extension bundle ("Extensions/{prefix}/..."). Derived from the
     * built pages (src/Resources/js/pages/{prefix}/...); extension.json `frontend.pages_prefix` overrides.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<string>
     */
    protected static function extensionPagePrefixes(string $code, array $manifest): array
    {
        $extensionJson = base_path("extension/{$code}/extension.json");

        if (is_file($extensionJson)) {
            $declared = json_decode((string) file_get_contents($extensionJson), true)['frontend']['pages_prefix'] ?? null;

            if (is_string($declared) && $declared !== '') {
                return [$declared];
            }

            if (is_array($declared) && $declared !== []) {
                return array_values(array_map('strval', $declared));
            }
        }

        $prefixes = [];

        foreach (array_keys($manifest) as $key) {
            if (preg_match('#^src/Resources/js/pages/([^/]+)/#', (string) $key, $match)) {
                $prefixes[$match[1]] = true;
            }
        }

        return array_keys($prefixes);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @param  array<string, bool>  $seen
     * @return list<string>
     */
    protected static function collectCss(array $manifest, string $key, array &$seen = []): array
    {
        if (isset($seen[$key]) || ! isset($manifest[$key])) {
            return [];
        }

        $seen[$key] = true;
        $css = (array) ($manifest[$key]['css'] ?? []);

        foreach ((array) ($manifest[$key]['imports'] ?? []) as $import) {
            $css = array_merge($css, static::collectCss($manifest, (string) $import, $seen));
        }

        return array_values(array_unique($css));
    }

    /**
     * @return array<string, mixed>
     */
    protected static function readManifest(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $cacheKey = $path.'@'.filemtime($path);

        if (! isset(static::$manifests[$cacheKey])) {
            $decoded = json_decode((string) file_get_contents($path), true);
            static::$manifests[$cacheKey] = is_array($decoded) ? $decoded : [];
        }

        return static::$manifests[$cacheKey];
    }

    /**
     * Root-relative URL of a public path, so it works behind any host the store is served from.
     */
    protected static function publicUrl(string $path): string
    {
        return rtrim((string) (parse_url(asset($path), PHP_URL_PATH) ?: '/'.$path), '/');
    }
}
