<?php

declare(strict_types=1);

namespace Cartxis\System\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Runs artisan in a new PHP process so freshly replaced code (vendor, packages,
 * config) is loaded instead of the classes already in memory.
 */
class FreshArtisan
{
    /**
     * @param  list<string>  $arguments
     *
     * @throws \RuntimeException when the command exits with a non-zero code
     */
    public function run(string $basePath, array $arguments): ProcessResult
    {
        $result = Process::path($basePath)
            ->timeout((int) config('cartxis.updates.process_timeout', 600))
            ->run([$this->phpBinary(), 'artisan', ...$arguments]);

        if (! $result->successful()) {
            $tail = trim($result->errorOutput()) ?: trim($result->output());
            $tail = implode("\n", array_slice(explode("\n", $tail), -15));

            throw new \RuntimeException('`php artisan '.implode(' ', $arguments).'` failed (exit '.$result->exitCode().')'.($tail !== '' ? ': '.$tail : '.'));
        }

        return $result;
    }

    public function phpBinary(): string
    {
        $configured = config('cartxis.updates.php_binary');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        if (PHP_BINARY !== '' && ! str_contains(basename(PHP_BINARY), 'fpm') && ! str_contains(basename(PHP_BINARY), 'cgi')) {
            return PHP_BINARY;
        }

        return (new PhpExecutableFinder)->find(false) ?: 'php';
    }
}
