<?php

declare(strict_types=1);

namespace Cartxis\System\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Cartxis\System\Services\ExtensionPackageService;
use Cartxis\System\Services\UpdateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UpdatesController extends Controller
{
    public function __construct(
        protected UpdateService $updates,
        protected ExtensionPackageService $packages,
    ) {}

    public function index(): Response
    {
        $status = $this->updates->check();
        $catalog = $this->packages->catalog();

        return Inertia::render('Admin/System/Updates/Index', [
            'status' => $status,
            'lastResult' => $this->updates->lastResult(),
            'extensions' => [
                'updates' => $this->packages->updates(),
                'available' => $this->packages->available(),
                'catalog_error' => $catalog['error'],
            ],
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

    public function checkExtensions(): RedirectResponse
    {
        $this->packages->clearCache();
        $catalog = $this->packages->catalog(bustCache: true);

        if ($catalog['error'] !== null) {
            return back()->with('warning', $catalog['error']);
        }

        $count = collect($this->packages->updates())->where('update_available', true)->count();

        return back()->with($count > 0 ? 'success' : 'info', $count > 0
            ? $count.' extension update(s) available.'
            : 'All extensions are up to date.');
    }

    public function updateExtension(Request $request, string $code): RedirectResponse
    {
        $request->validate(['license_key' => 'nullable|string|max:500']);

        try {
            $result = $this->packages->update($code, $request->input('license_key') ?: null);
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Updated '.$result['code'].' from '.$result['from'].' to '.$result['to'].'. The previous version is kept in '.$result['backup'].'.');
    }

    public function installExtension(Request $request): RedirectResponse
    {
        $request->validate([
            'code' => 'nullable|string|max:100|required_without_all:url,file',
            'url' => 'nullable|url|max:2000',
            'file' => 'nullable|file|mimes:zip|max:102400',
            'activate' => 'nullable|boolean',
            'license_key' => 'nullable|string|max:500',
        ]);

        $activate = $request->boolean('activate');
        $license = $request->input('license_key') ?: null;

        try {
            $result = $request->hasFile('file')
                ? $this->packages->installZip($request->file('file')->getRealPath(), null, $activate)
                : $this->packages->install((string) ($request->input('url') ?: $request->input('code')), $activate, $license);

            if ($request->hasFile('file') && $license !== null) {
                $this->packages->setLicenseKey($result['code'], $license);
            }
        } catch (\Throwable $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($result['warning'] !== null) {
            return back()->with('warning', $result['warning']);
        }

        return back()->with('success', 'Installed '.$result['name'].' '.$result['version'].($result['activated'] ? ' and activated it.' : '. Activate it on the Extensions page.'));
    }

    public function saveLicense(Request $request, string $code): RedirectResponse
    {
        $request->validate(['license_key' => 'nullable|string|max:500']);

        $this->packages->setLicenseKey($code, $request->input('license_key'));
        $this->packages->clearCache();

        return back()->with('success', $request->filled('license_key') ? 'License key saved.' : 'License key removed.');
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
