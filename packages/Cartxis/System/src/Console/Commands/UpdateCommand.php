<?php

declare(strict_types=1);

namespace Cartxis\System\Console\Commands;

use Cartxis\System\Services\UpdateService;
use Illuminate\Console\Command;

class UpdateCommand extends Command
{
    protected const UNSAFE_CONFIRMATION = 'overwrite my customizations';

    protected $signature = 'cartxis:update
        {--check : Only check for a newer release}
        {--apply : Download and apply the latest update}
        {--dry-run : Validate update readiness without writing files}
        {--skip-backup : Skip the database backup before apply (replaced core files are always copied to storage/app/updates/backup-*)}
        {--force-unsafe : Apply even when the block rule fails (site code in core files, extensions/themes without their own build). Requires typed confirmation.}';

    protected $description = 'Check for or apply Cartxis core updates (cartxis.com API with GitHub Releases fallback).';

    public function handle(UpdateService $updates): int
    {
        $checkOnly = (bool) $this->option('check');
        $apply = (bool) $this->option('apply');
        $dryRun = (bool) $this->option('dry-run');
        $forceUnsafe = (bool) $this->option('force-unsafe');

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

        if (! $status['compatibility']['safe']) {
            $this->printCompatibilityIssues($status['compatibility']['issues']);
        }

        if ($checkOnly && ! $apply && ! $dryRun) {
            if ($status['update_available'] && ! $status['blocked_reason']) {
                $this->warn('Update available. Run: php artisan cartxis:update --apply');
            } elseif (! $status['update_available']) {
                $this->info('Already up to date.');
            }

            return self::SUCCESS;
        }

        $ignoreCompatibility = false;

        if ($forceUnsafe && ! $status['compatibility']['safe']) {
            if (! $this->confirmUnsafe()) {
                $this->warn('Cancelled.');

                return self::FAILURE;
            }

            $ignoreCompatibility = true;
        }

        if ($dryRun && ! $apply) {
            $result = $updates->apply(
                dryRun: true,
                skipBackup: (bool) $this->option('skip-backup'),
                ignoreCompatibility: $ignoreCompatibility,
            );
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
                ignoreCompatibility: $ignoreCompatibility,
            );
            $this->{$result['success'] ? 'info' : 'error'}($result['message']);
            $this->printChanges($result['changes'] ?? null);

            return $result['success'] ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{code: string, message: string, items: list<string>, fix: string}>  $issues
     */
    protected function printCompatibilityIssues(array $issues): void
    {
        $this->newLine();
        $this->warn('One-click update is blocked for this store:');

        foreach ($issues as $issue) {
            $this->line('  - '.$issue['message']);
            foreach ($issue['items'] as $item) {
                $this->line('      '.$item);
            }
            $this->line('    <comment>Fix:</comment> '.$issue['fix']);
        }

        $this->newLine();
        $this->line('Site, extension and theme code must live in extension/ or templates/ (with their own composer.json autoload and build/), never in the root composer.json, bootstrap/providers.php or packages/Cartxis. See docs/UPDATES.md.');
        $this->newLine();
    }

    /**
     * @param  array{replaced: list<string>, removed: list<string>, added_count: int, backup: string}|null  $changes
     */
    protected function printChanges(?array $changes): void
    {
        if ($changes === null) {
            return;
        }

        if ($changes['replaced'] !== []) {
            $this->warn('Core files that differed from the release were replaced (copies in '.$changes['backup'].'/files):');
            foreach ($changes['replaced'] as $path) {
                $this->line('  '.$path);
            }
        }

        if ($changes['removed'] !== []) {
            $this->warn('Core files no longer in the release were removed (copies in '.$changes['backup'].'/files):');
            foreach ($changes['removed'] as $path) {
                $this->line('  '.$path);
            }
        }
    }

    protected function confirmUnsafe(): bool
    {
        if (! $this->input->isInteractive()) {
            $this->error('--force-unsafe requires an interactive terminal to confirm.');

            return false;
        }

        $this->warn('The update replaces core paths (composer.json, bootstrap/providers.php, vendor/, packages/Cartxis core packages, public/build, …). Site paths are left alone.');
        $this->warn('The code and extensions/themes listed above may stop working until you move them out of core or add their own build.');

        $answer = (string) $this->ask('Type "'.self::UNSAFE_CONFIRMATION.'" to continue');

        return trim($answer) === self::UNSAFE_CONFIRMATION;
    }
}
