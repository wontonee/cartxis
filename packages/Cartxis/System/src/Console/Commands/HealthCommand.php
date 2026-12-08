<?php

declare(strict_types=1);

namespace Cartxis\System\Console\Commands;

use Cartxis\Settings\Models\Setting;
use Cartxis\System\Services\BuildManifestChecker;
use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;

class HealthCommand extends Command
{
    protected $signature = 'cartxis:health
        {--url=* : Paths to request through the HTTP kernel (default: / and /admin/login)}
        {--skip-manifest : Do not check public/build/manifest.json}';

    protected $description = 'Boot the application and verify the storefront, admin login and compiled assets respond.';

    public function handle(): int
    {
        $failures = [];

        // Requests are handled in-process, so ignore the global maintenance mode the upgrader enabled.
        $this->laravel->instance(MaintenanceMode::class, new class implements MaintenanceMode
        {
            public function activate(array $payload): void {}

            public function deactivate(): void {}

            public function active(): bool
            {
                return false;
            }

            public function data(): array
            {
                return [];
            }
        });

        $urls = (array) $this->option('url') ?: ['/', '/admin/login'];
        $storeMaintenance = $this->storeMaintenanceEnabled();

        foreach ($urls as $url) {
            try {
                $kernel = $this->laravel->make(HttpKernel::class);
                $request = Request::create((string) $url, 'GET');
                $response = $kernel->handle($request);
                $kernel->terminate($request, $response);
                $status = $response->getStatusCode();
            } catch (\Throwable $e) {
                $failures[] = $url.' threw '.$e::class.': '.$e->getMessage();
                $this->error('FAIL '.$url.' ('.$e->getMessage().')');

                continue;
            }

            if ($status < 500) {
                $this->line('OK   '.$url.' ('.$status.')');
            } elseif ($status === 503 && $storeMaintenance && ! str_starts_with((string) $url, '/admin')) {
                $this->line('OK   '.$url.' (503, store maintenance mode is enabled)');
            } else {
                $failures[] = $url.' returned HTTP '.$status;
                $this->error('FAIL '.$url.' ('.$status.')');
            }
        }

        if (! $this->option('skip-manifest')) {
            $issues = $this->laravel->make(BuildManifestChecker::class)->issues();

            foreach ($issues as $issue) {
                $failures[] = $issue;
                $this->error('FAIL '.$issue);
            }

            if ($issues === []) {
                $this->line('OK   public/build/manifest.json');
            }
        }

        if ($failures !== []) {
            $this->error('Health check failed.');

            return self::FAILURE;
        }

        $this->info('Health check passed.');

        return self::SUCCESS;
    }

    protected function storeMaintenanceEnabled(): bool
    {
        try {
            return (bool) Setting::get('system.maintenance_enabled', false);
        } catch (\Throwable) {
            return false;
        }
    }
}
