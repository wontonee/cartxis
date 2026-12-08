<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Pipes\UnixPipes;
use Symfony\Component\Process\Pipes\WindowsPipes;

/**
 * Replaces the core-owned paths (cartxis.updates.core_paths) with the ones from
 * an extracted release, the way WordPress replaces wp-admin / wp-includes. Site
 * paths are never read or written. Every core file that is overwritten or
 * removed is first copied to storage/app/updates/backup-{timestamp}/files, and
 * the update is reverted from there when migrate / optimize:clear /
 * cartxis:health fail.
 *
 * Once vendor/ has been replaced only classes that are already loaded and
 * native file functions are used in this process.
 */
class CoreUpdater
{
    protected string $basePath;

    /** @var callable(string): void|null */
    protected $logger = null;

    /**
     * @var array{replaced: list<string>, removed: list<string>, added: list<string>, directories: list<string>}
     */
    protected array $journal = ['replaced' => [], 'removed' => [], 'added' => [], 'directories' => []];

    protected string $backupPath = '';

    public function __construct(protected FreshArtisan $artisan, ?string $basePath = null)
    {
        $this->basePath = rtrim($basePath ?? base_path(), '/\\');
    }

    public function forBasePath(string $basePath): static
    {
        $clone = clone $this;
        $clone->basePath = rtrim($basePath, '/\\');

        return $clone;
    }

    /**
     * @param  callable(string): void|null  $logger
     */
    public function withLogger(?callable $logger): static
    {
        $clone = clone $this;
        $clone->logger = $logger;

        return $clone;
    }

    /**
     * @return array{replaced: list<string>, removed: list<string>, added: list<string>, backup: string, default_theme_installed: bool}
     *
     * @throws \RuntimeException when the release is not usable or the update failed (files are restored)
     */
    public function update(string $releaseRoot): array
    {
        $releaseRoot = rtrim($releaseRoot, '/\\');
        $this->assertRelease($releaseRoot);

        @set_time_limit(0);

        $this->journal = ['replaced' => [], 'removed' => [], 'added' => [], 'directories' => []];
        $this->backupPath = $this->basePath.'/storage/app/updates/backup-'.date('Ymd-His');
        $this->ensureDirectory($this->backupPath.'/files');
        $this->warmUp();

        $this->artisan->run($this->basePath, ['down', '--retry=60']);
        $themeInstalled = false;

        try {
            $this->log('Replacing core files…');

            foreach ($this->corePaths($releaseRoot) as $relative) {
                $this->syncPath($releaseRoot, $relative);
            }

            $themeInstalled = $this->installDefaultThemeIfMissing($releaseRoot);
            $this->writeJournal();
            $this->clearBootstrapCache();

            $this->log('Running migrations…');
            $this->artisan->run($this->basePath, ['migrate', '--force']);

            $this->log('Clearing caches…');
            $this->artisan->run($this->basePath, ['optimize:clear']);

            $this->log('Checking site health…');
            $this->artisan->run($this->basePath, ['cartxis:health']);
        } catch (\Throwable $e) {
            $this->log('Update failed: '.$e->getMessage());
            $this->writeJournal();
            $this->restore();

            throw new \RuntimeException($e->getMessage().' The previous core files were restored from '.$this->relative($this->backupPath).'.', 0, $e);
        } finally {
            $this->bringUp();
        }

        return [
            'replaced' => $this->journal['replaced'],
            'removed' => $this->journal['removed'],
            'added' => $this->journal['added'],
            'backup' => $this->relative($this->backupPath),
            'default_theme_installed' => $themeInstalled,
        ];
    }

