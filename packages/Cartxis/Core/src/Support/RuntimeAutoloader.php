<?php

declare(strict_types=1);

namespace Cartxis\Core\Support;

use Composer\Autoload\ClassLoader;

/**
 * Registers PSR-4 namespaces of extensions and themes with Composer's class
 * loader at boot, so their code never has to be added to the root composer.json.
 */
class RuntimeAutoloader
{
    /**
     * Read `autoload.psr-4` from the package's composer.json and from its manifest
     * (extension.json / theme.json); paths are relative to the package directory.
     *
     * @param  array<string, mixed>  $manifest
     * @return array<string, list<string>> namespace => absolute directories that were registered
     */
    public static function register(string $packagePath, array $manifest = []): array
    {
        $packagePath = rtrim($packagePath, '/\\');
        $map = [];

        $composerPath = $packagePath.'/composer.json';
        if (is_file($composerPath)) {
            $composer = json_decode((string) file_get_contents($composerPath), true);
            if (is_array($composer)) {
                $map = self::merge($map, (array) ($composer['autoload']['psr-4'] ?? []));
            }
        }

        $map = self::merge($map, (array) ($manifest['autoload']['psr-4'] ?? []));

        if ($map === [] || ($loader = self::loader()) === null) {
            return [];
        }

        $registered = [];

        foreach ($map as $namespace => $paths) {
            $directories = [];

            foreach ($paths as $path) {
                $directory = $packagePath.'/'.trim(str_replace('\\', '/', $path), '/');

                if (is_dir($directory)) {
                    $directories[] = $directory;
                }
            }

            if ($directories === []) {
                continue;
            }

            $loader->addPsr4($namespace, $directories);
            $registered[$namespace] = $directories;
        }

        return $registered;
    }

    /**
     * @param  array<string, list<string>>  $map
     * @param  array<int|string, mixed>  $entries
     * @return array<string, list<string>>
     */
    protected static function merge(array $map, array $entries): array
    {
        foreach ($entries as $namespace => $paths) {
            $namespace = trim((string) $namespace, '\\');

            if ($namespace === '') {
                continue;
            }

            $namespace .= '\\';
            $map[$namespace] = array_values(array_unique(array_merge(
                $map[$namespace] ?? [],
                array_map('strval', (array) $paths),
            )));
        }

        return $map;
    }

    protected static function loader(): ?ClassLoader
    {
        $loaders = ClassLoader::getRegisteredLoaders();
        $vendor = base_path('vendor');

        return $loaders[$vendor] ?? (reset($loaders) ?: null);
    }
}
