<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Services\RemoteUpdateClient;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use ZipArchive;

class UpdateService
{
    public const COMPATIBILITY_BLOCKED_MESSAGE = 'One-click update is blocked: this store has custom code (a custom extension or theme, or code added to core files) that the update would overwrite or break. Update manually, or fix the items listed below first.';

    public function __construct(
        protected RemoteUpdateClient $client,
        protected BackupService $backups,
        protected UpdateCompatibilityChecker $compatibility,
    ) {}

    public function currentVersion(): string
    {
        $composerPath = base_path('composer.json');
        if (is_file($composerPath)) {
            try {
                $decoded = json_decode((string) File::get($composerPath), true, 512, JSON_THROW_ON_ERROR);
                if (! empty($decoded['version'])) {
                    return ltrim((string) $decoded['version'], 'v');
                }
            } catch (\Throwable) {
                // fall through
            }
        }

        return ltrim((string) config('app.version', '0.0.0'), 'v');
    }

    /**
     * @return array{
     *     current: string,
     *     latest: array<string, mixed>|null,
     *     update_available: bool,
     *     blocked_reason: string|null,
     *     preflight: array<string, mixed>,
     *     compatibility: array{safe: bool, blocked: bool, issues: list<array{code: string, message: string, items: list<string>, fix: string}>}
     * }
     */
    public function check(bool $bustCache = false, bool $ignoreCompatibility = false): array
    {
        if ($bustCache) {
            $this->client->clearCache();
        }

        $current = $this->currentVersion();
        $latest = $this->client->fetchLatest($current);
        $preflight = $this->preflight();
        $issues = $this->compatibility->issues();

        $updateAvailable = false;
        $blockedReason = null;

        if ($latest !== null && ! empty($latest['version'])) {
            $updateAvailable = version_compare($latest['version'], $current, '>');
            if ($updateAvailable && ! empty($latest['min_php']) && version_compare(PHP_VERSION, (string) $latest['min_php'], '<')) {
                $blockedReason = 'This update requires PHP '.$latest['min_php'].' or higher (running '.PHP_VERSION.').';
            }
            if ($updateAvailable && empty($latest['download_url'])) {
                $blockedReason = 'A newer version is available but no downloadable package was found. Check GitHub Releases for the shared-hosting zip.';
            }
        }

        if ($updateAvailable && $blockedReason === null && ! ($preflight['ok'] ?? false)) {
            $blockedReason = $preflight['message'] ?? 'Preflight checks failed.';
        }

        if ($updateAvailable && $blockedReason === null && $issues !== [] && ! $ignoreCompatibility) {
            $blockedReason = self::COMPATIBILITY_BLOCKED_MESSAGE;
        }

        return [
            'current' => $current,
            'latest' => $latest,
            'update_available' => $updateAvailable,
            'blocked_reason' => $blockedReason,
            'preflight' => $preflight,
            'compatibility' => [
                'safe' => $issues === [],
                'blocked' => $issues !== [],
                'issues' => $issues,
            ],
        ];
    }

    /**
     * @return array{ok: bool, message: string, checks: array<string, bool|string>}
     */
    public function preflight(): array
    {
        $checks = [
            'ziparchive' => class_exists(ZipArchive::class),
            'base_writable' => $this->canWriteProbe(base_path()),
            'storage_writable' => $this->canWriteProbe(storage_path('app')),
            'disk_free_mb' => (string) round((float) (@disk_free_space(base_path()) ?: 0) / 1024 / 1024, 1),
        ];

        $ok = $checks['ziparchive'] && $checks['base_writable'] && $checks['storage_writable'];
        $message = $ok
            ? 'Ready to update.'
            : 'Cannot apply updates: need ZipArchive and write access to the application root and storage/.';

        if ($ok && is_numeric($checks['disk_free_mb']) && (float) $checks['disk_free_mb'] < 100) {
            $ok = false;
            $message = 'Less than 100 MB free disk space; free space before updating.';
        }

        return [
            'ok' => $ok,
            'message' => $message,
            'checks' => $checks,
        ];
    }

    /**
     * Some hosts report the root directory as non-writable even when creating
     * files beside composer.json works — probe with a real write.
     */
    protected function canWriteProbe(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        $probe = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'.cartxis-write-probe-'.uniqid('', true);
        $written = @file_put_contents($probe, 'ok');
        if ($written === false) {
            return false;
        }

        @unlink($probe);

        return true;
    }

