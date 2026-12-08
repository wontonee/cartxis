<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Cartxis\Core\Models\Extension;
use Cartxis\Core\Services\ExtensionService;
use Cartxis\Core\Services\RemoteUpdateClient;
use Cartxis\Core\Services\SettingService;
use Cartxis\System\Support\VersionConstraint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use ZipArchive;

/**
 * Installs and updates individual extensions (WordPress plugin style): each
 * extension lives in extension/{code}/, ships its own build/, and is replaced
 * as a whole folder. Core files are never touched.
 */
class ExtensionPackageService
{
    public const CATALOG_CACHE_KEY = 'cartxis.extensions.catalog';

    protected const FEED_CACHE_PREFIX = 'cartxis.extensions.feed.';

    public function __construct(
        protected RemoteUpdateClient $client,
        protected SettingService $settings,
        protected FreshArtisan $artisan,
        protected UpdateService $core,
    ) {}

    /**
     * Installed filesystem extensions with their latest available version.
     *
     * @return list<array<string, mixed>>
     */
    public function updates(): array
    {
        $catalog = collect($this->catalog()['items'])->keyBy('code');
        $rows = [];

        foreach ($this->extensions()->discover() as $item) {
            if (($item['source'] ?? null) !== 'filesystem') {
                continue;
            }

            $manifest = (array) $item['manifest'];
            $code = (string) $manifest['code'];
            $installed = (string) $manifest['version'];
            $record = Extension::where('code', $code)->first();
            $remote = null;
            $source = null;

            if (! empty($manifest['update_url']) && is_string($manifest['update_url'])) {
                $remote = $this->feed($code, $manifest['update_url']);
                $source = $remote !== null ? 'update_url' : null;
            }

            if ($remote === null && $catalog->has($code)) {
                $remote = $catalog->get($code);
                $source = 'catalog';
            }

            $latest = $remote['version'] ?? null;
            $minCartxis = $remote['min_cartxis'] ?? null;

            $rows[] = [
                'code' => $code,
                'name' => (string) ($manifest['name'] ?? $code),
                'installed_version' => $installed,
                'latest_version' => $latest,
                'update_available' => $latest !== null && version_compare((string) $latest, $installed, '>') && ! empty($remote['download_url']),
                'compatible' => $minCartxis === null || version_compare($this->core->currentVersion(), (string) $minCartxis, '>='),
                'min_cartxis' => $minCartxis,
                'changelog_url' => $remote['changelog_url'] ?? null,
                'commercial' => (bool) ($remote['commercial'] ?? ($manifest['commercial'] ?? false)),
                'has_license' => $this->licenseKey($code) !== null,
                'installed' => (bool) ($record?->installed),
                'active' => (bool) ($record?->active),
                'has_own_build' => is_file($item['path'].'/build/manifest.json'),
                'source' => $source,
            ];
        }

        usort($rows, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * Extensions available from the catalog.
     *
     * @return array{items: list<array<string, mixed>>, error: string|null}
     */
    public function catalog(bool $bustCache = false): array
    {
        if ($bustCache) {
            Cache::forget(self::CATALOG_CACHE_KEY);
        }

        $cached = Cache::get(self::CATALOG_CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        $url = trim((string) config('cartxis.extensions.catalog_url', '')) ?: $this->client->apiUrl('extensions');
        $json = $this->client->getJson($url);

        if ($json === null) {
            $result = ['items' => [], 'error' => 'The extension catalog could not be reached. Try again later, or install an extension from a zip file.'];
            Cache::put(self::CATALOG_CACHE_KEY, $result, now()->addMinutes(10));

            return $result;
        }

        $entries = $json['data'] ?? $json['extensions'] ?? $json;
        $items = [];

        foreach (is_array($entries) ? $entries : [] as $entry) {
            if (! is_array($entry) || empty($entry['code']) || ! $this->isValidCode((string) $entry['code'])) {
                continue;
            }

            $items[] = [
                'code' => (string) $entry['code'],
                'name' => (string) ($entry['name'] ?? $entry['code']),
                'description' => isset($entry['description']) ? (string) $entry['description'] : null,
                'version' => isset($entry['version']) ? (string) $entry['version'] : null,
                'download_url' => isset($entry['download_url']) ? (string) $entry['download_url'] : null,
                'sha256' => isset($entry['sha256']) ? (string) $entry['sha256'] : null,
                'min_cartxis' => isset($entry['min_cartxis']) ? (string) $entry['min_cartxis'] : null,
                'commercial' => (bool) ($entry['commercial'] ?? false),
                'homepage' => isset($entry['homepage']) ? (string) $entry['homepage'] : null,
                'changelog_url' => isset($entry['changelog_url']) ? (string) $entry['changelog_url'] : null,
            ];
        }

        $result = ['items' => $items, 'error' => null];
        Cache::put(self::CATALOG_CACHE_KEY, $result, now()->addMinutes(max(1, (int) config('cartxis.extensions.cache_minutes', 360))));

        return $result;
    }

    /**
     * Catalog entries that are not present in extension/ yet.
     *
     * @return list<array<string, mixed>>
     */
    public function available(): array
    {
        $present = $this->extensions()->discover()->pluck('manifest.code')->map(fn ($code) => (string) $code)->all();

        return array_values(array_map(
            fn (array $entry) => $entry + [
                'compatible' => $entry['min_cartxis'] === null || version_compare($this->core->currentVersion(), $entry['min_cartxis'], '>='),
                'has_license' => $this->licenseKey($entry['code']) !== null,
            ],
            array_filter($this->catalog()['items'], fn (array $entry) => ! in_array($entry['code'], $present, true)),
        ));
    }

    public function clearCache(): void
    {
        Cache::forget(self::CATALOG_CACHE_KEY);

        foreach ($this->extensions()->discover() as $item) {
            Cache::forget(self::FEED_CACHE_PREFIX.($item['manifest']['code'] ?? ''));
        }
    }

    /**
     * Install from a catalog code, an http(s) URL or a local zip path.
     *
     * @return array{code: string, name: string, version: string, activated: bool, warning: string|null}
     */
    public function install(string $source, bool $activate = false, ?string $licenseKey = null): array
    {
        $source = trim($source);

        if (is_file($source)) {
            return $this->installZip($source, null, $activate);
        }

        $expectedCode = null;
        $sha256 = null;
        $url = $source;

        if (! preg_match('#^https?://#i', $source)) {
            $entry = collect($this->catalog()['items'])->firstWhere('code', $source);

            if ($entry === null || empty($entry['download_url'])) {
                throw new \RuntimeException('"'.$source.'" is not a zip file, a URL or an extension in the catalog.');
            }

            $expectedCode = $entry['code'];
            $sha256 = $entry['sha256'];
            $url = $entry['download_url'];
            $this->assertCompatible($entry['min_cartxis'], $entry['name']);

            if ($licenseKey !== null && $licenseKey !== '') {
                $this->setLicenseKey($expectedCode, $licenseKey);
            }
        }

        $token = $licenseKey ?: ($expectedCode !== null ? $this->licenseKey($expectedCode) : null);
        $zip = $this->client->download($url, $sha256, $token);

        try {
            $result = $this->installZip($zip['path'], $expectedCode, $activate);
        } finally {
            @unlink($zip['path']);
        }

        if ($expectedCode === null && $licenseKey !== null && $licenseKey !== '') {
            $this->setLicenseKey($result['code'], $licenseKey);
        }

        return $result;
    }

    /**
     * @return array{code: string, name: string, version: string, activated: bool, warning: string|null}
     */
    public function installZip(string $zipPath, ?string $expectedCode = null, bool $activate = false): array
    {
        $staging = $this->extract($zipPath);

        try {
            $manifest = $this->validatePackage($staging['root'], $expectedCode);
            $code = $manifest['code'];
            $target = $this->extensions()->extensionsPath().'/'.$code;

            if (file_exists($target)) {
                throw new \RuntimeException('Extension "'.$code.'" is already present in extension/'.$code.'. Use update instead.');
            }

            File::ensureDirectoryExists(dirname($target));
            $this->move($staging['root'], $target);
        } finally {
            File::deleteDirectory($staging['directory']);
        }

        $existing = Extension::where('code', $code)->first();

        try {
            $extensions = $this->extensions();

            if ($existing?->installed) {
                $existing->update($this->recordAttributes($manifest));
                $extensions->publishBuild($code);
            } else {
                $extensions->install($code);
            }

            $this->migrate($target);
        } catch (\Throwable $e) {
            File::deleteDirectory($target);
            $this->extensions()->unpublishBuild($code);

            if ($existing === null) {
                Extension::where('code', $code)->delete();
            }

            throw new \RuntimeException('Installing "'.$code.'" failed: '.$e->getMessage(), 0, $e);
        }

        $this->log('Installed extension '.$code.' '.$manifest['version']);

        $activated = false;
        $warning = null;

        if ($activate) {
            [$activated, $warning] = $this->activateWithHealthCheck($code);
        }

        return [
            'code' => $code,
            'name' => (string) $manifest['name'],
            'version' => (string) $manifest['version'],
            'activated' => $activated,
            'warning' => $warning,
        ];
    }

    /**
     * Replace extension/{code} with the latest release; the old folder is restored when anything fails.
     *
     * @return array{code: string, from: string, to: string, backup: string}
     */
    public function update(string $code, ?string $licenseKey = null): array
    {
        $row = collect($this->updates())->firstWhere('code', $code);

        if ($row === null) {
            throw new \RuntimeException('Extension "'.$code.'" is not installed in extension/.');
        }

        if (! $row['update_available']) {
            throw new \RuntimeException('No update available for "'.$code.'" (installed '.$row['installed_version'].').');
        }

        if (! $row['compatible']) {
            throw new \RuntimeException($row['name'].' '.$row['latest_version'].' requires Cartxis '.$row['min_cartxis'].' or newer. Update Cartxis core first.');
        }

        if ($licenseKey !== null && $licenseKey !== '') {
            $this->setLicenseKey($code, $licenseKey);
        }

        $remote = $this->remoteFor($code);
        $zip = $this->client->download((string) $remote['download_url'], $remote['sha256'] ?? null, $this->licenseKey($code));

        try {
            return $this->updateFromZip($code, $zip['path']);
        } finally {
            @unlink($zip['path']);
        }
    }

    /**
     * @return array{code: string, from: string, to: string, backup: string}
     */
    public function updateFromZip(string $code, string $zipPath): array
    {
        $extensions = $this->extensions();
        $current = $extensions->path($code);

        if ($current === null || $extensions->isBundled($code)) {
            throw new \RuntimeException('Extension "'.$code.'" is not installed in extension/.');
        }

        $from = (string) (json_decode((string) file_get_contents($current.'/extension.json'), true)['version'] ?? '0.0.0');
        $staging = $this->extract($zipPath);
        $backup = storage_path(trim((string) config('cartxis.extensions.backup_path', 'app/extensions/backups'), '/').'/'.$code.'-'.$from.'-'.date('Ymd-His'));
        $record = Extension::where('code', $code)->first();
        $previous = $record?->only(['name', 'description', 'version', 'author', 'author_url', 'icon', 'requires']);
        $swapped = false;

        try {
            $manifest = $this->validatePackage($staging['root'], $code);

            if (! version_compare((string) $manifest['version'], $from, '>')) {
                throw new \RuntimeException('The package version '.$manifest['version'].' is not newer than the installed '.$from.'.');
            }

            File::ensureDirectoryExists(dirname($backup));
            $this->move($current, $backup);
            $swapped = true;
            $this->move($staging['root'], $current);

            $record?->update($this->recordAttributes($manifest));

            $extensions = $this->extensions();
            $extensions->publishBuild($code);
            $this->migrate($current);
            $this->artisan->run(base_path(), ['optimize:clear']);
            $this->artisan->run(base_path(), ['cartxis:health']);
        } catch (\Throwable $e) {
            if ($swapped) {
                File::deleteDirectory($current);
                $this->move($backup, $current);
                $record?->update($previous ?? []);
                $this->extensions()->publishBuild($code);

                try {
                    $this->artisan->run(base_path(), ['optimize:clear']);
                } catch (\Throwable) {
                }
            }

            $this->log('Update of '.$code.' failed: '.$e->getMessage());

            throw new \RuntimeException('Updating "'.$code.'" failed: '.$e->getMessage().($swapped ? ' The previous version was restored.' : ''), 0, $e);
        } finally {
            File::deleteDirectory($staging['directory']);
        }

        Cache::forget(self::FEED_CACHE_PREFIX.$code);
        $this->log('Updated extension '.$code.' from '.$from.' to '.$manifest['version'].' (previous folder: '.$this->relativeToBase($backup).')');

        return ['code' => $code, 'from' => $from, 'to' => (string) $manifest['version'], 'backup' => $this->relativeToBase($backup)];
    }

    public function licenseKey(string $code): ?string
    {
        $stored = $this->settings->get($this->licenseSettingKey($code));

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (\Throwable) {
            return null;
        }
    }

    public function setLicenseKey(string $code, ?string $licenseKey): void
    {
        $licenseKey = trim((string) $licenseKey);

        if ($licenseKey === '') {
            $this->settings->delete($this->licenseSettingKey($code));

            return;
        }

        $this->settings->set($this->licenseSettingKey($code), Crypt::encryptString($licenseKey), 'string', 'extensions', $code);
    }

    /**
     * @return array{0: bool, 1: string|null}
     */
    protected function activateWithHealthCheck(string $code): array
    {
        $this->extensions()->activate($code);

        try {
            $this->artisan->run(base_path(), ['optimize:clear']);
            $this->artisan->run(base_path(), ['cartxis:health']);
        } catch (\Throwable $e) {
            $this->extensions()->deactivate($code);
            $this->log('Activation of '.$code.' failed the health check: '.$e->getMessage());

            return [false, 'Installed but not activated: the site health check failed after activation ('.$e->getMessage().').'];
        }

        return [true, null];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function feed(string $code, string $url): ?array
    {
        $cached = Cache::get(self::FEED_CACHE_PREFIX.$code);

        if (is_array($cached)) {
            return $cached['unavailable'] ?? false ? null : $cached;
        }

        $json = $this->client->getJson($url, $this->licenseKey($code) ?? '');
        $data = is_array($json) ? ($json['data'] ?? $json) : null;

        if (! is_array($data) || empty($data['version'])) {
            Cache::put(self::FEED_CACHE_PREFIX.$code, ['unavailable' => true], now()->addMinutes(10));

            return null;
        }

        $feed = [
            'version' => (string) $data['version'],
            'download_url' => isset($data['download_url']) ? (string) $data['download_url'] : null,
            'sha256' => isset($data['sha256']) ? (string) $data['sha256'] : null,
            'min_cartxis' => isset($data['min_cartxis']) ? (string) $data['min_cartxis'] : null,
            'changelog_url' => isset($data['changelog_url']) ? (string) $data['changelog_url'] : null,
            'commercial' => (bool) ($data['commercial'] ?? false),
        ];

        Cache::put(self::FEED_CACHE_PREFIX.$code, $feed, now()->addMinutes(max(1, (int) config('cartxis.extensions.cache_minutes', 360))));

        return $feed;
    }

    /**
     * @return array<string, mixed>
     */
    protected function remoteFor(string $code): array
    {
        $manifest = (array) ($this->extensions()->discover()->firstWhere('manifest.code', $code)['manifest'] ?? []);

        if (! empty($manifest['update_url']) && ($feed = $this->feed($code, (string) $manifest['update_url'])) !== null) {
            return $feed;
        }

        return (array) collect($this->catalog()['items'])->firstWhere('code', $code);
    }

    /**
     * @return array{directory: string, root: string}
     */
    protected function extract(string $zipPath): array
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('The file is not a valid zip archive.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));

            if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name) === 1 || preg_match('#^[A-Za-z]:#', $name) === 1) {
                $zip->close();

                throw new \RuntimeException('The zip contains unsafe paths.');
            }
        }

        $directory = storage_path('app/extensions/staging-'.uniqid());
        File::ensureDirectoryExists($directory);

        if (! $zip->extractTo($directory)) {
            $zip->close();
            File::deleteDirectory($directory);

            throw new \RuntimeException('The zip could not be extracted.');
        }

        $zip->close();
        File::deleteDirectory($directory.'/__MACOSX');

        $root = $directory;

        if (! is_file($root.'/extension.json')) {
            $entries = array_values(array_filter(scandir($directory) ?: [], fn ($entry) => ! in_array($entry, ['.', '..'], true)));

            if (count($entries) === 1 && is_dir($directory.'/'.$entries[0])) {
                $root = $directory.'/'.$entries[0];
            }
        }

        return ['directory' => $directory, 'root' => $root];
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatePackage(string $root, ?string $expectedCode): array
    {
        if (! is_file($root.'/extension.json')) {
            throw new \RuntimeException('The zip does not contain an extension.json at its root.');
        }

        $manifest = json_decode((string) file_get_contents($root.'/extension.json'), true);

        if (! is_array($manifest) || empty($manifest['code']) || empty($manifest['name']) || empty($manifest['version'])) {
            throw new \RuntimeException('extension.json must contain code, name and version.');
        }

        $code = (string) $manifest['code'];

        if (! $this->isValidCode($code)) {
            throw new \RuntimeException('Invalid extension code "'.$code.'".');
        }

        if ($expectedCode !== null && $code !== $expectedCode) {
            throw new \RuntimeException('The package is for extension "'.$code.'", expected "'.$expectedCode.'".');
        }

        $requires = $manifest['requires']['cartxis'] ?? ($manifest['require']['cartxis'] ?? null);

        if (is_string($requires) && $requires !== '' && ! VersionConstraint::satisfies($this->core->currentVersion(), $requires)) {
            throw new \RuntimeException($manifest['name'].' '.$manifest['version'].' requires Cartxis '.$requires.' (installed '.$this->core->currentVersion().').');
        }

        $this->assertCompatible(isset($manifest['min_cartxis']) ? (string) $manifest['min_cartxis'] : null, (string) $manifest['name']);

        return $manifest;
    }

    protected function assertCompatible(?string $minCartxis, string $name): void
    {
        if ($minCartxis !== null && $minCartxis !== '' && version_compare($this->core->currentVersion(), $minCartxis, '<')) {
            throw new \RuntimeException($name.' requires Cartxis '.$minCartxis.' or newer (installed '.$this->core->currentVersion().'). Update Cartxis core first.');
        }
    }

    /**
     * Run the extension's own migrations in a fresh process (they are only
     * registered by its provider once active).
     */
    protected function migrate(string $extensionPath): void
    {
        foreach (['Database/Migrations', 'database/migrations', 'src/Database/Migrations'] as $relative) {
            if (is_dir($extensionPath.'/'.$relative)) {
                $this->artisan->run(base_path(), ['migrate', '--force', '--realpath', '--path='.$extensionPath.'/'.$relative]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, mixed>
     */
    protected function recordAttributes(array $manifest): array
    {
        return array_filter([
            'name' => $manifest['name'] ?? null,
            'description' => $manifest['description'] ?? null,
            'version' => $manifest['version'] ?? null,
            'author' => $manifest['author'] ?? null,
            'author_url' => $manifest['author_url'] ?? null,
            'icon' => $manifest['icon'] ?? null,
            'requires' => $manifest['requires'] ?? ($manifest['require'] ?? null),
        ], fn ($value) => $value !== null);
    }

    protected function move(string $from, string $to): void
    {
        if (@rename($from, $to)) {
            return;
        }

        if (! File::copyDirectory($from, $to)) {
            throw new \RuntimeException('Could not move '.$this->relativeToBase($from).' to '.$this->relativeToBase($to).'.');
        }

        File::deleteDirectory($from);
    }

    protected function isValidCode(string $code): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/i', $code) === 1 && ! str_contains($code, '..');
    }

    protected function licenseSettingKey(string $code): string
    {
        return 'extension_license.'.$code;
    }

    protected function extensions(): ExtensionService
    {
        return app(ExtensionService::class);
    }

    protected function relativeToBase(string $path): string
    {
        $base = rtrim(base_path(), '/\\').'/';

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    protected function log(string $message): void
    {
        Log::channel('single')->info('[cartxis-extensions] '.$message);

        $logFile = storage_path('logs/cartxis-update.log');
        File::ensureDirectoryExists(dirname($logFile));
        File::append($logFile, '['.now()->toDateTimeString().'] '.$message.PHP_EOL);
    }
}
