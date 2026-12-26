<?php

use App\Models\User;
use Cartxis\Product\Models\Product;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

function makeApiTestProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'name' => 'API Cart Product '.Str::random(5),
        'sku' => 'API-'.strtoupper(Str::random(6)),
        'slug' => 'api-cart-'.Str::lower(Str::random(6)),
        'price' => 19.99,
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 25,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
    ], $overrides));
}

test('named api rate limiter is registered', function () {
    expect(RateLimiter::limiter('api'))->not->toBeNull();
});

test('api rate limiter uses authenticated user id when present', function () {
    $user = User::factory()->create();
    $request = request();
    $request->setUserResolver(fn () => $user);

    $limit = RateLimiter::limiter('api')($request);

    expect($limit->maxAttempts)->toBe((int) config('cartxis-api.rate_limits.authenticated', 300))
        ->and($limit->key)->toBe($user->id);
});

test('unauthenticated protected api routes return 401 json', function () {
    $this->getJson('/api/v1/cart')->assertUnauthorized();
    $this->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('authenticated account and commerce endpoints do not 500', function () {
    $user = User::factory()->create();
    $product = makeApiTestProduct();

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/cart')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.items', []);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/cart/count')
        ->assertOk()
        ->assertJsonPath('data.count', 0);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/customer/wishlist')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.items', []);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/customer/orders')
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/customer/profile')
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.profile.id', $user->id);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/customer/addresses')
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/checkout/init')
        ->assertStatus(400)
        ->assertJsonPath('error_code', 'CART_EMPTY');

    $this->actingAs($user, 'sanctum')
        ->postJson('/api/v1/cart/add', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->actingAs($user, 'sanctum')
        ->getJson('/api/v1/checkout/init')
        ->assertOk()
        ->assertJsonPath('success', true);
});
