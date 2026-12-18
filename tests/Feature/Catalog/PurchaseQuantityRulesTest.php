<?php

use Cartxis\Cart\Support\PurchaseQuantityRule;
use Cartxis\Product\Models\Product;
use Cartxis\Shop\Services\CheckoutService;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

function makePurchaseRuleProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'name' => 'Qty Rule Product '.Str::random(5),
        'sku' => 'QTY-'.strtoupper(Str::random(6)),
        'slug' => 'qty-rule-'.Str::lower(Str::random(6)),
        'price' => 25,
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 50,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
        'min_quantity' => 1,
        'max_quantity' => null,
        'qty_increments' => 1,
        'sold_individually' => false,
    ], $overrides));
}

test('purchase quantity rule rejects below minimum', function () {
    $product = makePurchaseRuleProduct(['min_quantity' => 3]);

    expect(PurchaseQuantityRule::validate($product, 2))
        ->toContain('Minimum purchase quantity');
    expect(PurchaseQuantityRule::validate($product, 3))->toBeNull();
});

test('purchase quantity rule rejects above maximum', function () {
    $product = makePurchaseRuleProduct(['max_quantity' => 5]);

    expect(PurchaseQuantityRule::validate($product, 6))
        ->toContain('Maximum purchase quantity');
    expect(PurchaseQuantityRule::validate($product, 5))->toBeNull();
});

test('purchase quantity rule rejects non-multiples of qty increments', function () {
    $product = makePurchaseRuleProduct([
        'min_quantity' => 2,
        'qty_increments' => 2,
    ]);

    expect(PurchaseQuantityRule::validate($product, 3))
        ->toContain('multiples of 2');
    expect(PurchaseQuantityRule::validate($product, 4))->toBeNull();
});

test('sold individually forces max of one', function () {
    $product = makePurchaseRuleProduct([
        'sold_individually' => true,
        'min_quantity' => 5,
        'max_quantity' => 10,
        'qty_increments' => 2,
    ]);

    expect(PurchaseQuantityRule::minQuantity($product))->toBe(1);
    expect(PurchaseQuantityRule::maxQuantity($product))->toBe(1);
    expect(PurchaseQuantityRule::validate($product, 2))
        ->toContain('Maximum purchase quantity');
    expect(PurchaseQuantityRule::validate($product, 1))->toBeNull();
});

test('null max quantity allows any amount above min', function () {
    $product = makePurchaseRuleProduct([
        'min_quantity' => 1,
        'max_quantity' => null,
    ]);

    expect(PurchaseQuantityRule::validate($product, 40))->toBeNull();
});

test('shop cart api rejects below min quantity', function () {
    $product = makePurchaseRuleProduct(['min_quantity' => 2]);

    $response = $this->postJson('/api/cart/add', [
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $response->assertStatus(400)
        ->assertJsonFragment(['message' => "Minimum purchase quantity for {$product->name} is 2"]);
});

test('shop cart api rejects combined quantity above max', function () {
    $product = makePurchaseRuleProduct(['max_quantity' => 3]);

    $this->postJson('/api/cart/add', [
        'product_id' => $product->id,
        'quantity' => 2,
    ])->assertOk();

    $response = $this->postJson('/api/cart/add', [
        'product_id' => $product->id,
        'quantity' => 2,
    ]);

    $response->assertStatus(400)
        ->assertJsonFragment(['message' => "Maximum purchase quantity for {$product->name} is 3"]);
});

test('shop cart api rejects invalid qty increments', function () {
    $product = makePurchaseRuleProduct([
        'min_quantity' => 2,
        'qty_increments' => 2,
    ]);

    $response = $this->postJson('/api/cart/add', [
        'product_id' => $product->id,
        'quantity' => 3,
    ]);

    $response->assertStatus(400);
});

test('shop cart update enforces purchase rules', function () {
    $product = makePurchaseRuleProduct(['max_quantity' => 2]);

    $add = $this->postJson('/api/cart/add', [
        'product_id' => $product->id,
        'quantity' => 1,
    ])->assertOk();

    $itemId = $add->json('items.0.id');

    $this->putJson("/api/cart/update/{$itemId}", [
        'quantity' => 5,
    ])->assertStatus(400);
});

test('checkout validation rejects invalid purchase quantity', function () {
    $product = makePurchaseRuleProduct(['min_quantity' => 4]);

    Session::put('cart', [[
        'product_id' => $product->id,
        'quantity' => 1,
        'price' => $product->price,
        'name' => $product->name,
        'type' => 'simple',
        'requires_shipping' => true,
    ]]);

    $result = app(CheckoutService::class)->validateCheckout([
        'shipping_address' => ['line1' => '1 Test St'],
        'payment_method' => 'cod',
    ]);

    expect($result['success'])->toBeFalse();
    expect(collect($result['errors'] ?? [])->implode(' '))->toContain('Minimum purchase quantity');
});

test('product resource exposes purchase quantity fields', function () {
    $user = \App\Models\User::factory()->create();
    $product = makePurchaseRuleProduct([
        'min_quantity' => 2,
        'max_quantity' => 8,
        'qty_increments' => 2,
        'sold_individually' => false,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/v1/products/{$product->id}");

    if ($response->status() === 404) {
        $response = $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/products/'.$product->slug);
    }

    // Fallback: resource unit-style check if route differs
    if ($response->status() === 404) {
        $payload = (new \Cartxis\API\Http\Resources\ProductResource($product))
            ->toArray(request());

        expect($payload)->toMatchArray([
            'min_quantity' => 2,
            'max_quantity' => 8,
            'qty_increments' => 2,
            'sold_individually' => false,
        ]);

        return;
    }

    $response->assertOk();
    $data = $response->json('data') ?? $response->json();
    expect($data)->toMatchArray([
        'min_quantity' => 2,
        'max_quantity' => 8,
        'qty_increments' => 2,
        'sold_individually' => false,
    ]);
});