    /**
     * Expanded core paths (relative), with `packages/Cartxis/*` resolved to the
     * core package folders present in the site or the release.
     *
     * @return list<string>
     */
    public function corePaths(?string $releaseRoot = null): array
    {
        $paths = [];

        foreach ((array) config('cartxis.updates.core_paths', []) as $path) {
            $path = trim(str_replace('\\', '/', (string) $path), '/');

            if ($path === 'packages/Cartxis/*') {
                $packages = array_unique(array_merge(
                    $this->corePackageFolders($this->basePath),
                    $releaseRoot !== null ? $this->corePackageFolders($releaseRoot) : [],
                ));

                foreach ($packages as $package) {
                    $paths[] = 'packages/Cartxis/'.$package;
                }

                continue;
            }

            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Whether a relative path belongs to core (inside one of the core paths).
     */
    public function isCorePath(string $relative): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');

        foreach ((array) config('cartxis.updates.core_paths', []) as $path) {
            $path = trim(str_replace('\\', '/', (string) $path), '/');

            if ($path === 'packages/Cartxis/*') {
                if (preg_match('#^packages/Cartxis/([^/]+)#', $relative, $match) === 1 && $this->isCorePackage($match[1])) {
                    return true;
                }

                continue;
            }

            if ($relative === $path || str_starts_with($relative, $path.'/')) {
                return true;
            }
        }

        return false;
    }

    protected function assertRelease(string $releaseRoot): void
    {
        $required = ['artisan', 'composer.json', 'vendor/autoload.php', 'public/build/manifest.json', 'packages/Cartxis/Core'];
        $missing = array_values(array_filter($required, fn (string $path) => ! file_exists($releaseRoot.'/'.$path)));

        if ($missing !== []) {
            throw new \RuntimeException('The downloaded package is not a Cartxis shared-hosting release (missing '.implode(', ', $missing).').');
        }
    }

    protected function syncPath(string $releaseRoot, string $relative): void
    {
        $source = $releaseRoot.'/'.$relative;
        $target = $this->basePath.'/'.$relative;

        if (! file_exists($source) && ! is_link($source)) {
            if (str_starts_with($relative, 'packages/Cartxis/') && (file_exists($target) || is_link($target))) {
                $this->removeTree($relative);
            }

            return;
        }

        if (is_file($source)) {
            if (is_dir($target) && ! is_link($target)) {
                $this->removeTree($relative);
            }

            $this->putFile($source, $relative);

            return;
        }

        if (is_file($target) || is_link($target)) {
            $this->removeFile($relative);
        }

        $this->makeDirectory($relative);

        foreach ($this->files($source) as $file) {
            $this->putFile($source.'/'.$file, $relative.'/'.$file);
        }

        foreach ($this->files($target) as $file) {
            if (! file_exists($source.'/'.$file) && ! $this->isKept($relative.'/'.$file)) {
                $this->removeFile($relative.'/'.$file);
            }
        }

        $this->pruneEmptyDirectories($target, $source);
    }

    protected function putFile(string $source, string $relative): void
    {
        $target = $this->basePath.'/'.$relative;

        if ($this->isKept($relative) && file_exists($target)) {
            return;
        }

        if (is_file($target)) {
            if ($this->sameFile($source, $target)) {
                return;
            }

            $this->backup($relative);
            $this->journal['replaced'][] = $relative;
        } else {
            if (is_dir($target) && ! is_link($target)) {
                $this->removeTree($relative);
            }

            $this->journal['added'][] = $relative;
        }

        $this->makeDirectory(dirname($relative));

        if (! @copy($source, $target)) {
            throw new \RuntimeException('Failed to write '.$relative.'.');
        }

        @chmod($target, fileperms($source) & 0777);
    }

    protected function removeFile(string $relative): void
    {
        $target = $this->basePath.'/'.$relative;

        if (! is_link($target) && ! is_file($target)) {
            return;
        }

        if (! is_link($target)) {
            $this->backup($relative);
        }

        $this->journal['removed'][] = $relative;

        if (! @unlink($target)) {
            throw new \RuntimeException('Failed to remove '.$relative.'.');
        }
    }

    protected function removeTree(string $relative): void
    {
        $target = $this->basePath.'/'.$relative;

        if (is_link($target) || is_file($target)) {
            $this->removeFile($relative);

            return;
        }

        foreach ($this->files($target) as $file) {
            if (! $this->isKept($relative.'/'.$file)) {
                $this->removeFile($relative.'/'.$file);
            }
        }

        $this->pruneEmptyDirectories($target, null);
        @rmdir($target);
    }

    protected function backup(string $relative): void
    {
        $destination = $this->backupPath.'/files/'.$relative;

        if (file_exists($destination)) {
            return;
        }

        $this->ensureDirectory(dirname($destination));

        if (! @copy($this->basePath.'/'.$relative, $destination)) {
            throw new \RuntimeException('Failed to back up '.$relative.'.');
        }
    }

    protected function makeDirectory(string $relative): void
    {
        $target = $this->basePath.'/'.$relative;

        if (is_dir($target)) {
            return;
        }

        $missing = [];
        $current = $relative;

        while ($current !== '.' && $current !== '' && ! is_dir($this->basePath.'/'.$current)) {
            $missing[] = $current;
            $current = dirname($current);
        }

        $this->ensureDirectory($target);

        foreach (array_reverse($missing) as $directory) {
            $this->journal['directories'][] = $directory;
        }
    }

    /**
     * Revert the journal: delete added files, put back replaced / removed ones.
     */
    protected function restore(): void
    {
        $this->log('Restoring the previous core files…');

        foreach (array_reverse($this->journal['added']) as $relative) {
            @unlink($this->basePath.'/'.$relative);
        }

        foreach (array_merge($this->journal['replaced'], $this->journal['removed']) as $relative) {
            $backup = $this->backupPath.'/files/'.$relative;

            if (is_file($backup)) {
                $this->ensureDirectory(dirname($this->basePath.'/'.$relative));
                @copy($backup, $this->basePath.'/'.$relative);
            }
        }

        foreach (array_reverse($this->journal['directories']) as $relative) {
            $directory = $this->basePath.'/'.$relative;

            if (is_dir($directory) && (scandir($directory) ?: []) === ['.', '..']) {
                @rmdir($directory);
            }
        }

        $this->clearBootstrapCache();

        try {
            $this->artisan->run($this->basePath, ['optimize:clear']);
        } catch (\Throwable $e) {
            $this->log('optimize:clear after restore failed: '.$e->getMessage());
        }
    }

    protected function bringUp(): void
    {
        try {
            $this->artisan->run($this->basePath, ['up']);
        } catch (\Throwable $e) {
            $down = $this->basePath.'/storage/framework/down';

            if (is_file($down)) {
                @unlink($down);
            }

            $this->log('php artisan up failed ('.$e->getMessage().'); removed storage/framework/down.');
        }
    }

    protected function installDefaultThemeIfMissing(string $releaseRoot): bool
    {
        $relative = trim((string) config('cartxis.updates.bundled_theme_path', 'templates/storefront/general/cartxis-default'), '/');

        if ($relative === '' || ! is_dir($releaseRoot.'/'.$relative) || file_exists($this->basePath.'/'.$relative)) {
            return false;
        }

        $this->log('Installing the bundled default theme…');
        $this->makeDirectory($relative);

        foreach ($this->files($releaseRoot.'/'.$relative) as $file) {
            $this->putFile($releaseRoot.'/'.$relative.'/'.$file, $relative.'/'.$file);
        }

        return true;
    }

    protected function clearBootstrapCache(): void
    {
        foreach (glob($this->basePath.'/bootstrap/cache/*.php') ?: [] as $file) {
            @unlink($file);
        }
    }

    protected function writeJournal(): void
    {
        @file_put_contents($this->backupPath.'/update.json', json_encode($this->journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Load the process classes used after vendor/ is replaced.
     */
    protected function warmUp(): void
    {
        foreach ([
            PendingProcess::class,
            ProcessResult::class,
            \Illuminate\Process\ProcessResult::class,
            ProcessTimedOutException::class,
            \Symfony\Component\Process\Process::class,
            UnixPipes::class,
            WindowsPipes::class,
            \Symfony\Component\Process\Exception\ProcessTimedOutException::class,
            PhpExecutableFinder::class,
            ExecutableFinder::class,
        ] as $class) {
            class_exists($class) || interface_exists($class);
        }

        Process::path($this->basePath);
        $this->artisan->phpBinary();
    }

    /**
     * Relative paths of all files (and symlinks) below a directory.
     *
     * @return list<string>
     */
    protected function files(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && ($file->isFile() || $file->isLink())) {
                $files[] = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($directory))), '/');
            }
        }

