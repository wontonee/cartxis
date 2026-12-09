<?php

namespace Cartxis\Shop\Services;

use Cartxis\CMS\Models\Block;
use Cartxis\Core\Models\Theme;
use Cartxis\Product\Models\Product;
use Cartxis\Shop\Contracts\CategoryRepositoryInterface;
use Cartxis\Shop\Contracts\ProductRepositoryInterface;
use Illuminate\Support\Collection;

class HomeService extends ShopService
{
    /**
     * @var ProductRepositoryInterface
     */
    protected $productRepository;

    /**
     * @var CategoryRepositoryInterface
     */
    protected $categoryRepository;

    /**
     * Create a new service instance.
     */
    public function __construct(
        ProductRepositoryInterface $productRepository,
        CategoryRepositoryInterface $categoryRepository
    ) {
        $this->productRepository = $productRepository;
        $this->categoryRepository = $categoryRepository;
    }

    /**
     * Get homepage data.
     *
     * @return array
     */
    public function getHomepageData()
    {
        try {
            $featuredCount = config('shop.homepage.featured_products_count', 12);
            $activeThemeSlug = Theme::query()
                ->where('is_active', true)
                ->value('slug') ?? (string) config('theme.default', 'cartxis-default');

            $identifierCandidates = function (string $identifier) use ($activeThemeSlug): array {
                $slug = trim((string) $activeThemeSlug);

                if ($slug === '') {
                    return [$identifier];
                }

                return array_values(array_unique([
                    $slug.'-'.$identifier,
                    $identifier,
                ]));
            };

            // Primary hero identifier is configurable; fall back to existing demo identifiers.
            $primaryHeroIdentifier = (string) config('shop.homepage.hero_block_identifier', 'homepage-hero');
            $configuredHeroIdentifiers = config('shop.homepage.hero_block_identifiers');
            if (! is_array($configuredHeroIdentifiers)) {
                $configuredHeroIdentifiers = [];
            }

            $baseHeroCandidates = array_values(array_unique(array_filter(array_merge(
                $configuredHeroIdentifiers,
                [
                    $primaryHeroIdentifier,
                    'homepage-hero',
                    'homepage-hero-2',
                    'homepage-hero-3',
                    'fashion-hero-banner',
                    'fashion-hero-banner-2',
                ]
            ))));

            $baseBlockIdentifiers = [
                'homepage-deal',
                'homepage-features',
                'homepage-testimonials',
                'homepage-brands',
                'homepage-banner',
                'homepage-offer-1',
                'homepage-offer-2',
                'homepage-marquee',
            ];

            $heroCandidateGroups = array_map($identifierCandidates, $baseHeroCandidates);

            $sectionCandidateGroups = [];
            foreach ($baseBlockIdentifiers as $identifier) {
                $sectionCandidateGroups[$identifier] = $identifierCandidates($identifier);
            }

            $blockIdentifiers = [];
            foreach ($heroCandidateGroups as $candidates) {
                foreach ($candidates as $identifier) {
                    $blockIdentifiers[] = $identifier;
                }
            }
            foreach ($sectionCandidateGroups as $candidates) {
                foreach ($candidates as $identifier) {
                    $blockIdentifiers[] = $identifier;
                }
            }
            $blockIdentifiers = array_values(array_unique($blockIdentifiers));

            // Version cache key by CMS block updates so homepage banners update immediately.
            $blocksUpdatedAt = Block::whereIn('identifier', $blockIdentifiers)->max('updated_at');
            $blocksVersion = $blocksUpdatedAt ? (int) strtotime((string) $blocksUpdatedAt) : 0;

            return $this->remember('homepage.data.v6.'.$activeThemeSlug.'.'.$blocksVersion, 3600, function () use ($featuredCount, $blockIdentifiers, $heroCandidateGroups, $sectionCandidateGroups) {
                // Get active CMS blocks for homepage
                $blocks = Block::whereIn('identifier', $blockIdentifiers)
                    ->active()
                    ->scheduled()
                    ->get()
                    ->keyBy('identifier');

                $resolveBlock = function (array $candidates) use ($blocks) {
                    foreach ($candidates as $identifier) {
                        $block = $blocks->get($identifier);
                        if ($block) {
                            return $block;
                        }
                    }

                    return null;
                };

                $heroBlocks = [];
                foreach ($heroCandidateGroups as $candidates) {
                    $block = $resolveBlock($candidates);
                    if ($block) {
                        $heroBlocks[] = $block;
                    }
                }

                $heroBlock = $heroBlocks[0] ?? null;

                $dealBlock = $resolveBlock($sectionCandidateGroups['homepage-deal'] ?? []);
                $featuresBlock = $resolveBlock($sectionCandidateGroups['homepage-features'] ?? []);
                $testimonialsBlock = $resolveBlock($sectionCandidateGroups['homepage-testimonials'] ?? []);
                $brandsBlock = $resolveBlock($sectionCandidateGroups['homepage-brands'] ?? []);
                $bannerBlock = $resolveBlock($sectionCandidateGroups['homepage-banner'] ?? []);
                $offer1Block = $resolveBlock($sectionCandidateGroups['homepage-offer-1'] ?? []);
                $offer2Block = $resolveBlock($sectionCandidateGroups['homepage-offer-2'] ?? []);
                $marqueeBlock = $resolveBlock($sectionCandidateGroups['homepage-marquee'] ?? []);

                // Get categories with product counts
                $categories = $this->categoryRepository->getRootCategories()
                    ->map(function ($category) {
                        return [
                            'id' => $category->id,
                            'name' => $category->name,
                            'slug' => $category->slug,
                            'description' => $category->description,
                            'image' => $category->image,
                            'products_count' => $category->products()->count(),
                        ];
                    })
                    ->values()
                    ->all();

                // Convert to plain arrays before caching so appended attributes
                // (image, in_stock, etc.) are computed now, not after deserialization.
                $toProductArray = fn ($collection) => $collection->map(function ($product) {
                    $data = $product->toArray();

                    if ($product->relationLoaded('categories')) {
                        $data['categories'] = $product->categories
                            ->map(fn ($category) => [
                                'id' => $category->id,
                                'name' => $category->name,
                                'slug' => $category->slug,
                            ])
                            ->values()
                            ->all();
                    }

                    return $data;
                })->values()->all();

                $featuredProducts = config('shop.homepage.show_featured_products', true)
                    ? $this->productRepository->getFeaturedProducts($featuredCount)
                    : collect([]);

                $newProducts = config('shop.homepage.show_new_products', true)
                    ? $this->productRepository->getNewProducts($featuredCount)
                    : collect([]);

                $onSaleProducts = $this->productRepository->getOnSaleProducts(8);

                $heroReferences = $this->extractProductReferencesFromBlocks($heroBlocks);
                $heroProducts = $this->resolveLinkedProducts(
                    $heroReferences,
                    $featuredProducts,
                    3
                );

                $offerReferences = $this->extractProductReferencesFromBlocks([
                    $offer1Block,
                    $offer2Block,
                ]);
                $offerProducts = $this->resolveLinkedProducts(
                    $offerReferences,
                    $onSaleProducts->isNotEmpty() ? $onSaleProducts : $featuredProducts,
                    2
                );

                $bannerReferences = $this->extractProductReferencesFromBlocks([$bannerBlock]);
                $bannerProduct = $this->resolveLinkedProducts(
                    $bannerReferences,
                    $featuredProducts,
                    1
                )->first();

                $campaignPayload = app(CampaignService::class)
                    ->getHomepageCampaignPayload(
                        $dealBlock,
                        $offer1Block,
                        $offer2Block,
                        $marqueeBlock,
                    );

                return [
                    'featured_products' => $toProductArray($featuredProducts),

                    'new_products' => $toProductArray($newProducts),

                    'hero_products' => $toProductArray($heroProducts),

                    'offer_products' => $toProductArray($offerProducts),

                    'banner_product' => $bannerProduct
                        ? ($toProductArray(collect([$bannerProduct]))[0] ?? null)
                        : null,

                    // Typed homepage campaign contract for any theme
                    'deal_of_the_day' => $campaignPayload['deal_of_the_day'],
                    'offer_slots' => $campaignPayload['offer_slots'],
                    'marquee_items' => $campaignPayload['marquee_items'],
                    'active_campaign' => $campaignPayload['active_campaign'],

                    'categories' => $categories,

                    'blocks' => [
                        'hero' => $heroBlock ? [
                            'id' => $heroBlock->id,
                            'title' => $heroBlock->title,
                            'content' => $heroBlock->content,
                            'type' => $heroBlock->type,
                            'data' => $heroBlock->type === 'banner' ? json_decode($heroBlock->content, true) : null,
                        ] : null,
                        'hero_slides' => ! empty($heroBlocks) ? array_values(array_map(function ($block) {
                            return [
                                'id' => $block->id,
                                'title' => $block->title,
                                'content' => $block->content,
                                'type' => $block->type,
                                'data' => $block->type === 'banner' ? json_decode($block->content, true) : null,
                            ];
                        }, $heroBlocks)) : [],
                        'deal' => $dealBlock ? [
                            'id' => $dealBlock->id,
                            'title' => $dealBlock->title,
                            'content' => $dealBlock->content,
                            'type' => $dealBlock->type,
                        ] : null,
                        'features' => $featuresBlock ? [
                            'id' => $featuresBlock->id,
                            'title' => $featuresBlock->title,
                            'content' => $featuresBlock->content,
                            'type' => $featuresBlock->type,
                        ] : null,
                        'testimonials' => $testimonialsBlock ? [
                            'id' => $testimonialsBlock->id,
                            'title' => $testimonialsBlock->title,
                            'content' => $testimonialsBlock->content,
                            'type' => $testimonialsBlock->type,
                        ] : null,
                        'brands' => $brandsBlock ? [
                            'id' => $brandsBlock->id,
                            'title' => $brandsBlock->title,
                            'content' => $brandsBlock->content,
                            'type' => $brandsBlock->type,
                        ] : null,
                        'banner' => $bannerBlock ? [
                            'id' => $bannerBlock->id,
                            'title' => $bannerBlock->title,
                            'content' => $bannerBlock->content,
                            'type' => $bannerBlock->type,
                            'data' => json_decode($bannerBlock->content, true),
                        ] : null,
                        'offer_1' => $offer1Block ? [
                            'id' => $offer1Block->id,
                            'title' => $offer1Block->title,
                            'content' => $offer1Block->content,
                            'type' => $offer1Block->type,
                            'data' => json_decode($offer1Block->content, true),
                        ] : null,
                        'offer_2' => $offer2Block ? [
                            'id' => $offer2Block->id,
                            'title' => $offer2Block->title,
                            'content' => $offer2Block->content,
                            'type' => $offer2Block->type,
                            'data' => json_decode($offer2Block->content, true),
                        ] : null,
                        'marquee' => $marqueeBlock ? [
                            'id' => $marqueeBlock->id,
                            'title' => $marqueeBlock->title,
                            'content' => $marqueeBlock->content,
                            'type' => $marqueeBlock->type,
                        ] : null,
                    ],
                ];
            });
        } catch (\Exception $e) {
            $this->handleException($e, 'Error fetching homepage data');
        }
    }

