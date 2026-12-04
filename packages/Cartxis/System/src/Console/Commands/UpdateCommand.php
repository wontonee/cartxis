<?php

declare(strict_types=1);

namespace Cartxis\System\Console\Commands;

use Cartxis\System\Services\UpdateService;
use Illuminate\Console\Command;

class UpdateCommand extends Command
{
    protected $signature = 'cartxis:update
        {--check : Only check for a newer release}
        {--apply : Download and apply the latest update}
        {--dry-run : Validate update readiness without writing files}
        {--skip-backup : Skip file backup before apply (not recommended)}';

    protected $description = 'Check for or apply Cartxis core updates (cartxis.com API with GitHub Releases fallback).';

    public function handle(UpdateService $updates): int
    {
        $checkOnly = (bool) $this->option('check');
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run');

        if (! $checkOnly && ! $apply && ! $dryRun) {
            $checkOnly = true;
        }

        $status = $updates->check(bustCache: true);

        $this->line('Current version: <info>'.$status['current'].'</info>');

        if ($status['latest'] === null) {
            $this->warn('Could not reach cartxis.com updates API or GitHub Releases.');

            return self::FAILURE;
        }

        $this->line('Latest version:  <info>'.$status['latest']['version'].'</info> (via '.$status['latest']['source'].')');

        if ($status['latest']['download_url'] ?? null) {
            $this->line('Package: '.$status['latest']['download_url']);
        }

        if ($status['blocked_reason']) {
            $this->error($status['blocked_reason']);
        }

        if ($checkOnly && ! $apply && ! $dryRun) {
            if ($status['update_available']) {
                $this->warn('Update available. Run: php artisan cartxis:update --apply');
            } else {
                $this->info('Already up to date.');
            }

            return self::SUCCESS;
        }

        if ($dryRun && ! $apply) {
            $result = $updates->apply(dryRun: true, skipBackup: (bool) $this->option('skip-backup'));
            $this->{$result['success'] ? 'info' : 'error'}($result['message']);

            return $result['success'] ? self::SUCCESS : self::FAILURE;
        }

        if ($apply) {
            if ($this->input->isInteractive() && ! $this->confirm('Apply update to '.$status['latest']['version'].'?', true)) {
                $this->warn('Cancelled.');

                return self::SUCCESS;
            }

            $result = $updates->apply(
                dryRun: $dryRun,
                skipBackup: (bool) $this->option('skip-backup'),
            );
            $this->{$result['success'] ? 'info' : 'error'}($result['message']);

            return $result['success'] ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }
}
