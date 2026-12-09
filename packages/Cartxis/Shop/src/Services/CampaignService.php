<?php

namespace Cartxis\Shop\Services;

use Cartxis\CMS\Models\Block;
use Cartxis\Marketing\Models\Promotion;
use Cartxis\Marketing\Services\PromotionService;
use Cartxis\Product\Models\Product;
use Cartxis\Shop\Contracts\ProductRepositoryInterface;
use Cartxis\Shop\Support\StorefrontProductCard;

/**
 * Sitewide campaign + typed homepage deal/offer/marquee payloads for themes.
 */
class CampaignService
{
    public function __construct(
        protected PromotionService $promotionService,
        protected ProductRepositoryInterface $productRepository,
        protected StorefrontProductCard $productCard,
    ) {}

    /**
     * Best active sitewide campaign for announce bars / countdowns.
     *
     * @return array<string, mixed>|null
     */
    public function getActiveCampaign(): ?array
    {
        $promotion = $this->selectCampaignPromotion();

        if (! $promotion) {
            return null;
        }

        return $this->mapPromotionToCampaign($promotion);
    }

    /**
     * @return array{
     *     deal_of_the_day: array<string, mixed>|null,
     *     offer_slots: array<int, array<string, mixed>>,
     *     marquee_items: array<int, array<string, mixed>>,
     *     active_campaign: array<string, mixed>|null
     * }
     */
    public function getHomepageCampaignPayload(
        ?Block $dealBlock = null,
        ?Block $offer1Block = null,
        ?Block $offer2Block = null,
        ?Block $marqueeBlock = null,
    ): array {
        return [
            'deal_of_the_day' => $this->resolveDealOfTheDay($dealBlock),
            'offer_slots' => $this->resolveOfferSlots([$offer1Block, $offer2Block]),
            'marquee_items' => $this->resolveMarqueeItems($marqueeBlock),
            'active_campaign' => $this->getActiveCampaign(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveDealOfTheDay(?Block $dealBlock = null): ?array
    {
        $product = null;

        if ($dealBlock) {
            $references = $this->extractProductReferences([$dealBlock]);
            $product = $this->productRepository->resolveProductReferences($references)->first();
        }

        if (! $product) {
            $product = $this->productRepository->getOnSaleProducts(1)->first();
        }

        if (! $product instanceof Product) {
            return null;
        }

        $card = $this->productCard->oneOrNull($product);
        if (! $card) {
            return null;
        }

        $endsAt = $card['active_promotion']['ends_at']
            ?? ($product->special_price_to ? $product->special_price_to->endOfDay()->toIso8601String() : null);

        $card['ends_at'] = $endsAt;

        return $card;
    }

    /**
     * @param  array<int, Block|null>  $blocks
     * @return array<int, array<string, mixed>>
     */
    public function resolveOfferSlots(array $blocks): array
    {
        $slots = [];

        foreach ($blocks as $block) {
            if (! $block) {
                continue;
            }

            $data = $this->decodeBlockData($block);
            $title = $data['title']
                ?? $data['heading']
                ?? $block->title
                ?? null;

            if (! $title && empty($data['href']) && empty($data['url']) && empty($data['link'])) {
                // Still emit a slot when CMS content has a usable label or image.
                if (empty($data['image']) && empty($data['image_url']) && empty($data['label'])) {
                    continue;
                }
            }

            $slots[] = [
                'title' => $title,
                'subtitle' => $data['subtitle'] ?? $data['description'] ?? null,
                'href' => $data['href'] ?? $data['url'] ?? $data['link'] ?? '/products?on_sale=1',
                'label' => $data['label'] ?? $data['badge'] ?? $data['cta_label'] ?? null,
                'price_from' => isset($data['price_from']) ? (float) $data['price_from'] : (isset($data['price']) ? (float) $data['price'] : null),
                'image_url' => $this->normalizeMediaUrl($data['image_url'] ?? $data['image'] ?? null),
            ];
        }

        return array_values($slots);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function resolveMarqueeItems(?Block $marqueeBlock): array
    {
        if (! $marqueeBlock) {
            return [];
        }

        $data = $this->decodeBlockData($marqueeBlock);
        $items = $data['items'] ?? $data['marquee'] ?? null;

        if (is_string($marqueeBlock->content) && ($items === null || $items === [])) {
            $plain = trim(strip_tags($marqueeBlock->content));
            if ($plain !== '' && ! str_starts_with(ltrim($marqueeBlock->content), '{') && ! str_starts_with(ltrim($marqueeBlock->content), '[')) {
                $parts = preg_split('/\s*[|•·]\s*/u', $plain) ?: [];
                $items = array_values(array_filter(array_map('trim', $parts)));
            }
        }

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];
        foreach ($items as $item) {
            if (is_string($item)) {
                $title = trim($item);
                if ($title === '') {
                    continue;
                }
                $normalized[] = [
                    'title' => $title,
                    'href' => null,
                    'label' => null,
                ];

                continue;
            }

            if (! is_array($item)) {
                continue;
            }

            $title = $item['title'] ?? $item['text'] ?? $item['label'] ?? null;
            if (! $title) {
                continue;
            }

            $normalized[] = [
                'title' => (string) $title,
                'href' => $item['href'] ?? $item['url'] ?? $item['link'] ?? null,
                'label' => $item['label'] ?? $item['badge'] ?? null,
            ];
        }

        return $normalized;
    }

    protected function selectCampaignPromotion(): ?Promotion
    {
        $promotions = $this->promotionService->getActiveStorefrontPromotions();

        $flash = $promotions->first(function (Promotion $promotion) {
            return $promotion->type === Promotion::TYPE_FLASH_SALE
                && ($promotion->show_countdown || $promotion->end_date !== null);
        });

        if ($flash) {
            return $flash;
        }

        return $promotions->first(function (Promotion $promotion) {
            return $promotion->type === Promotion::TYPE_CATALOG_RULE
                && ($promotion->show_badge || $promotion->show_countdown || $promotion->badge_text || $promotion->end_date);
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapPromotionToCampaign(Promotion $promotion): array
    {
        $actions = is_array($promotion->actions) ? $promotion->actions : [];

        $discountLabel = $actions['discount_label']
            ?? $promotion->badge_text
            ?? $this->defaultDiscountLabel($promotion);

        return [
            'title' => $promotion->name,
            'subtitle' => $promotion->description,
            'cta_label' => $actions['cta_label'] ?? 'Shop sale',
            'cta_url' => $actions['cta_url'] ?? '/products?on_sale=1',
            'ends_at' => $promotion->end_date?->toIso8601String(),
            'discount_label' => $discountLabel,
            'promotion_id' => $promotion->id,
            'show_countdown' => (bool) $promotion->show_countdown,
            'seconds_remaining' => $promotion->seconds_remaining,
        ];
    }

    protected function defaultDiscountLabel(Promotion $promotion): ?string
    {
        if ($promotion->discount_type === Promotion::DISCOUNT_PERCENTAGE) {
            return rtrim(rtrim(number_format((float) $promotion->discount_value, 2), '0'), '.').'% OFF';
        }

        if ($promotion->discount_type === Promotion::DISCOUNT_FIXED_AMOUNT) {
            return 'Save '.rtrim(rtrim(number_format((float) $promotion->discount_value, 2), '0'), '.');
        }

        return null;
    }

    /**
     * @param  array<int, Block|null>  $blocks
     * @return array<int, array{type: string, value: int|string}>
     */
    protected function extractProductReferences(array $blocks): array
    {
        $references = [];

        foreach ($blocks as $block) {
            if (! $block) {
                continue;
            }

            $content = $this->decodeBlockData($block);

            if (! empty($content['product_id'])) {
                $references[] = ['type' => 'id', 'value' => (int) $content['product_id']];
            } elseif (! empty($content['product_slug'])) {
                $references[] = ['type' => 'slug', 'value' => (string) $content['product_slug']];
            }
        }

        return $references;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeBlockData(Block $block): array
    {
        $decoded = json_decode((string) $block->content, true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function normalizeMediaUrl(mixed $path): ?string
    {
        if (! is_string($path) || $path === '') {
            return null;
        }

        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return $path;
        }

        return asset('storage/'.ltrim($path, '/'));
    }
}