    /**
     * Get featured products.
     *
     * @param  int  $limit
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getFeaturedProducts($limit = null)
    {
        try {
            $limit = $limit ?? config('shop.homepage.featured_products_count', 12);

            return $this->remember("featured_products.{$limit}", 3600, function () use ($limit) {
                return $this->productRepository->getFeaturedProducts($limit);
            });
        } catch (\Exception $e) {
            $this->handleException($e, 'Error fetching featured products');
        }
    }

    /**
     * Get new products.
     *
     * @param  int  $limit
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getNewProducts($limit = null)
    {
        try {
            $limit = $limit ?? config('shop.homepage.featured_products_count', 12);

            return $this->remember("new_products.{$limit}", 1800, function () use ($limit) {
                return $this->productRepository->getNewProducts($limit);
            });
        } catch (\Exception $e) {
            $this->handleException($e, 'Error fetching new products');
        }
    }

    /**
     * Clear homepage cache.
     *
     * @return void
     */
    public function clearCache()
    {
        $this->forget('homepage.data');
        $this->forget('featured_products.*');
        $this->forget('new_products.*');
    }

    /**
     * @param  array<int, Block|null>  $blocks
     * @return array<int, array{type: string, value: int|string}>
     */
    protected function extractProductReferencesFromBlocks(array $blocks): array
    {
        $references = [];

        foreach ($blocks as $block) {
            if (! $block) {
                continue;
            }

            $content = json_decode((string) $block->content, true);

            if (! is_array($content)) {
                continue;
            }

            if (! empty($content['product_id'])) {
                $references[] = ['type' => 'id', 'value' => (int) $content['product_id']];
            } elseif (! empty($content['product_slug'])) {
                $references[] = ['type' => 'slug', 'value' => (string) $content['product_slug']];
            }
        }

        return $references;
    }

    /**
     * @param  array<int, array{type: string, value: int|string}>  $references
     * @param  Collection<int, Product>  $fallback
     * @return Collection<int, Product>
     */
    protected function resolveLinkedProducts(array $references, $fallback, int $limit)
    {
        $products = $references === []
            ? collect()
            : $this->productRepository->resolveProductReferences($references);

        foreach ($fallback as $product) {
            if ($products->count() >= $limit) {
                break;
            }

            if (! $products->contains('id', $product->id)) {
                $products->push($product);
            }
        }

        return $products->take($limit)->values();
    }
}
