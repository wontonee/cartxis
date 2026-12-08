<?php

namespace App\Http\Middleware;

use App\Support\FrontendBundles;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;
use Cartxis\Core\Models\Currency;
use Cartxis\Core\Services\LocaleService;
use Cartxis\Core\Services\MenuService;
use Cartxis\Core\Services\SettingService;
use Cartxis\Admin\Services\AdminNotificationService;
use Cartxis\Settings\Models\Setting as SystemSetting;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the root view dynamically based on the route.
     */
    public function rootView(Request $request): string
    {
        // Admin routes use the admin template
        if ($request->is('admin/*') || $request->is('admin')) {
            return 'app';
        }

        // Frontend routes use the theme template (same app.blade.php for now)
        return 'app';
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        // Skip database queries when running in console (e.g., during migrations)
        if (app()->runningInConsole()) {
            return array_merge(parent::share($request), [
                'name' => config('app.name'),
                'appVersion' => config('app.version'),
                'quote' => ['message' => trim($message), 'author' => trim($author)],
                'auth' => [
                    'user' => null,
                ],
                'menu' => [
                    'admin' => [],
                    'shop' => [],
                ],
                'flash' => \Inertia\Inertia::always(function () use ($request) {
                    return [
                        'success' => null,
                        'error' => null,
                        'warning' => null,
                        'info' => null,
                        'redirect_url' => null,
                    ];
                }),
                'sidebarOpen' => true,
                'cartxisBundles' => ['extensions' => [], 'theme' => null],
                'ziggy' => fn () => [
                    'location' => $request->url(),
                ],
                'i18n' => [
                    'locale' => config('app.locale', 'en'),
                    'fallbackLocale' => config('app.fallback_locale', 'en'),
                    'direction' => 'ltr',
                    'availableLocales' => [],
                    'messages' => [],
                ],
            ]);
        }

        $menuService = app(MenuService::class);
        $settingService = app(SettingService::class);
        $adminNotificationService = app(AdminNotificationService::class);
        $localeService = app(LocaleService::class);
        $currentLocale = app()->getLocale();
        $direction = $request->attributes->get('cartxis_direction', $localeService->directionFor($currentLocale));

        // Build menu trees with error handling
        $adminMenu = [];
        $shopMenu = [];
        
        try {
            $adminMenu = $menuService->buildTree('admin');
        } catch (\Exception $e) {
            // Silently fail during migration when table doesn't exist
        }
        
        try {
            $shopMenu = $menuService->buildTree('shop');
        } catch (\Exception $e) {
            // Silently fail during migration when table doesn't exist
        }

        return array_merge(parent::share($request), [
            'name' => config('app.name'),
            'appVersion' => function () {
                try {
                    return app(\Cartxis\System\Services\UpdateService::class)->currentVersion();
                } catch (\Throwable) {
                    return config('app.version');
                }
            },
            'cartxisUpdate' => function () use ($request) {
                if ((! $request->is('admin/*') && ! $request->is('admin')) || ! $request->user('admin')) {
                    return null;
                }

                try {
                    $status = app(\Cartxis\System\Services\UpdateService::class)->check();

                    return [
                        'available' => (bool) ($status['update_available'] ?? false),
                        'latest' => $status['latest']['version'] ?? null,
                        'current' => $status['current'] ?? null,
                    ];
                } catch (\Throwable) {
                    return [
                        'available' => false,
                        'latest' => null,
                        'current' => null,
                    ];
                }
            },
            'csrf_token' => csrf_token(),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
            ],
            'adminNotifications' => function () use ($request, $adminNotificationService) {
                if ((!$request->is('admin/*') && !$request->is('admin')) || !$request->user('admin')) {
                    return [
                        'unread_count' => 0,
                    ];
                }

                try {
                    return [
                        'unread_count' => $adminNotificationService->unreadCountForAdmin((int) $request->user('admin')->id),
                    ];
                } catch (\Exception $e) {
                    return [
                        'unread_count' => 0,
                    ];
                }
            },
            'adminConfig' => function () use ($request, $settingService) {
                // Only load for admin routes
                if (!$request->is('admin/*') && !$request->is('admin')) {
                    return null;
                }
                
                try {
                    return [
                        'logo' => $settingService->get('admin_logo') ?? null,
                        'site_name' => $settingService->get('site_name') ?? config('app.name'),
                    ];
                } catch (\Exception $e) {
                    return null;
                }
            },
            'adminMaintenance' => function () use ($request) {
                if (!$request->is('admin/*') && !$request->is('admin')) {
                    return null;
                }

                try {
                    return [
                        'enabled' => (bool) SystemSetting::get('system.maintenance_enabled', false),
                        'title' => (string) SystemSetting::get('system.maintenance_title', "We'll be back soon!"),
                    ];
                } catch (\Exception $e) {
                    return [
                        'enabled' => false,
                        'title' => "We'll be back soon!",
                    ];
                }
            },
            'adminBootErrors' => function () use ($request) {
                if ((! $request->is('admin/*') && ! $request->is('admin')) || ! $request->user('admin')) {
                    return [];
                }

                return app(\Cartxis\Core\Services\BootErrorRegistry::class)->all();
            },
            // Prebuilt frontends of active extensions/theme (public/extension/{code}/build, public/templates/{slug}/build).
            'cartxisBundles' => fn () => FrontendBundles::bundles(),
            'menu' => [
                'admin' => $adminMenu,
                'shop' => $shopMenu,
            ],
            'flash' => \Inertia\Inertia::always(function () use ($request) {
                return [
                    'success' => $request->session()->get('success'),
                    'error' => $request->session()->get('error'),
                    'warning' => $request->session()->get('warning'),
                    'info' => $request->session()->get('info'),
                    'redirect_url' => $request->session()->get('redirect_url'),
                    'payment_response' => $request->session()->get('payment_response'),
                ];
            }),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'ziggy' => fn () => [
                ...\Illuminate\Support\Facades\Route::current()->originalParameters(),
                'location' => $request->url(),
            ],
            // Currency configuration (shared for admin and frontend)
            'currency' => function () {
                try {
                    $currency = Currency::getDefault();
                    return $currency ? [
                        'code' => $currency->code,
                        'symbol' => $currency->symbol,
                        'symbolPosition' => $currency->symbol_position,
                        'decimalPlaces' => $currency->decimal_places,
                    ] : null;
                } catch (\Exception $e) {
                    return null;
                }
            },
            'i18n' => [
                'locale' => $currentLocale,
                'fallbackLocale' => config('app.fallback_locale', 'en'),
                'direction' => $direction,
                'intlLocale' => $localeService->intlLocale($currentLocale),
                'availableLocales' => $localeService->availableLocales(),
                // Full catalogs for storefront; admin can ignore and stay English in Phase A.
                'messages' => $localeService->uiMessages($currentLocale),
            ],
            // Note: Theme-specific data (theme, contactInfo, socialLinks) is shared
            // by ShareFrontendData middleware via the hook system. Each theme registers
            // only the shared props it needs through its hooks.php file.

        ]);
    }
}
