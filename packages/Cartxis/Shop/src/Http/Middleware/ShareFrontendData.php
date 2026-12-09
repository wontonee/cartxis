<?php

namespace Cartxis\Shop\Http\Middleware;

use Cartxis\CMS\Services\StorefrontMenuService;
use Cartxis\Core\Models\Theme;
use Cartxis\Core\Services\SettingService;
use Cartxis\Shop\Repositories\CategoryRepository;
use Cartxis\Shop\Services\CampaignService;
use Cartxis\UIEditor\Models\GlobalRegion;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ShareFrontendData
{
    protected $categoryRepository;

    protected $settingService;

    public function __construct(
        CategoryRepository $categoryRepository,
        SettingService $settingService,
        protected StorefrontMenuService $menuService,
    ) {
        $this->categoryRepository = $categoryRepository;
        $this->settingService = $settingService;
    }

    /**
     * Handle an incoming request.
     *
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        // Only apply to non-admin routes
        if ($request->is('admin/*') || $request->is('admin')) {
            return $next($request);
        }

        // Core frontend data (shared across ALL themes)
        $sharedData = [
            'siteConfig' => [
                'name' => $this->settingService->get('site_name') ?? config('app.name'),
                'url' => config('app.url'),
                'description' => $this->settingService->get('site_tagline') ?? 'Cartxis E-commerce Platform',
                'logo' => $this->settingService->get('site_logo') ?? null,
                'favicon' => $this->settingService->get('site_favicon') ?? null,
            ],

            // Share categories for header navigation
            'categories' => function () {
                try {
                    return $this->categoryRepository->getRootCategories()
                        ->load(['children' => fn ($q) => $q->where('status', 'enabled')->orderBy('sort_order')])
                        ->map(function ($category) {
                            return [
                                'id' => $category->id,
                                'name' => $category->name,
                                'slug' => $category->slug,
                                'description' => $category->description,
                                'image' => $category->image,
                                'products_count' => $category->products()->count(),
                                'children' => $category->children->map(fn ($child) => [
                                    'id' => $child->id,
                                    'name' => $child->name,
                                    'slug' => $child->slug,
                                ])->values()->all(),
                            ];
                        })
                        ->values()
                        ->all();
                } catch (\Exception $e) {
                    // Silent fail during migrations
                }

                return [];
            },

            // Storefront menus — server-rendered so headers work without waiting on axios
            'storefrontMenus' => fn () => $this->menuService->getAllMenus(),

            // Theme basics (name, slug, settings) — needed by all themes
            'theme' => function () {
                try {
                    $theme = Theme::where('is_active', true)->first();
                    if ($theme) {
                        $configSettings = $theme->getConfig()['settings'] ?? [];
                        $defaultSettings = is_array($configSettings)
                            ? $this->flattenSettings($configSettings)
                            : [];

                        $databaseSettings = is_array($theme->settings)
                            ? $this->flattenSettings($theme->settings)
                            : [];

                        $settings = $this->normalizeThemeSettings(array_merge($defaultSettings, $databaseSettings));

                        return [
                            'name' => $theme->name,
                            'slug' => $theme->slug,
                            'settings' => $settings,
                        ];
                    }
                } catch (\Exception $e) {
                    // Silent fail during migrations
                }

                return null;
            },

            // Published global regions (header / footer)
            'headerRegion' => function () {
                try {
                    $region = GlobalRegion::where('slug', 'main-header')
                        ->where('status', 'published')
                        ->first();
                    if ($region && $region->published_layout_data) {
                        return $region->published_layout_data;
                    }
                } catch (\Exception $e) {
                }

                return null;
            },

            'footerRegion' => function () {
                try {
                    $region = GlobalRegion::where('slug', 'main-footer')
                        ->where('status', 'published')
                        ->first();
                    if ($region && $region->published_layout_data) {
                        return $region->published_layout_data;
                    }
                } catch (\Exception $e) {
                }

                return null;
            },

            // Sitewide Marketing campaign for announce bars / countdowns
            'activeCampaign' => function () {
                try {
                    return app(CampaignService::class)->getActiveCampaign();
                } catch (\Exception $e) {
                    return null;
                }
            },
        ];

        // Let the active theme register additional shared props via hooks.
        // Each theme's hooks.php can add its own data (contactInfo, socialLinks, etc.)
        // without polluting the global middleware or affecting other themes.
        //
        // Usage in theme hooks.php:
        //   add_filter('theme.shared_data', function ($data) {
        //       $data['contactInfo'] = fn () => [...];
        //       $data['socialLinks'] = fn () => [...];
        //       return $data;
        //   });
        try {
            $sharedData = apply_filters('theme.shared_data', $sharedData);
        } catch (\Exception $e) {
            // Silent fail if hooks not loaded yet
        }

        Inertia::share($sharedData);

        return $next($request);
    }

    /**
     * Flatten nested settings array to dot-notation keys.
     * DB may store {"colors":{"primary":"#fff"}} — frontend expects flat keys like "colors.primary".
     */
    protected function flattenSettings(array $settings, string $prefix = ''): array
    {
        $flat = [];
        foreach ($settings as $key => $value) {
            $fullKey = $prefix === '' ? $key : $prefix.'.'.$key;
            if (is_array($value) && ! array_is_list($value)) {
                $flat = array_merge($flat, $this->flattenSettings($value, $fullKey));
            } else {
                $flat[$fullKey] = $value;
            }
        }

        return $flat;
    }

    protected function normalizeThemeSettings(array $settings): array
    {
        $aliases = [
            'colors.primary' => 'colors.primary_color',
            'colors.secondary' => 'colors.secondary_color',
            'colors.accent' => 'colors.accent_color',
            'colors.success' => 'colors.success_color',
            'colors.danger' => 'colors.danger_color',
            'colors.warning' => 'colors.warning_color',
            'colors.info' => 'colors.info_color',
            'typography.font_family' => 'typography.body_font',
        ];

        foreach ($aliases as $canonical => $alias) {
            if (! array_key_exists($canonical, $settings) && array_key_exists($alias, $settings)) {
                $settings[$canonical] = $settings[$alias];
            }

            if (! array_key_exists($alias, $settings) && array_key_exists($canonical, $settings)) {
                $settings[$alias] = $settings[$canonical];
            }
        }

        return $settings;
    }
}
