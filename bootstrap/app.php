<?php

use App\Http\Middleware\FrontendMaintenanceMode;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Cartxis\Admin\Http\Middleware\PreventAdminFrontendAccess;
use Cartxis\Admin\Http\Middleware\PreventUserAdminAccess;
use Cartxis\Core\Http\Middleware\SecurityHeaders;
use Cartxis\Core\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\ViteManifestNotFoundException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', 'cartxis_locale']);

        $middleware->web(append: [
            SetLocale::class,
            FrontendMaintenanceMode::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            PreventAdminFrontendAccess::class, // Prevent admins from accessing frontend
            PreventUserAdminAccess::class,    // Enforce is_active + role on admin guard sessions
            SecurityHeaders::class,
        ]);

        // Add middleware to admin routes to prevent regular users
        $middleware->alias([
            'prevent.user.admin' => PreventUserAdminAccess::class,
        ]);

        // Redirect guests based on the guard
        $middleware->redirectGuestsTo(function ($request) {
            if ($request->is('admin/*')) {
                return route('admin.login');
            }

            return route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (ViteManifestNotFoundException $e, Request $request) {
            return response()->view('errors.missing-frontend-assets', [], 503);
        });
    })->create();
