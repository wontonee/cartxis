<?php

declare(strict_types=1);

namespace Cartxis\Core\Services;

use Cartxis\Core\Support\ThemeDirectoryUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class RemoteUpdateClient
{
    public const GITHUB_REPO = 'wontonee/cartxis';

    /**
     * @return array{
     *     version: string,
     *     released_at: string|null,
     *     channel: string,
     *     changelog_url: string|null,
     *     download_url: string|null,
     *     sha256: string|null,
     *     min_php: string|null,
     *     min_cartxis: string|null,
     *     source: string
     * }|null
     */
    public function fetchLatest(?string $currentVersion = null): ?array
    {
        $versionKey = 'cartxis.updates.cache_version.'.sha1($this->baseUrl());
        $cacheVersion = (int) Cache::get($versionKey, 1);
        $cacheKey = 'cartxis.updates.latest.v'.$cacheVersion.'.'.sha1(($currentVersion ?? '').'|'.$this->baseUrl());

        if ($cached = Cache::get($cacheKey)) {
            if (is_array($cached) && ($cached['_empty'] ?? false)) {
                return null;
            }

            return is_array($cached) ? $cached : null;
        }

        $release = $this->fetchFromCartxisApi($currentVersion)
            ?? $this->fetchFromGitHub();

        if ($release !== null) {
            Cache::put($cacheKey, $release, now()->addHours(6));
        } else {
            Cache::put($cacheKey, ['_empty' => true], now()->addMinutes(15));
        }

        return $release;
    }

    public function clearCache(): void
    {
        // Version bump invalidates all latest-check cache keys for this host.
        $versionKey = 'cartxis.updates.cache_version.'.sha1($this->baseUrl());
        Cache::put($versionKey, (int) Cache::get($versionKey, 1) + 1, now()->addDays(30));
    }

    /**
     * Download a release zip to storage/app/updates/.
     *
     * @return array{path: string, hash: string|null}
     */
    public function download(string $url, ?string $expectedSha256 = null, ?string $bearerToken = null): array
    {
        $dir = storage_path('app/updates');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.'/cartxis-update-'.time().'-'.substr(md5($url.microtime()), 0, 8).'.zip';

        $request = $this->httpClient()
            ->timeout(300)
            ->withOptions(['stream' => false]);

        if ($bearerToken !== null && $bearerToken !== '') {
            $request = $request->withToken($bearerToken);
        }

        $response = $request->get($url);

        if (! $response->successful()) {
            throw new \RuntimeException('Unable to download update package (HTTP '.$response->status().').');
        }

        file_put_contents($path, $response->body());

        if (! is_file($path) || filesize($path) < 100) {
            @unlink($path);

            throw new \RuntimeException('Downloaded update package is empty or incomplete.');
        }

        $actualHash = hash_file('sha256', $path) ?: null;

        if ($expectedSha256 && $actualHash && ! hash_equals(strtolower($expectedSha256), strtolower($actualHash))) {
            @unlink($path);

            throw new \RuntimeException('Downloaded update package failed SHA-256 verification.');
        }

        return [
            'path' => $path,
            'hash' => $actualHash,
        ];
    }

    /**
     * Pick the shared-hosting zip asset from a GitHub release payload.
     *
     * @param  array<string, mixed>  $release
     */
    public function pickSharedHostingAsset(array $release): ?array
    {
        $assets = $release['assets'] ?? [];
        if (! is_array($assets)) {
            return null;
        }

        foreach ($assets as $asset) {
            if (! is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            if ($name !== '' && Str::endsWith($name, '-shared-hosting.zip')) {
                return $asset;
            }
        }

        foreach ($assets as $asset) {
            if (! is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            if (Str::endsWith($name, '.zip')) {
                return $asset;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchFromCartxisApi(?string $currentVersion): ?array
    {
        if ($this->baseUrl() === '') {
            return null;
        }

        try {
            $query = array_filter(['current' => $currentVersion]);
            $client = $this->httpClient()->timeout(15)->acceptJson();

            if (filled($this->apiKey())) {
                $client = $client->withToken($this->apiKey());
            }

            $response = $client->get($this->endpoint('updates/latest'), $query);

            if (! $response->successful()) {
                return null;
            }

            $data = $response->json('data') ?? $response->json();
            if (! is_array($data) || empty($data['version'])) {
                return null;
            }

            return [
                'version' => ltrim((string) $data['version'], 'v'),
                'released_at' => $data['released_at'] ?? null,
                'channel' => (string) ($data['channel'] ?? 'stable'),
                'changelog_url' => $data['changelog_url'] ?? null,
                'download_url' => $data['download_url'] ?? null,
                'sha256' => $data['sha256'] ?? null,
                'min_php' => $data['min_php'] ?? null,
                'min_cartxis' => $data['min_cartxis'] ?? null,
                'source' => 'cartxis.com',
            ];
        } catch (\Throwable $e) {
            logger()->info('Cartxis updates API unavailable, will try GitHub fallback', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function fetchFromGitHub(): ?array
    {
        try {
            $response = $this->httpClient()
                ->timeout(20)
                ->acceptJson()
                ->withHeaders(['User-Agent' => 'Cartxis-Updater'])
                ->get('https://api.github.com/repos/'.self::GITHUB_REPO.'/releases/latest');

            if (! $response->successful()) {
                return null;
            }

            /** @var array<string, mixed> $release */
            $release = $response->json() ?? [];
            $tag = ltrim((string) ($release['tag_name'] ?? ''), 'v');
            if ($tag === '') {
                return null;
            }

            $asset = $this->pickSharedHostingAsset($release);
            $downloadUrl = is_array($asset)
                ? ($asset['browser_download_url'] ?? null)
                : null;

            return [
                'version' => $tag,
                'released_at' => $release['published_at'] ?? null,
                'channel' => 'stable',
                'changelog_url' => $release['html_url'] ?? null,
                'download_url' => $downloadUrl,
                'sha256' => null,
                'min_php' => null,
                'min_cartxis' => null,
                'source' => 'github',
            ];
        } catch (\Throwable $e) {
            logger()->warning('GitHub releases fallback failed', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function httpClient(): PendingRequest
    {
        $client = Http::acceptJson();

        if (app()->environment('local', 'testing')) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    protected function baseUrl(): string
    {
        $configured = trim((string) config('cartxis.updates.url', env('CARTXIS_UPDATES_URL', '')));
        if ($configured !== '') {
            return rtrim(ThemeDirectoryUrl::normalize($configured), '/');
        }

        return ThemeDirectoryUrl::resolve();
    }

    protected function apiKey(): string
    {
        return (string) (config('cartxis.updates.api_key')
            ?: config('theme.directory.api_key', '')
            ?: env('CARTXIS_THEME_API_KEY', ''));
    }

    protected function endpoint(string $path): string
    {
        return $this->baseUrl().'/'.ltrim($path, '/');
    }

    /**
     * Absolute URL on the Cartxis updates API (e.g. "extensions").
     */
    public function apiUrl(string $path): string
    {
        return $this->endpoint($path);
    }

    /**
     * JSON GET with the store's API key; null when unreachable or not a 2xx response.
     *
     * @return array<mixed>|null
     */
    public function getJson(string $url, ?string $bearerToken = null): ?array
    {
        try {
            $request = $this->httpClient()->connectTimeout(5)->timeout(10);
            $token = $bearerToken ?? $this->apiKey();

            if ($token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->get($url);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $json = $response->json();

        return is_array($json) ? $json : null;
    }
}
