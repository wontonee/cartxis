<?php

use Cartxis\CMS\Models\Block;
use Cartxis\Core\Models\Theme;
use Cartxis\Marketing\Models\Promotion;
use Cartxis\Marketing\Services\PromotionService;
use Cartxis\Product\Models\Brand;
use Cartxis\Product\Models\Category;
use Cartxis\Product\Models\Product;
use Cartxis\Shop\Contracts\ProductRepositoryInterface;
use Cartxis\Shop\Services\CampaignService;
use Cartxis\Shop\Support\StorefrontProductCard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Shop API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register all API routes for the Shop package.
| These routes are loaded by the ShopServiceProvider.
|
*/

Route::group([
    'prefix' => 'api/shop',
    'middleware' => ['api', 'throttle:60,1'],
    'as' => 'api.shop.',
], function () {

    /*
    |--------------------------------------------------------------------------
    | Product API Routes
    |--------------------------------------------------------------------------
    */

    // Products by explicit IDs (used by ProductsGrid block — manual source)
    Route::get('/products/by-ids', function (Request $request) {
        $ids = array_filter(array_map('intval', explode(',', $request->input('ids', ''))));
        if (empty($ids)) {
            return response()->json(['data' => []]);
        }

        $products = Product::query()
            ->select(['id', 'name', 'slug', 'price', 'type', 'main_image_id', 'special_price', 'special_price_from', 'special_price_to'])
            ->with(['mainImage:id,path,thumbnail_path', 'categories'])
            ->where('status', 'enabled')
            ->whereIn('id', $ids)
            ->get();

        // Preserve request order while keeping an Eloquent collection
        $ordered = $products->sortBy(fn (Product $product) => array_search($product->id, $ids, true))->values();

        return response()->json([
            'data' => app(StorefrontProductCard::class)->collection($ordered),
        ]);
    })->name('products.by-ids');

    // Featured products (used by ProductsGrid block — featured source)
    Route::get('/products/featured', function (Request $request) {
        $limit = min((int) $request->input('limit', 8), 24);
        $products = Product::query()
            ->select(['id', 'name', 'slug', 'price', 'type', 'main_image_id', 'special_price', 'special_price_from', 'special_price_to'])
            ->with(['mainImage:id,path,thumbnail_path', 'categories'])
            ->where('status', 'enabled')
            ->where('featured', true)
            ->latest()
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => app(StorefrontProductCard::class)->collection($products),
        ]);
    })->name('products.featured');

    // Latest products (used by ProductsGrid block — latest source)
    Route::get('/products/latest', function (Request $request) {
        $limit = min((int) $request->input('limit', 8), 24);
        $products = Product::query()
            ->select(['id', 'name', 'slug', 'price', 'type', 'main_image_id', 'special_price', 'special_price_from', 'special_price_to'])
            ->with(['mainImage:id,path,thumbnail_path', 'categories'])
            ->where('status', 'enabled')
            ->latest()
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => app(StorefrontProductCard::class)->collection($products),
        ]);
    })->name('products.latest');

    // On-sale products (special_price window and/or targeted catalog/flash promotions)
    Route::get('/products/on-sale', function (Request $request) {
        $limit = min((int) $request->input('limit', 8), 24);
        $promotionService = app(PromotionService::class);
        $productIds = [];
        $categoryIds = [];

        foreach ($promotionService->getActiveStorefrontPromotions() as $promotion) {
            /** @var Promotion $promotion */
            $actions = is_array($promotion->actions) ? $promotion->actions : [];
            $applicableProducts = $actions['applicable_products'] ?? null;
            $applicableCategories = $actions['applicable_categories'] ?? null;

            if (is_array($applicableProducts) && $applicableProducts !== []) {
                $productIds = array_merge($productIds, array_map('intval', $applicableProducts));
            }

            if (is_array($applicableCategories) && $applicableCategories !== []) {
                $categoryIds = array_merge($categoryIds, array_map('intval', $applicableCategories));
            }

            $linkedIds = $promotion->products()->pluck('product_id')->all();
            if ($linkedIds !== []) {
                $productIds = array_merge($productIds, array_map('intval', $linkedIds));
            }
        }

        $products = app(ProductRepositoryInterface::class)->getStorefrontOnSaleProducts(
            $limit,
            array_values(array_unique($productIds)),
            array_values(array_unique($categoryIds))
        );

        return response()->json([
            'data' => app(StorefrontProductCard::class)->collection($products),
        ]);
    })->name('products.on-sale');

    /*
    |--------------------------------------------------------------------------
    | Campaign / homepage deal slots
    |--------------------------------------------------------------------------
    */

    Route::get('/campaign', function () {
        $campaign = app(CampaignService::class)->getActiveCampaign();

        return response()->json([
            'data' => $campaign,
        ]);
    })->name('campaign.show');

    Route::get('/homepage-campaign', function () {
        $activeThemeSlug = Theme::query()
            ->where('is_active', true)
            ->value('slug') ?? (string) config('theme.default', 'cartxis-default');

        $candidates = function (string $identifier) use ($activeThemeSlug): array {
            $slug = trim((string) $activeThemeSlug);
            if ($slug === '') {
                return [$identifier];
            }

            return array_values(array_unique([
                $slug.'-'.$identifier,
                $identifier,
            ]));
        };

        $identifiers = [];
        foreach (['homepage-deal', 'homepage-offer-1', 'homepage-offer-2', 'homepage-marquee'] as $id) {
            foreach ($candidates($id) as $candidate) {
                $identifiers[] = $candidate;
            }
        }

        $blocks = Block::whereIn('identifier', array_values(array_unique($identifiers)))
            ->active()
            ->scheduled()
            ->get()
            ->keyBy('identifier');

        $resolve = function (string $identifier) use ($blocks, $candidates) {
            foreach ($candidates($identifier) as $candidate) {
                $block = $blocks->get($candidate);
                if ($block) {
                    return $block;
                }
            }

            return null;
        };

        $payload = app(CampaignService::class)->getHomepageCampaignPayload(
            $resolve('homepage-deal'),
            $resolve('homepage-offer-1'),
            $resolve('homepage-offer-2'),
            $resolve('homepage-marquee'),
        );

        return response()->json(['data' => $payload]);
    })->name('homepage-campaign');

    /*
    |--------------------------------------------------------------------------
    | Category API Routes
    |--------------------------------------------------------------------------
    */

    // All categories (used by CategoriesGrid block)
    Route::get('/categories', function (Request $request) {
        $limit = min((int) $request->input('limit', 8), 32);
        $categories = Category::select(['id', 'name', 'slug', 'image'])
            ->withCount('products')
            ->oldest('name')
            ->limit($limit)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
                'image_url' => $c->image_url,
                'products_count' => $c->products_count,
            ]);

        return response()->json(['data' => $categories]);
    })->name('categories.index');

    /*
    |--------------------------------------------------------------------------
    | Brands API Routes
    |--------------------------------------------------------------------------
    */

    Route::get('/brands', function (Request $request) {
        $limit = min((int) $request->input('limit', 24), 64);
        $featuredOnly = $request->boolean('featured_only');
        $withProductsOnly = $request->boolean('with_products_only');

        $query = Brand::query()
            ->active()
            ->withCount(['products' => fn ($q) => $q->where('status', 'enabled')])
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($featuredOnly) {
            $query->featured();
        }

        if ($withProductsOnly) {
            $query->whereHas('products', fn ($q) => $q->where('status', 'enabled'));
        }

        $brands = $query->limit($limit)->get()->map(function (Brand $brand) {
            $logo = $brand->logo;
            $logoUrl = null;
            if (is_string($logo) && $logo !== '') {
                $logoUrl = filter_var($logo, FILTER_VALIDATE_URL)
                    ? $logo
                    : Storage::disk('public')->url($logo);
            }

            return [
                'id' => $brand->id,
                'name' => $brand->name,
                'slug' => $brand->slug,
                'logo_url' => $logoUrl,
                'products_count' => (int) $brand->products_count,
            ];
        });

        return response()->json(['data' => $brands]);
    })->name('brands.index');
});
