<?php

use App\Models\User;
use Cartxis\Core\Models\TaxClass;
use Cartxis\Product\Models\Brand;
use Cartxis\Product\Models\Category;
use Cartxis\Product\Models\Product;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

function makeImportAdmin(): User
{
    return User::factory()->withoutTwoFactor()->create([
        'role' => 'admin',
        'is_active' => true,
    ]);
}

function makeCsvUpload(string $contents, string $filename = 'products.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($filename, $contents);
}

function csvWithHeaders(array $headers, array $rows): string
{
    $lines = [implode(',', $headers)];

    foreach ($rows as $row) {
        $escaped = array_map(static function ($value) {
            $value = (string) $value;
            if (str_contains($value, ',') || str_contains($value, '"') || str_contains($value, "\n")) {
                return '"'.str_replace('"', '""', $value).'"';
            }

            return $value;
        }, $row);
        $lines[] = implode(',', $escaped);
    }

    return implode("\n", $lines)."\n";
}

function makeImportProduct(array $overrides = []): Product
{
    return Product::create(array_merge([
        'name' => 'Existing Product '.Str::random(5),
        'sku' => 'EXIST-'.strtoupper(Str::random(6)),
        'slug' => 'existing-'.Str::lower(Str::random(6)),
        'price' => 10,
        'short_description' => 'Keep me',
        'description' => 'Original description',
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 5,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
        'featured' => false,
        'new' => false,
    ], $overrides));
}

test('guest cannot access product csv import page', function () {
    $this->get(route('admin.catalog.products.import'))
        ->assertRedirect();

    $this->assertGuest('admin');
});

test('guest cannot download product csv import template', function () {
    $this->get(route('admin.catalog.products.import.template'))
        ->assertRedirect();

    $this->assertGuest('admin');
});

test('guest cannot preview or import product csv', function () {
    $file = makeCsvUpload(csvWithHeaders(['name', 'price', 'sku'], [
        ['Alpha', '9.99', 'SKU-GUEST'],
    ]));

    $this->post(route('admin.catalog.products.import.preview'), ['file' => $file])
        ->assertRedirect();

    $this->post(route('admin.catalog.products.import.store'), ['file' => $file])
        ->assertRedirect();

    $this->assertGuest('admin');
    $this->assertDatabaseMissing('products', ['sku' => 'SKU-GUEST']);
});

test('admin can download the product csv import template', function () {
    $admin = makeImportAdmin();

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.catalog.products.import.template'));

    $response->assertOk();
    $response->assertHeader('content-disposition');
    expect($response->headers->get('content-disposition'))->toContain('product-import-template.csv');

    $content = $response->streamedContent();
    expect($content)->toContain('name,price,sku')
        ->and($content)->toContain('image_urls');
});

test('admin can create multiple products from one csv', function () {
    $admin = makeImportAdmin();

    $csv = csvWithHeaders(['name', 'price', 'sku', 'quantity'], [
        ['CSV Product One', '11.50', 'CSV-MULTI-1', '3'],
        ['CSV Product Two', '22.00', 'CSV-MULTI-2', '7'],
    ]);

    $response = $this->actingAs($admin, 'admin')
        ->postJson(route('admin.catalog.products.import.store'), [
            'file' => makeCsvUpload($csv),
        ]);

    $response->assertOk()
        ->assertJsonPath('created', 2)
        ->assertJsonPath('updated', 0)
        ->assertJsonPath('failed', 0);

    $this->assertDatabaseHas('products', [
        'sku' => 'CSV-MULTI-1',
        'name' => 'CSV Product One',
        'quantity' => 3,
    ]);
    $this->assertDatabaseHas('products', [
        'sku' => 'CSV-MULTI-2',
        'name' => 'CSV Product Two',
        'quantity' => 7,
    ]);
});

test('import updates existing sku without wiping omitted fields', function () {
    $admin = makeImportAdmin();
    $product = makeImportProduct([
        'sku' => 'CSV-UPDATE-1',
        'name' => 'Before Update',
        'price' => 15,
        'short_description' => 'Keep short description',
        'quantity' => 12,
        'featured' => true,
    ]);

    $csv = csvWithHeaders(['sku', 'name', 'price'], [
        ['CSV-UPDATE-1', 'After Update', '19.99'],
    ]);

    $response = $this->actingAs($admin, 'admin')
        ->postJson(route('admin.catalog.products.import.store'), [
            'file' => makeCsvUpload($csv),
        ]);

    $response->assertOk()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('failed', 0);

    $product->refresh();

    expect($product->name)->toBe('After Update')
        ->and((float) $product->price)->toBe(19.99)
        ->and($product->short_description)->toBe('Keep short description')
        ->and($product->quantity)->toBe(12)
        ->and($product->featured)->toBeTrue();
});

