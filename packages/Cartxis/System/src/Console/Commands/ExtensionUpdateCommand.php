<?php

declare(strict_types=1);

namespace Cartxis\System\Console\Commands;

use Cartxis\System\Services\ExtensionPackageService;
use Illuminate\Console\Command;

class ExtensionUpdateCommand extends Command
{
    protected $signature = 'cartxis:extension:update
        {code? : Extension code (omit to update every extension with an update)}
        {--check : Only list available updates}
        {--license= : License key for a commercial extension (stored for later updates)}';

    protected $description = 'Check for or install updates of individual extensions (core is not touched).';

    public function handle(ExtensionPackageService $packages): int
    {
        $packages->clearCache();

        $code = $this->argument('code');
        $rows = collect($packages->updates());

        if ($code !== null) {
            $rows = $rows->where('code', $code)->values();

            if ($rows->isEmpty()) {
                $this->error('Extension "'.$code.'" is not installed in extension/.');

                return self::FAILURE;
            }
        }

        $catalogError = $packages->catalog()['error'];

        if ($catalogError !== null) {
            $this->warn($catalogError);
        }

        $this->table(
            ['Code', 'Installed', 'Latest', 'Status'],
            $rows->map(fn (array $row) => [
                $row['code'],
                $row['installed_version'],
                $row['latest_version'] ?? '—',
                $this->status($row),
            ])->all(),
        );

        $pending = $rows->filter(fn (array $row) => $row['update_available'])->values();

        if ($this->option('check')) {
            if ($pending->isNotEmpty()) {
                $this->line('Update with: <info>php artisan cartxis:extension:update '.($code ?? '').'</info>');
            }

            return self::SUCCESS;
        }

        if ($pending->isEmpty()) {
            $this->info('All extensions are up to date.');

            return self::SUCCESS;
        }

        $failed = false;

        foreach ($pending as $row) {
            if (! $row['compatible']) {
                $this->warn('Skipping '.$row['code'].': requires Cartxis '.$row['min_cartxis'].' or newer.');
                $failed = true;

                continue;
            }

            $this->line('Updating '.$row['code'].' '.$row['installed_version'].' → '.$row['latest_version'].'…');

            try {
                $result = $packages->update($row['code'], $this->option('license') ?: null);
                $this->info('Updated '.$result['code'].' to '.$result['to'].'. Previous version kept in '.$result['backup'].'.');
            } catch (\Throwable $e) {
                $this->error($e->getMessage());
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function status(array $row): string
    {
        if ($row['latest_version'] === null) {
            return 'no update source';
        }

        if (! $row['update_available']) {
            return 'up to date';
        }

        return $row['compatible'] ? 'update available' : 'needs Cartxis '.$row['min_cartxis'];
    }
}
