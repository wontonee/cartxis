<?php

use Cartxis\Core\Services\SettingService;
use Cartxis\Product\Models\Product;
use Cartxis\Sales\Models\DocumentTemplate;
use Cartxis\Sales\Models\Invoice;
use Cartxis\Sales\Services\InvoicePdfService;
use Cartxis\Shop\Models\Order;
use Cartxis\Shop\Models\OrderItem;
use Illuminate\Support\Str;

function makeInvoiceForPdf(array $orderOverrides = [], array $itemOverrides = []): Invoice
{
    $product = Product::create([
        'name' => 'PDF Product '.Str::random(4),
        'sku' => 'PDF-'.strtoupper(Str::random(5)),
        'slug' => 'pdf-product-'.Str::lower(Str::random(6)),
        'price' => 100,
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 20,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
    ]);

    $order = Order::create(array_merge([
        'order_number' => 'ORD-'.strtoupper(Str::random(6)),
        'status' => 'pending',
        'payment_status' => 'pending',
        'subtotal' => 100,
        'tax' => 18,
        'shipping_cost' => 10,
        'discount' => 0,
        'total' => 128,
        'customer_email' => 'buyer@example.com',
        'customer_phone' => '9999999999',
    ], $orderOverrides));

    OrderItem::create(array_merge([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_sku' => $product->sku,
        'product_name' => $product->name,
        'product_type' => 'simple',
        'requires_shipping' => true,
        'quantity' => 1,
        'price' => 100,
        'total' => 100,
        'tax_amount' => 18,
        'discount_amount' => 0,
    ], $itemOverrides));

    return Invoice::create([
        'order_id' => $order->id,
        'invoice_number' => 'INV-'.strtoupper(Str::random(6)),
        'status' => 'pending',
        'issue_date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'subtotal' => 100,
        'tax' => 18,
        'total' => 128,
        'notes' => null,
    ]);
}

test('invoice pdf uses store name and tax label instead of Cartxis', function () {
    $settings = app(SettingService::class);
    $settings->set('site_name', 'Acme Gadgets', 'string', 'general');
    $settings->set('store_name', 'Acme Gadgets Pvt Ltd', 'string', 'store');
    $settings->set('tax_label', 'GST', 'string', 'store');
    $settings->set('vat_number', '22AAAAA0000A1Z5', 'string', 'store');

    // Prefer blade default for this assertion (deactivate custom HTML if present)
    DocumentTemplate::query()->where('code', 'invoice_pdf')->update(['body_html' => null, 'is_active' => false]);

    $invoice = makeInvoiceForPdf();
    $html = app(InvoicePdfService::class)->generateHtml($invoice);

    expect($html)->not->toContain('>Cartxis<')
        ->and($html)->toContain('Acme Gadgets Pvt Ltd')
        ->and($html)->toContain('GST')
        ->and($html)->toContain('22AAAAA0000A1Z5')
        ->and($html)->toContain('18');
});

test('invoice pdf custom document template overrides default body', function () {
    DocumentTemplate::query()->updateOrCreate(
        ['code' => 'invoice_pdf'],
        [
            'name' => 'Invoice PDF',
            'body_html' => '<div>CUSTOM_INVOICE_MARKER {store_name} {tax_label}</div>',
            'is_active' => true,
            'is_system' => true,
        ]
    );

    $settings = app(SettingService::class);
    $settings->set('store_name', 'Custom Store Co', 'string', 'store');
    $settings->set('tax_label', 'VAT', 'string', 'store');

    $invoice = makeInvoiceForPdf();
    $html = app(InvoicePdfService::class)->generateHtml($invoice);

    expect($html)->toContain('CUSTOM_INVOICE_MARKER')
        ->and($html)->toContain('Custom Store Co')
        ->and($html)->toContain('VAT');
});

test('checkout persists non-zero line tax when product has tax class', function () {
    $taxClass = \Cartxis\Core\Models\TaxClass::query()->first()
        ?? \Cartxis\Core\Models\TaxClass::create([
            'code' => 'standard_'.Str::lower(Str::random(4)),
            'name' => 'Standard Rate',
            'description' => 'Test',
            'is_default' => false,
        ]);

    $taxRate = \Cartxis\Core\Models\TaxRate::query()->first()
        ?? \Cartxis\Core\Models\TaxRate::create([
            'code' => 'gst_'.Str::lower(Str::random(4)),
            'name' => 'GST 18%',
            'percentage' => 18,
            'priority' => 1,
            'is_compound' => false,
            'is_active' => true,
        ]);

    $taxZone = \Cartxis\Core\Models\TaxZone::query()->first()
        ?? \Cartxis\Core\Models\TaxZone::create([
            'code' => 'zone_'.Str::lower(Str::random(4)),
            'name' => 'Test Zone',
            'is_active' => true,
        ]);

    if (! \Cartxis\Core\Models\TaxRule::query()
        ->where('tax_class_id', $taxClass->id)
        ->where('tax_rate_id', $taxRate->id)
        ->exists()) {
        \Cartxis\Core\Models\TaxRule::create([
            'name' => 'Standard GST Rule',
            'tax_class_id' => $taxClass->id,
            'tax_zone_id' => $taxZone->id,
            'tax_rate_id' => $taxRate->id,
            'priority' => 1,
            'calculate_shipping' => false,
            'is_active' => true,
        ]);
    }

    $product = Product::create([
        'name' => 'Taxed Item '.Str::random(4),
        'sku' => 'TAX-'.strtoupper(Str::random(5)),
        'slug' => 'taxed-'.Str::lower(Str::random(6)),
        'price' => 100,
        'status' => 'enabled',
        'visibility' => 'both',
        'quantity' => 50,
        'stock_status' => 'in_stock',
        'manage_stock' => true,
        'type' => Product::TYPE_SIMPLE,
        'tax_class_id' => $taxClass->id,
    ]);

    $lineTax = app(\Cartxis\Cart\Services\CartTaxCalculator::class)->calculateForItem([
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 100,
    ], []);

    expect($lineTax)->toBeGreaterThan(0.0);

    session(['cart' => [[
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 100,
        'type' => 'simple',
        'requires_shipping' => true,
    ]]]);

    $result = app(\Cartxis\Shop\Services\CheckoutService::class)->createOrder([
        'customer_email' => 'taxbuyer@example.com',
        'customer_phone' => '1111111111',
        'payment_method' => 'cod',
        'subtotal' => 200,
        'tax' => $lineTax,
        'shipping_cost' => 0,
        'discount' => 0,
        'total' => 200 + $lineTax,
        'shipping_address' => [
            'first_name' => 'Tax',
            'last_name' => 'Buyer',
            'address_line1' => '1 Tax St',
            'city' => 'City',
            'state' => 'State',
            'postal_code' => '100001',
            'country' => 'India',
            'phone' => '1111111111',
        ],
        'same_as_shipping' => true,
    ]);

    expect($result['success'] ?? false)->toBeTrue();

    $order = $result['data']['order'] ?? null;
    expect($order)->not->toBeNull();
    $item = $order->items()->first();
    expect((float) $item->tax_amount)->toBeGreaterThan(0.0);
});