        sort($files);

        return $files;
    }

    protected function pruneEmptyDirectories(string $directory, ?string $source): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isDir() || $file->isLink()) {
                continue;
            }

            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($directory))), '/');

            if ($source !== null && is_dir($source.'/'.$relative)) {
                continue;
            }

            if ((scandir($file->getPathname()) ?: []) === ['.', '..']) {
                @rmdir($file->getPathname());
            }
        }
    }

    protected function sameFile(string $a, string $b): bool
    {
        if (is_link($b) || filesize($a) !== filesize($b)) {
            return false;
        }

        return hash_file('xxh128', $a) === hash_file('xxh128', $b);
    }

    protected function isKept(string $relative): bool
    {
        foreach ((array) config('cartxis.updates.core_path_keep', []) as $pattern) {
            if (fnmatch((string) $pattern, $relative)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    protected function corePackageFolders(string $root): array
    {
        $folders = [];

        foreach (glob($root.'/packages/Cartxis/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if ($this->isCorePackage(basename($directory))) {
                $folders[] = basename($directory);
            }
        }

        return $folders;
    }

    protected function isCorePackage(string $name): bool
    {
        $core = array_map('strtolower', (array) config('cartxis.updates.core_packages', []));

        return $name !== '' && in_array(strtolower($name), $core, true);
    }

    protected function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new \RuntimeException('Failed to create '.$this->relative($directory).'.');
        }
    }

    protected function relative(string $path): string
    {
        return ltrim(str_replace('\\', '/', substr($path, strlen($this->basePath))), '/');
    }

    protected function log(string $message): void
    {
        if ($this->logger !== null) {
            ($this->logger)($message);
        }
    }
}