test('import restores soft-deleted product matched by sku', function () {
    $admin = makeImportAdmin();
    $product = makeImportProduct([
        'sku' => 'CSV-RESTORE-1',
        'name' => 'Deleted Product',
        'price' => 8,
    ]);
    $product->delete();

    expect($product->trashed())->toBeTrue();

    $csv = csvWithHeaders(['sku', 'name', 'price'], [
        ['CSV-RESTORE-1', 'Restored Product', '12.50'],
    ]);

    $response = $this->actingAs($admin, 'admin')
        ->postJson(route('admin.catalog.products.import.store'), [
            'file' => makeCsvUpload($csv),
        ]);

    $response->assertOk()
        ->assertJsonPath('updated', 1)
        ->assertJsonPath('failed', 0);

    $restored = Product::query()->where('sku', 'CSV-RESTORE-1')->first();

    expect($restored)->not->toBeNull()
        ->and($restored->trashed())->toBeFalse()
        ->and($restored->name)->toBe('Restored Product')
        ->and((float) $restored->price)->toBe(12.5);
});

test('invalid price duplicate sku and unknown tax class fail rows without aborting others', function () {
    $admin = makeImportAdmin();

    TaxClass::create([
        'code' => 'standard_csv',
        'name' => 'Standard Rate',
        'description' => 'Test',
        'is_default' => true,
    ]);

    $csv = csvWithHeaders(['name', 'price', 'sku', 'tax_class'], [
        ['Good Product', '10.00', 'CSV-OK-1', ''],
        ['Bad Price', 'not-a-price', 'CSV-BAD-PRICE', ''],
        ['First Wins', '5.00', 'CSV-DUP', ''],
        ['Duplicate Loses', '6.00', 'CSV-DUP', ''],
        ['Unknown Tax', '7.00', 'CSV-BAD-TAX', 'Does Not Exist'],
        ['Another Good', '8.00', 'CSV-OK-2', 'Standard Rate'],
    ]);

    $response = $this->actingAs($admin, 'admin')
        ->postJson(route('admin.catalog.products.import.store'), [
            'file' => makeCsvUpload($csv),
        ]);

    $response->assertOk()
        ->assertJsonPath('created', 3)
        ->assertJsonPath('failed', 3);

    $errors = collect($response->json('errors'));

    expect($errors->contains(fn ($error) => str_contains($error['message'], 'Price must be a non-negative number')))->toBeTrue()
        ->and($errors->contains(fn ($error) => str_contains($error['message'], 'Duplicate SKU in file')))->toBeTrue()
        ->and($errors->contains(fn ($error) => str_contains($error['message'], 'Unknown tax class')))->toBeTrue();

    $this->assertDatabaseHas('products', ['sku' => 'CSV-OK-1', 'name' => 'Good Product']);
    $this->assertDatabaseHas('products', ['sku' => 'CSV-OK-2', 'name' => 'Another Good']);
    $this->assertDatabaseHas('products', ['sku' => 'CSV-DUP', 'name' => 'First Wins']);
    $this->assertDatabaseMissing('products', ['sku' => 'CSV-BAD-PRICE']);
    $this->assertDatabaseMissing('products', ['sku' => 'CSV-BAD-TAX']);
});

test('import resolves or creates brands and categories', function () {
    $admin = makeImportAdmin();

    $existingBrand = Brand::create([
        'name' => 'Existing Brand',
        'slug' => 'existing-brand',
        'status' => true,
    ]);

    $existingCategory = Category::create([
        'name' => 'Existing Category',
        'slug' => 'existing-category',
        'status' => 'enabled',
        'show_in_menu' => true,
    ]);

    $csv = csvWithHeaders(['name', 'price', 'sku', 'brand', 'categories'], [
        ['Branded Widget', '14.00', 'CSV-BRAND-1', 'Existing Brand', 'Existing Category,New Category'],
        ['New Brand Item', '16.00', 'CSV-BRAND-2', 'Fresh Brand Co', 'fresh-category'],
    ]);

    $response = $this->actingAs($admin, 'admin')
        ->postJson(route('admin.catalog.products.import.store'), [
            'file' => makeCsvUpload($csv),
        ]);

    $response->assertOk()
        ->assertJsonPath('created', 2)
        ->assertJsonPath('failed', 0);

    $productOne = Product::query()->where('sku', 'CSV-BRAND-1')->first();
    $productTwo = Product::query()->where('sku', 'CSV-BRAND-2')->first();

    expect($productOne->brand_id)->toBe($existingBrand->id)
        ->and($productOne->categories()->pluck('categories.id')->all())
        ->toContain($existingCategory->id);

    $newCategory = Category::query()->where('slug', 'new-category')->orWhere('name', 'New Category')->first();
    $freshBrand = Brand::query()->where('name', 'Fresh Brand Co')->first();
    $freshCategory = Category::query()->where('slug', 'fresh-category')->orWhere('name', 'fresh-category')->first();

    expect($newCategory)->not->toBeNull()
        ->and($freshBrand)->not->toBeNull()
        ->and($freshCategory)->not->toBeNull()
        ->and($productTwo->brand_id)->toBe($freshBrand->id)
        ->and($productOne->categories()->pluck('categories.id')->all())->toContain($newCategory->id)
        ->and($productTwo->categories()->pluck('categories.id')->all())->toContain($freshCategory->id);
});

test('admin can open the product csv import page', function () {
    $admin = makeImportAdmin();

    $this->withoutVite();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.catalog.products.import'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Admin/Products/Import')
            ->has('columns')
            ->has('maxFileBytes')
            ->has('maxDataRows'));
});
