<?php

declare(strict_types=1);

namespace Cartxis\System\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Cartxis\System\Services\UpdateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UpdatesController extends Controller
{
    public function __construct(
        protected UpdateService $updates,
    ) {}

    public function index(): Response
    {
        $status = $this->updates->check();

        return Inertia::render('Admin/System/Updates/Index', [
            'status' => $status,
            'lastLog' => $this->tailLog(),
        ]);
    }

    public function check(): RedirectResponse
    {
        $status = $this->updates->check(bustCache: true);

        if ($status['update_available']) {
            return back()->with('success', 'Update available: '.$status['latest']['version'].' (source: '.($status['latest']['source'] ?? 'unknown').').');
        }

        return back()->with('info', 'You are on the latest version ('.$status['current'].').');
    }

    public function apply(Request $request): RedirectResponse
    {
        $request->validate([
            'confirm' => 'accepted',
        ]);

        $result = $this->updates->apply(
            dryRun: (bool) $request->boolean('dry_run'),
            skipBackup: (bool) $request->boolean('skip_backup'),
        );

        if ($result['success']) {
            return redirect()
                ->route('admin.system.updates.index')
                ->with('success', $result['message']);
        }

        return redirect()
            ->route('admin.system.updates.index')
            ->with('error', $result['message']);
    }

    /**
     * @return list<string>
     */
    protected function tailLog(int $lines = 40): array
    {
        $path = storage_path('logs/cartxis-update.log');
        if (! is_file($path)) {
            return [];
        }

        $content = @file($path, FILE_IGNORE_NEW_LINES);
        if (! is_array($content)) {
            return [];
        }

        return array_values(array_slice($content, -$lines));
    }
}
