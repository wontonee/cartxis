<?php

namespace Cartxis\Shop\Support;

use Cartxis\Core\Models\Currency;
use Cartxis\Marketing\Services\PromotionService;
use Cartxis\Product\Models\Product;
use Illuminate\Support\Collection;

/**
 * Serializes products for storefront grids and homepage deal cards.
 */
class StorefrontProductCard
{
    public function __construct(
        protected PromotionService $promotionService
    ) {}

    /**
     * @param  Collection<int, Product>|iterable<int, Product>  $products
     * @return array<int, array<string, mixed>>
     */
    public function collection(iterable $products): array
    {
        $collection = $products instanceof Collection
            ? $products->values()
            : collect($products)->values();

        if ($collection->isEmpty()) {
            return [];
        }

        // Prefer Eloquent\Collection::loadMissing when available.
        if (method_exists($collection, 'loadMissing')) {
            $collection->loadMissing(['mainImage', 'categories']);
        } else {
            $collection->each(function ($product) {
                if ($product instanceof Product) {
                    $product->loadMissing(['mainImage', 'categories']);
                }
            });
        }

        $this->promotionService->applyPromotionsToProducts($collection);

        $currency = Currency::getDefault();
        $symbol = $currency?->symbol ?? '₹';
        $decimals = $currency?->decimal_places ?? 2;

        return $collection
            ->map(fn (Product $product) => $this->one($product, $symbol, $decimals))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function oneOrNull(?Product $product): ?array
    {
        if (! $product) {
            return null;
        }

        $cards = $this->collection(collect([$product]));

        return $cards[0] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function one(Product $product, ?string $symbol = null, ?int $decimals = null): array
    {
        if ($symbol === null || $decimals === null) {
            $currency = Currency::getDefault();
            $symbol = $symbol ?? ($currency?->symbol ?? '₹');
            $decimals = $decimals ?? ($currency?->decimal_places ?? 2);
        }

        $basePrice = (float) $product->price;
        $specialPrice = $product->hasSpecialPrice() ? (float) $product->special_price : null;
        $promoPrice = isset($product->promotional_price)
            ? (float) $product->promotional_price
            : null;

        $effectiveCandidates = array_filter(
            [$specialPrice, $promoPrice],
            static fn ($value) => $value !== null && $value >= 0
        );

        $effectivePrice = $effectiveCandidates === []
            ? $basePrice
            : min($effectiveCandidates);

        $discountPercent = 0.0;
        if ($basePrice > 0 && $effectivePrice < $basePrice) {
            $discountPercent = round((($basePrice - $effectivePrice) / $basePrice) * 100, 2);
        }

        $isQuote = $product->type === Product::TYPE_QUOTE;

        $card = [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'type' => $product->type,
            'price' => $basePrice,
            'thumbnail' => $this->thumbnailUrl($product),
            'formatted_price' => $isQuote
                ? 'Price on request'
                : $symbol.number_format($basePrice, $decimals),
            'special_price' => $specialPrice,
            'special_price_from' => $product->special_price_from
                ? $product->special_price_from->toDateString()
                : null,
            'special_price_to' => $product->special_price_to
                ? $product->special_price_to->toDateString()
                : null,
            'effective_price' => $isQuote ? null : $effectivePrice,
            'discount_percent' => $isQuote ? 0 : $discountPercent,
            'formatted_effective_price' => $isQuote
                ? 'Price on request'
                : $symbol.number_format((float) $effectivePrice, $decimals),
            'active_promotion' => null,
        ];

        if (! empty($product->active_promotion) && is_array($product->active_promotion)) {
            $card['active_promotion'] = $product->active_promotion;
        }

        return $card;
    }

    protected function thumbnailUrl(Product $product): ?string
    {
        $image = $product->mainImage;
        if (! $image) {
            return null;
        }

        $path = $image->thumbnail_path ?? $image->path;
        if (! $path) {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        return asset('storage/'.$path);
    }
}
