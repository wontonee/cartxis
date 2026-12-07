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
        {--skip-backup : Skip file backup before apply (not recommended)}
        {--force-unsafe : Apply even when the store has custom code the update would overwrite. Requires typed confirmation.}';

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
        $this->line('Keep custom code in an extension (extension/) or a theme (templates/storefront/), never in core files. Customised stores should update manually. See docs/UPDATES.md.');
        $this->newLine();
    }

    protected function confirmUnsafe(): bool
    {
        if (! $this->input->isInteractive()) {
            $this->error('--force-unsafe requires an interactive terminal to confirm.');

            return false;
        }

        $this->warn('The update overwrites every file from the release except .env, storage/ and extension/, and replaces the compiled frontend in public/build.');
        $this->warn('The custom code listed above may be overwritten or stop working.');

        $answer = (string) $this->ask('Type "'.self::UNSAFE_CONFIRMATION.'" to continue');

        return trim($answer) === self::UNSAFE_CONFIRMATION;
    }
}