    /**
     * Apply the latest available update (or a specific download URL from check).
     *
     * $ignoreCompatibility is reserved for `cartxis:update --force-unsafe`; the admin UI never passes it.
     *
     * @return array{success: bool, message: string, version: string|null, dry_run: bool}
     */
    public function apply(bool $dryRun = false, bool $skipBackup = false, bool $ignoreCompatibility = false): array
    {
        $status = $this->check(true, $ignoreCompatibility);

        if (! $status['update_available']) {
            return [
                'success' => false,
                'message' => 'No update available. Already on '.$status['current'].'.',
                'version' => $status['current'],
                'dry_run' => $dryRun,
            ];
        }

        if ($status['blocked_reason']) {
            return [
                'success' => false,
                'message' => $status['blocked_reason'],
                'version' => $status['latest']['version'] ?? null,
                'dry_run' => $dryRun,
            ];
        }

        $latest = $status['latest'];
        $downloadUrl = (string) ($latest['download_url'] ?? '');
        $targetVersion = (string) ($latest['version'] ?? '');
        $sha256 = $latest['sha256'] ?? null;

        if ($ignoreCompatibility && ! $status['compatibility']['safe']) {
            $this->log('Compatibility checks overridden (--force-unsafe): '.implode(', ', array_column($status['compatibility']['issues'], 'code')));
        }

        if ($dryRun) {
            $this->log('Dry-run OK — would download '.$downloadUrl.' and upgrade to '.$targetVersion);

            return [
                'success' => true,
                'message' => 'Dry-run passed. Would update from '.$status['current'].' to '.$targetVersion.' via '.($latest['source'] ?? 'unknown').'.',
                'version' => $targetVersion,
                'dry_run' => true,
            ];
        }

        $zipPath = null;
        $extractRoot = null;
        $wentDown = false;

        try {
            $this->log('Starting update to '.$targetVersion);

            if (! $skipBackup) {
                $this->log('Creating backup…');
                try {
                    $this->backups->createBackup('only-files');
                } catch (\Throwable $e) {
                    $this->log('Backup warning: '.$e->getMessage());
                }
            }

            Artisan::call('down', ['--retry' => 60]);
            $wentDown = true;

            $this->log('Downloading package…');
            $downloaded = $this->client->download($downloadUrl, is_string($sha256) ? $sha256 : null);
            $zipPath = $downloaded['path'];

            $this->log('Extracting overlay…');
            $extractRoot = $this->extractZip($zipPath);
            $this->overlayFrom($extractRoot);

            $this->log('Running migrations…');
            Artisan::call('migrate', ['--force' => true]);

            $this->log('Clearing caches…');
            Artisan::call('optimize:clear');

            Artisan::call('up');
            $wentDown = false;

            $this->client->clearCache();
            $this->log('Update to '.$targetVersion.' completed.');

            return [
                'success' => true,
                'message' => 'Updated successfully to '.$targetVersion.'.',
                'version' => $targetVersion,
                'dry_run' => false,
            ];
        } catch (\Throwable $e) {
            $this->log('Update failed: '.$e->getMessage());

            if ($wentDown) {
                // Leave maintenance mode on so merchants can recover safely,
                // but attempt up so the admin is not permanently locked out.
                try {
                    Artisan::call('up');
                } catch (\Throwable) {
                    // ignore
                }
            }

            return [
                'success' => false,
                'message' => 'Update failed: '.$e->getMessage().' Check storage/logs/cartxis-update.log and restore from Backup if needed.',
                'version' => $targetVersion,
                'dry_run' => false,
            ];
        } finally {
            if ($zipPath && is_file($zipPath)) {
                @unlink($zipPath);
            }
            if ($extractRoot && is_dir($extractRoot)) {
                File::deleteDirectory($extractRoot);
            }
        }
    }

    /**
     * Whether a relative path from the zip should be skipped.
     */
    public function shouldPreserve(string $relativePath): bool
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');
        $preserve = config('cartxis.updates.preserve', ['.env', 'storage', 'extension']);

        foreach ($preserve as $prefix) {
            $prefix = trim((string) $prefix, '/');
            if ($relativePath === $prefix || str_starts_with($relativePath, $prefix.'/')) {
                return true;
            }
        }

        // Never overlay VCS / local deps from the package.
        foreach (['.git', 'node_modules'] as $skip) {
            if ($relativePath === $skip || str_starts_with($relativePath, $skip.'/')) {
                return true;
            }
        }

        return false;
    }

    protected function extractZip(string $zipPath): string
    {
        $dest = storage_path('app/updates/extract-'.uniqid());
        File::ensureDirectoryExists($dest);

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Unable to open update zip archive.');
        }

        $zip->extractTo($dest);
        $zip->close();

        return $this->resolvePackageRoot($dest);
    }

    protected function resolvePackageRoot(string $extracted): string
    {
        $entries = array_values(array_filter(scandir($extracted) ?: [], fn ($e) => $e !== '.' && $e !== '..'));

        if (count($entries) === 1 && is_dir($extracted.DIRECTORY_SEPARATOR.$entries[0])) {
            return $extracted.DIRECTORY_SEPARATOR.$entries[0];
        }

        return $extracted;
    }

    protected function overlayFrom(string $packageRoot): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($packageRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($packageRoot))), '/');
            if ($relative === '' || $this->shouldPreserve($relative)) {
                continue;
            }

            $target = base_path($relative);

            if ($file->isDir()) {
                File::ensureDirectoryExists($target);

                continue;
            }

            File::ensureDirectoryExists(dirname($target));
            if (! @copy($file->getPathname(), $target)) {
                throw new \RuntimeException('Failed to write '.$relative);
            }
        }
    }

    protected function log(string $message): void
    {
        $line = '['.now()->toDateTimeString().'] '.$message;
        Log::channel('single')->info('[cartxis-update] '.$message);

        $logFile = storage_path('logs/cartxis-update.log');
        File::ensureDirectoryExists(dirname($logFile));
        File::append($logFile, $line.PHP_EOL);
    }
}
