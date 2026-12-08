<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Services\RemoteUpdateClient;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use ZipArchive;

class UpdateService
{
    public const COMPATIBILITY_BLOCKED_MESSAGE = 'Core update is blocked: this site keeps code in core-owned files or has an extension/theme without its own prebuilt frontend. Fix the items listed below, then update.';

    public function __construct(
        protected RemoteUpdateClient $client,
        protected BackupService $backups,
        protected UpdateCompatibilityChecker $compatibility,
        protected CoreUpdater $updater,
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
     * Apply the latest available update: replace the core paths from the release
     * zip, run migrations and a health check, and revert the files on failure.
     *
     * $ignoreCompatibility is reserved for `cartxis:update --force-unsafe`; the admin UI never passes it.
     *
     * @return array{success: bool, message: string, version: string|null, dry_run: bool, changes?: array{replaced: list<string>, removed: list<string>, added_count: int, backup: string}}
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
            $this->log('Dry-run OK — would download '.$downloadUrl.' and replace the core files with '.$targetVersion);

            return [
                'success' => true,
                'message' => 'Dry-run passed. Would update from '.$status['current'].' to '.$targetVersion.' via '.($latest['source'] ?? 'unknown').' by replacing only the core paths ('.implode(', ', $this->updater->corePaths()).').',
                'version' => $targetVersion,
                'dry_run' => true,
            ];
        }

        $zipPath = null;
        $extracted = null;

        try {
            $this->log('Starting update from '.$status['current'].' to '.$targetVersion);

            if (! $skipBackup) {
                $this->log('Backing up the database…');
                try {
                    $this->backups->createBackup('only-db');
                } catch (\Throwable $e) {
                    $this->log('Backup warning: '.$e->getMessage());
                }
            }

            $this->log('Downloading package…');
            $downloaded = $this->client->download($downloadUrl, is_string($sha256) ? $sha256 : null);
            $zipPath = $downloaded['path'];

            $this->log('Extracting package…');
            $extracted = $this->extractRelease($zipPath);

            $result = $this->updater
                ->withLogger(fn (string $message) => $this->log($message))
                ->update($extracted['root']);

            $changes = [
                'replaced' => $this->siteFacing($result['replaced']),
                'removed' => $this->siteFacing($result['removed']),
                'added_count' => count($result['added']),
                'backup' => $result['backup'],
            ];

            $this->logChanges($changes, count($result['replaced']), count($result['removed']));
            $this->rememberLastResult($status['current'], $targetVersion, $changes);
            $this->client->clearCache();
            $this->log('Update to '.$targetVersion.' completed.');

            return [
                'success' => true,
                'message' => 'Updated successfully to '.$targetVersion.'. '.count($result['replaced']).' core files were replaced and '.count($result['removed']).' removed; copies are saved in '.$result['backup'].'.',
                'version' => $targetVersion,
                'dry_run' => false,
                'changes' => $changes,
            ];
        } catch (\Throwable $e) {
            $this->log('Update failed: '.$e->getMessage());

            return [
                'success' => false,
                'message' => 'Update failed: '.$e->getMessage().' Details: storage/logs/cartxis-update.log.',
                'version' => $targetVersion,
                'dry_run' => false,
            ];
        } finally {
            if ($zipPath && is_file($zipPath)) {
                @unlink($zipPath);
            }
            if ($extracted && is_dir($extracted['directory'])) {
                File::deleteDirectory($extracted['directory']);
            }
        }
    }

    /**
     * Whether a relative path is site-owned (never written by a core update).
     */
    public function shouldPreserve(string $relativePath): bool
    {
        return ! $this->updater->isCorePath($relativePath);
    }

    /**
     * Result of the last successful core update (shown on the Updates page).
     *
     * @return array<string, mixed>|null
     */
    public function lastResult(): ?array
    {
        $path = storage_path('app/updates/last-update.json');

        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{directory: string, root: string}
     */
    public function extractRelease(string $zipPath): array
    {
        $dest = storage_path('app/updates/extract-'.uniqid());
        File::ensureDirectoryExists($dest);

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            File::deleteDirectory($dest);

            throw new \RuntimeException('Unable to open update zip archive.');
        }

        $zip->extractTo($dest);
        $zip->close();

        return ['directory' => $dest, 'root' => $this->resolvePackageRoot($dest)];
    }

    protected function resolvePackageRoot(string $extracted): string
    {
        $entries = array_values(array_filter(scandir($extracted) ?: [], fn ($e) => $e !== '.' && $e !== '..' && $e !== '__MACOSX'));

        if (count($entries) === 1 && is_dir($extracted.DIRECTORY_SEPARATOR.$entries[0])) {
            return $extracted.DIRECTORY_SEPARATOR.$entries[0];
        }

        return $extracted;
    }

    /**
     * Files a merchant may have edited (vendor/ and the compiled bundle are left out of the list).
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    protected function siteFacing(array $paths): array
    {
        return array_values(array_filter(
            $paths,
            fn (string $path) => ! str_starts_with($path, 'vendor/') && ! str_starts_with($path, 'public/build/'),
        ));
    }

    /**
     * @param  array{replaced: list<string>, removed: list<string>, added_count: int, backup: string}  $changes
     */
    protected function logChanges(array $changes, int $replacedTotal, int $removedTotal): void
    {
        $this->log($replacedTotal.' core files replaced, '.$removedTotal.' removed, '.$changes['added_count'].' added. Copies of every replaced or removed file: '.$changes['backup'].'/files');

        if ($changes['replaced'] !== []) {
            $this->log('Core files that differed from the release were replaced (vendor/ and public/build/ not listed):'.PHP_EOL.'  '.implode(PHP_EOL.'  ', $changes['replaced']));
        }

        if ($changes['removed'] !== []) {
            $this->log('Core files no longer in the release were removed:'.PHP_EOL.'  '.implode(PHP_EOL.'  ', $changes['removed']));
        }
    }

    /**
     * @param  array{replaced: list<string>, removed: list<string>, added_count: int, backup: string}  $changes
     */
    protected function rememberLastResult(string $from, string $to, array $changes): void
    {
        $path = storage_path('app/updates/last-update.json');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode([
            'from' => $from,
            'to' => $to,
            'at' => now()->toDateTimeString(),
        ] + $changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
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
