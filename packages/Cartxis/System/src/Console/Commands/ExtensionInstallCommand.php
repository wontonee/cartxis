<?php

declare(strict_types=1);

namespace Cartxis\System\Console\Commands;

use Cartxis\System\Services\ExtensionPackageService;
use Illuminate\Console\Command;

class ExtensionInstallCommand extends Command
{
    protected $signature = 'cartxis:extension:install
        {source : Catalog extension code, download URL or path to a zip file}
        {--activate : Activate after installing}
        {--license= : License key for a commercial extension (stored for later updates)}';

    protected $description = 'Download or unpack an extension into extension/{code}, run its migrations and publish its build.';

    public function handle(ExtensionPackageService $packages): int
    {
        try {
            $result = $packages->install(
                (string) $this->argument('source'),
                (bool) $this->option('activate'),
                $this->option('license') ?: null,
            );
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Installed '.$result['name'].' '.$result['version'].' ('.$result['code'].').');

        if ($result['warning'] !== null) {
            $this->warn($result['warning']);

            return self::FAILURE;
        }

        $this->line($result['activated']
            ? 'The extension is active.'
            : 'Activate it in Admin → System → Extensions or with: php artisan cartxis:extensions:activate '.$result['code']);

        return self::SUCCESS;
    }
}
