<?php

declare(strict_types=1);

namespace Cartxis\Core\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Collects theme / extension failures raised while the application boots so the
 * site can keep serving requests and admins can see what was skipped.
 */
class BootErrorRegistry
{
    public const THEME_CACHE_KEY = 'cartxis.theme.boot_error';

    public const EXTENSIONS_CACHE_KEY = 'cartxis.extension.boot_errors';

    /**
     * @var array<string, array{type: string, key: string, message: string, exception: string, file: string, line: int, time: string, fallback?: string|null}>
     */
    protected array $errors = [];

    /**
     * @param  array{fallback?: string|null}  $context
     */
    public function record(string $type, string $key, Throwable $e, array $context = []): void
    {
        $entry = [
            'type' => $type,
            'key' => $key,
            'message' => $e->getMessage(),
            'exception' => $e::class,
            'file' => $this->relativePath($e->getFile()),
            'line' => $e->getLine(),
            'time' => date(DATE_ATOM),
        ] + $context;

        $this->errors[$type.':'.$key] = $entry;

        try {
            Log::error("Cartxis {$type} '{$key}' failed to boot: ".$e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ] + $context);
        } catch (Throwable) {
            // Logging must never take the request down.
        }

        $this->persist();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return array_values($this->errors);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function forType(string $type): array
    {
        return array_values(array_filter($this->errors, fn (array $error) => $error['type'] === $type));
    }

    public function has(string $type, string $key): bool
    {
        return isset($this->errors[$type.':'.$key]);
    }

    protected function persist(): void
    {
        try {
            $theme = $this->forType('theme');
            if ($theme !== []) {
                Cache::put(self::THEME_CACHE_KEY, end($theme), now()->addDay());
            }

            $extensions = $this->forType('extension');
            if ($extensions !== []) {
                Cache::put(self::EXTENSIONS_CACHE_KEY, $extensions, now()->addDay());
            }
        } catch (Throwable) {
            // Cache store may be unavailable (install, missing cache table).
        }
    }

    protected function relativePath(string $path): string
    {
        $base = rtrim(base_path(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
