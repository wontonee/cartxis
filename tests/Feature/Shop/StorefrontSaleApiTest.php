<?php

use Cartxis\CMS\Models\Block;
use Cartxis\Marketing\Models\Promotion;
use Cartxis\Product\Models\Brand;
use Cartxis\Product\Models\Product;
use Illuminate\Support\Str;

function makeSaleProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'name' => 'Sale Product '.Str::random(5),
        'sku' => 'SKU-'.strtoupper(Str::random(6)),
        'slug' => 'sale-product-'.Str::lower(Str::random(6)),
        'price' => 100,
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 10,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
        'featured' => true,
    ], $overrides));
}

function makeSalePromotion(array $overrides = []): Promotion
{
    return Promotion::create(array_merge([
        'name' => 'Flash '.Str::random(4),
        'description' => 'Test campaign',
        'type' => Promotion::TYPE_FLASH_SALE,
        'discount_type' => Promotion::DISCOUNT_PERCENTAGE,
        'discount_value' => 50,
        'is_active' => true,
        'priority' => 10,
        'show_badge' => true,
        'badge_text' => '50% OFF',
        'show_countdown' => true,
        'start_date' => now()->subDay(),
        'end_date' => now()->addDays(3),
        'actions' => [
            'cta_label' => 'Shop the sale',
            'cta_url' => '/products?on_sale=1',
        ],
    ], $overrides));
}

test('featured products include special_price and effective_price', function () {
    $product = makeSaleProduct([
        'special_price' => 70,
        'special_price_from' => now()->subDay()->toDateString(),
        'special_price_to' => now()->addDay()->toDateString(),
    ]);

    $response = $this->getJson('/api/shop/products/featured?limit=12');

    $response->assertOk();
    $card = collect($response->json('data'))->firstWhere('id', $product->id);

    expect($card)->not->toBeNull()
        ->and($card['special_price'])->toEqual(70)
        ->and($card['effective_price'])->toEqual(70)
        ->and($card['discount_percent'])->toEqual(30)
        ->and($card['formatted_effective_price'])->not->toBeEmpty();
});

test('featured products still work when there is no special price', function () {
    $product = makeSaleProduct([
        'special_price' => null,
    ]);

    $response = $this->getJson('/api/shop/products/featured?limit=12');

    $response->assertOk();
    $card = collect($response->json('data'))->firstWhere('id', $product->id);

    expect($card)->not->toBeNull()
        ->and($card['special_price'])->toBeNull()
        ->and($card['effective_price'])->toEqual(100)
        ->and($card['discount_percent'])->toEqual(0)
        ->and($card['active_promotion'])->toBeNull();
});

test('expired special_price is not treated as active on grid cards', function () {
    $product = makeSaleProduct([
        'special_price' => 50,
        'special_price_from' => now()->subDays(10)->toDateString(),
        'special_price_to' => now()->subDay()->toDateString(),
    ]);

    $response = $this->getJson('/api/shop/products/by-ids?ids='.$product->id);

    $response->assertOk();
    $card = $response->json('data.0');

    expect($card['special_price'])->toBeNull()
        ->and($card['effective_price'])->toEqual(100)
        ->and($card['discount_percent'])->toEqual(0);
});

test('catalog and flash promotions attach badge and ends_at on product cards', function () {
    $product = makeSaleProduct();
    $promotion = makeSalePromotion([
        'actions' => [
            'applicable_products' => [$product->id],
            'cta_label' => 'Shop the sale',
            'cta_url' => '/products?on_sale=1',
        ],
    ]);

    $response = $this->getJson('/api/shop/products/by-ids?ids='.$product->id);

    $response->assertOk();
    $card = $response->json('data.0');

    expect($card['active_promotion'])->not->toBeNull()
        ->and($card['active_promotion']['id'])->toBe($promotion->id)
        ->and($card['active_promotion']['badge_text'])->toBe('50% OFF')
        ->and($card['active_promotion']['show_countdown'])->toBeTrue()
        ->and($card['active_promotion']['ends_at'])->not->toBeNull()
        ->and($card['effective_price'])->toEqual(50)
        ->and($card['discount_percent'])->toEqual(50);
});

test('on-sale endpoint returns active special_price products', function () {
    $onSale = makeSaleProduct([
        'featured' => false,
        'special_price' => 80,
        'special_price_from' => now()->subDay()->toDateString(),
        'special_price_to' => now()->addDay()->toDateString(),
    ]);
    $regular = makeSaleProduct([
        'featured' => false,
        'special_price' => null,
    ]);

    $response = $this->getJson('/api/shop/products/on-sale?limit=24');

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($onSale->id)
        ->and($ids)->not->toContain($regular->id);
});

test('on-sale endpoint includes products targeted by flash promotions', function () {
    $product = makeSaleProduct([
        'featured' => false,
        'special_price' => null,
    ]);
    makeSalePromotion([
        'actions' => [
            'applicable_products' => [$product->id],
        ],
    ]);

    $response = $this->getJson('/api/shop/products/on-sale?limit=24');

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->toContain($product->id);
});

test('campaign endpoint prefers active flash sale', function () {
    makeSalePromotion([
        'name' => 'Catalog Deal',
        'type' => Promotion::TYPE_CATALOG_RULE,
        'priority' => 1,
        'show_countdown' => false,
        'badge_text' => '10% OFF',
        'discount_value' => 10,
    ]);
    $flash = makeSalePromotion([
        'name' => 'Mega Flash',
        'type' => Promotion::TYPE_FLASH_SALE,
        'priority' => 5,
        'discount_value' => 40,
        'badge_text' => '40% OFF',
    ]);

    $response = $this->getJson('/api/shop/campaign');

    $response->assertOk()
        ->assertJsonPath('data.promotion_id', $flash->id)
        ->assertJsonPath('data.title', 'Mega Flash')
        ->assertJsonPath('data.cta_label', 'Shop the sale')
        ->assertJsonPath('data.discount_label', '40% OFF');

    expect($response->json('data.ends_at'))->not->toBeNull()
        ->and($response->json('data.seconds_remaining'))->toBeGreaterThan(0);
});

test('homepage-campaign returns typed deal offer and marquee slots', function () {
    $product = makeSaleProduct([
        'special_price' => 60,
        'special_price_from' => now()->subDay()->toDateString(),
        'special_price_to' => now()->addDays(2)->toDateString(),
    ]);

    Block::query()->create([
        'identifier' => 'homepage-deal',
        'title' => 'Deal of the day',
        'type' => 'banner',
        'content' => json_encode(['product_id' => $product->id]),
        'status' => 'active',
    ]);
    Block::query()->create([
        'identifier' => 'homepage-offer-1',
        'title' => 'Offer one',
        'type' => 'banner',
        'content' => json_encode([
            'title' => 'Laptops from',
            'href' => '/products?on_sale=1',
            'price_from' => 21999,
            'label' => 'Hot',
        ]),
        'status' => 'active',
    ]);
    Block::query()->create([
        'identifier' => 'homepage-marquee',
        'title' => 'Marquee',
        'type' => 'html',
        'content' => json_encode([
            'items' => [
                ['title' => 'Free delivery', 'href' => '/shipping'],
                'Up to 50% OFF',
            ],
        ]),
        'status' => 'active',
    ]);

    $response = $this->getJson('/api/shop/homepage-campaign');

    $response->assertOk();
    expect($response->json('data.deal_of_the_day.id'))->toBe($product->id)
        ->and($response->json('data.deal_of_the_day.ends_at'))->not->toBeNull()
        ->and($response->json('data.offer_slots.0.title'))->toBe('Laptops from')
        ->and($response->json('data.offer_slots.0.price_from'))->toEqual(21999)
        ->and($response->json('data.marquee_items.0.title'))->toBe('Free delivery')
        ->and($response->json('data.marquee_items.1.title'))->toBe('Up to 50% OFF');
});

test('brands endpoint returns logo_url and products_count filters', function () {
    $withProducts = Brand::create([
        'name' => 'Acme '.Str::random(4),
        'slug' => 'acme-'.Str::lower(Str::random(4)),
        'logo' => 'brands/acme.png',
        'is_featured' => true,
        'status' => true,
        'sort_order' => 1,
    ]);
    $empty = Brand::create([
        'name' => 'Empty '.Str::random(4),
        'slug' => 'empty-'.Str::lower(Str::random(4)),
        'is_featured' => false,
        'status' => true,
        'sort_order' => 2,
    ]);

    makeSaleProduct([
        'brand_id' => $withProducts->id,
        'featured' => false,
    ]);

    $all = $this->getJson('/api/shop/brands?limit=50');
    $all->assertOk();
    $acme = collect($all->json('data'))->firstWhere('id', $withProducts->id);
    expect($acme)->not->toBeNull()
        ->and($acme['logo_url'])->toContain('brands/acme.png')
        ->and($acme['products_count'])->toBeGreaterThan(0);

    $featured = $this->getJson('/api/shop/brands?featured_only=1&limit=50');
    $featuredIds = collect($featured->json('data'))->pluck('id');
    expect($featuredIds)->toContain($withProducts->id)
        ->and($featuredIds)->not->toContain($empty->id);

    $withOnly = $this->getJson('/api/shop/brands?with_products_only=1&limit=50');
    $withIds = collect($withOnly->json('data'))->pluck('id');
    expect($withIds)->toContain($withProducts->id)
        ->and($withIds)->not->toContain($empty->id);
});
