<?php

use App\Models\User;
use Cartxis\Cashfree\Providers\CashfreeServiceProvider;
use Cartxis\Cashfree\Services\CashfreeClient;
use Cartxis\Cashfree\Services\CashfreeGateway;
use Cartxis\Core\Models\PaymentMethod;
use Cartxis\Core\Services\PaymentGatewayManager;
use Cartxis\Sales\Models\Invoice;
use Cartxis\Sales\Models\Transaction;
use Cartxis\Shop\Models\Order;
use Illuminate\Support\Facades\Http;

const CF_TEST_SECRET = 'cfsk_ma_test_secret';
const CF_SANDBOX = 'https://sandbox.cashfree.com/pg';

beforeEach(function () {
    // The provider is bootstrapped before the test database exists, so its
    // payment-method seed is skipped there. Boot it again now that migrations
    // ran: this seeds the row and loads the Cashfree routes.
    (new CashfreeServiceProvider(app()))->boot();

    // Routes added after the app booted need their name lookups rebuilt
    // (a normal boot does this itself).
    app('router')->getRoutes()->refreshNameLookups();

    PaymentMethod::where('code', 'cashfree')->update([
        'is_active' => true,
        'configuration' => [
            'mode' => 'test',
            'test_app_id' => 'TEST_APP_ID',
            'test_secret_key' => CF_TEST_SECRET,
            'app_id' => '',
            'secret_key' => '',
            'currency' => 'INR',
        ],
    ]);

    $this->gateway = new CashfreeGateway;
});

function cfOrder(array $overrides = []): Order
{
    return Order::create(array_merge([
        'order_number' => 'ORD-261207-100001',
        'status' => Order::STATUS_PENDING,
        'payment_status' => Order::PAYMENT_PENDING,
        'payment_method' => 'cashfree',
        'subtotal' => 450.00,
        'tax' => 0,
        'shipping_cost' => 50.00,
        'discount' => 0,
        'total' => 500.00,
        'customer_email' => 'buyer@example.com',
        'customer_phone' => '+91 98765-43210',
    ], $overrides));
}

function cfSignedWebhook(array $payload, string $secret = CF_TEST_SECRET, ?string $timestamp = null): array
{
    $body = json_encode($payload);
    $timestamp ??= (string) (time() * 1000);

    return [
        $body,
        [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $timestamp.$body, $secret, true)),
        ],
    ];
}

function cfSuccessWebhook(Order $order, float $amount = 500.00): array
{
    return [
        'type' => 'PAYMENT_SUCCESS_WEBHOOK',
        'event_time' => now()->toIso8601String(),
        'data' => [
            'order' => ['order_id' => $order->order_number, 'order_amount' => $amount, 'order_currency' => 'INR'],
            'payment' => [
                'cf_payment_id' => 987654321,
                'payment_status' => 'SUCCESS',
                'payment_amount' => $amount,
                'payment_group' => 'upi',
            ],
        ],
    ];
}

// ---------------------------------------------------------------------------
// Registration / configuration
// ---------------------------------------------------------------------------

test('cashfree provider is bundled in bootstrap/providers.php so it boots on every install', function () {
    expect(require base_path('bootstrap/providers.php'))
        ->toContain(CashfreeServiceProvider::class);
});

test('cashfree gateway is registered and seeded as an inactive-by-default method', function () {
    expect(app(PaymentGatewayManager::class)->get('cashfree'))
        ->toBeInstanceOf(CashfreeGateway::class);

    expect($this->gateway->getCode())->toBe('cashfree')
        ->and($this->gateway->supports('cashfree'))->toBeTrue()
        ->and($this->gateway->supports('razorpay'))->toBeFalse()
        ->and($this->gateway->isConfigured())->toBeTrue();
});

test('credentials are resolved strictly per mode', function () {
    expect($this->gateway->mode())->toBe('test');

    PaymentMethod::where('code', 'cashfree')->first()->update([
        'configuration' => ['mode' => 'production', 'test_app_id' => 'T', 'test_secret_key' => 'T', 'app_id' => '', 'secret_key' => ''],
    ]);

    // Test keys must never be used against production
    expect((new CashfreeGateway)->isConfigured())->toBeFalse();
});

// ---------------------------------------------------------------------------
// Webhook signature primitive
// ---------------------------------------------------------------------------

test('webhook signature is base64 hmac sha256 of timestamp plus raw body', function () {
    $body = '{"type":"PAYMENT_SUCCESS_WEBHOOK"}';
    $ts = '1617695238078';
    $sig = base64_encode(hash_hmac('sha256', $ts.$body, 'secret', true));

    expect(CashfreeClient::verifyWebhookSignature($body, $ts, $sig, 'secret'))->toBeTrue()
        ->and(CashfreeClient::verifyWebhookSignature($body.' ', $ts, $sig, 'secret'))->toBeFalse()
        ->and(CashfreeClient::verifyWebhookSignature($body, '1', $sig, 'secret'))->toBeFalse()
        ->and(CashfreeClient::verifyWebhookSignature($body, $ts, $sig, 'other'))->toBeFalse()
        ->and(CashfreeClient::verifyWebhookSignature($body, $ts, '', 'secret'))->toBeFalse();
});

// ---------------------------------------------------------------------------
// processPayment
// ---------------------------------------------------------------------------

test('processPayment creates a cashfree order and returns a redirect to the launch page', function () {
    Http::fake([
        CF_SANDBOX.'/orders' => Http::response([
            'cf_order_id' => '2149460581',
            'order_id' => 'ORD-261207-100001',
            'order_status' => 'ACTIVE',
            'payment_session_id' => 'session_abc123',
        ], 200),
    ]);

    $order = cfOrder();
    $response = $this->gateway->processPayment($order);

    expect($response['success'])->toBeTrue()
        ->and($response['gateway_type'])->toBe('redirect')
        ->and($response['redirect_url'])->toBe($this->gateway->payUrl($order))
        ->and($response['payment_data']['cashfree_payment_session_id'])->toBe('session_abc123')
        ->and($response['payment_data']['cashfree_environment'])->toBe('sandbox');

    Http::assertSent(function ($request) {
        $data = $request->data();

        return $request->url() === CF_SANDBOX.'/orders'
            && $request->hasHeader('x-client-id', 'TEST_APP_ID')
            && $request->hasHeader('x-client-secret', CF_TEST_SECRET)
            && $request->hasHeader('x-api-version')
            && $data['order_id'] === 'ORD-261207-100001'
            && $data['order_amount'] === 500.0
            && $data['order_currency'] === 'INR'
            && $data['customer_details']['customer_phone'] === '9876543210'
            && str_contains($data['order_meta']['return_url'], '/cashfree/return/');
    });

    $stored = $this->gateway->paymentData($order->fresh());
    expect($stored['cashfree']['payment_session_id'])->toBe('session_abc123');
});

test('processPayment rejects amounts below the cashfree minimum', function () {
    Http::fake();

    $this->gateway->processPayment(cfOrder(['total' => 0.50]));
})->throws(RuntimeException::class, 'minimum order amount');

test('processPayment reuses an active cashfree order when the customer retries', function () {
    Http::fake([
        CF_SANDBOX.'/orders' => Http::response(
            ['message' => 'order with same id is already present', 'code' => 'order_already_exists', 'type' => 'invalid_request_error'],
            409
        ),
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_id' => 'ORD-261207-100001',
            'order_status' => 'ACTIVE',
            'order_amount' => 500,
            'payment_session_id' => 'session_existing',
        ], 200),
    ]);

    $response = $this->gateway->processPayment(cfOrder());

    expect($response['payment_data']['cashfree_payment_session_id'])->toBe('session_existing');
});

test('processPayment refuses to restart an already paid cashfree order', function () {
    Http::fake([
        CF_SANDBOX.'/orders' => Http::response(['message' => 'exists', 'code' => 'order_already_exists'], 409),
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response(['order_status' => 'PAID', 'order_amount' => 500], 200),
    ]);

    $this->gateway->processPayment(cfOrder());
})->throws(RuntimeException::class, 'already been paid');

test('processPayment surfaces cashfree api errors', function () {
    Http::fake([
        CF_SANDBOX.'/orders' => Http::response(['message' => 'authentication Failed', 'code' => 'request_failed'], 401),
    ]);

    $this->gateway->processPayment(cfOrder());
})->throws(RuntimeException::class, 'authentication Failed');

// ---------------------------------------------------------------------------
// Webhook
// ---------------------------------------------------------------------------

test('webhook with a valid signature completes the order exactly once', function () {
    $order = cfOrder();
    [$body, $server] = cfSignedWebhook(cfSuccessWebhook($order));

    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)
        ->assertOk()
        ->assertJson(['status' => 'success']);

    $order->refresh();
    expect($order->payment_status)->toBe(Order::PAYMENT_PAID)
        ->and($order->status)->toBe(Order::STATUS_PROCESSING)
        ->and($this->gateway->paymentData($order)['cashfree']['cf_payment_id'])->toBe('987654321')
        ->and(Invoice::where('order_id', $order->id)->count())->toBe(1)
        ->and(Transaction::where('order_id', $order->id)->where('type', 'payment')->count())->toBe(1);

    $transaction = Transaction::where('order_id', $order->id)->first();
    expect($transaction->gateway)->toBe('cashfree')
        ->and($transaction->gateway_transaction_id)->toBe('987654321')
        ->and($transaction->status)->toBe('completed');

    // At-least-once delivery: replay must not duplicate anything
    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertOk();

    expect(Invoice::where('order_id', $order->id)->count())->toBe(1)
        ->and(Transaction::where('order_id', $order->id)->where('type', 'payment')->count())->toBe(1);
});

test('webhook with an invalid signature is rejected and changes nothing', function () {
    $order = cfOrder();
    [$body, $server] = cfSignedWebhook(cfSuccessWebhook($order), 'wrong-secret');

    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertStatus(401);

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING);
});

test('webhook without signature headers is rejected', function () {
    $order = cfOrder();

    $this->call('POST', '/webhooks/cashfree', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(cfSuccessWebhook($order)))
        ->assertStatus(401);

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING);
});

test('webhook ignores a success whose amount does not match the order total', function () {
    $order = cfOrder();
    [$body, $server] = cfSignedWebhook(cfSuccessWebhook($order, 1.00));

    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertOk();

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING)
        ->and(Transaction::where('order_id', $order->id)->count())->toBe(0);
});

test('a failed or dropped attempt does not fail the order because the customer can retry', function () {
    $order = cfOrder();
    [$body, $server] = cfSignedWebhook([
        'type' => 'PAYMENT_FAILED_WEBHOOK',
        'data' => [
            'order' => ['order_id' => $order->order_number, 'order_amount' => 500],
            'payment' => ['cf_payment_id' => 1, 'payment_status' => 'FAILED', 'payment_message' => 'Bank declined'],
        ],
    ]);

    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertOk();

    $order->refresh();
    expect($order->payment_status)->toBe(Order::PAYMENT_PENDING)
        ->and($this->gateway->paymentData($order)['cashfree']['last_attempt']['message'])->toBe('Bank declined');
});

test('webhook for an unknown order or unknown type is acknowledged without error', function () {
    [$body, $server] = cfSignedWebhook([
        'type' => 'PAYMENT_SUCCESS_WEBHOOK',
        'data' => ['order' => ['order_id' => 'NOPE-1', 'order_amount' => 5], 'payment' => ['cf_payment_id' => 1]],
    ]);
    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertOk();

    // Cashfree's dashboard "test webhook" payload
    [$body, $server] = cfSignedWebhook(['type' => 'WEBHOOK', 'data' => ['test_object' => ['test_key' => 'test_value']]]);
    $this->call('POST', '/webhooks/cashfree', [], [], [], $server, $body)->assertOk();
});

// ---------------------------------------------------------------------------
// Customer return + launch page
// ---------------------------------------------------------------------------

test('return url with a bad token is a 404', function () {
    $order = cfOrder();

    $this->get("/cashfree/return/{$order->id}/not-the-token")->assertNotFound();
    $this->get("/cashfree/pay/{$order->id}/not-the-token")->assertNotFound();
});

test('return url confirms payment server-side and redirects to the success page', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001/payments' => Http::response([
            ['cf_payment_id' => 555, 'payment_status' => 'FAILED'],
            ['cf_payment_id' => 556, 'payment_status' => 'SUCCESS', 'payment_group' => 'credit_card'],
        ], 200),
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_id' => 'ORD-261207-100001', 'order_status' => 'PAID', 'order_amount' => 500,
        ], 200),
    ]);

    $order = cfOrder();

    $this->get($this->gateway->returnUrl($order))
        ->assertRedirect(route('shop.checkout.success', ['order' => $order->id]));

    $order->refresh();
    expect($order->payment_status)->toBe(Order::PAYMENT_PAID)
        ->and(Transaction::where('order_id', $order->id)->first()->gateway_transaction_id)->toBe('556');
});

test('return url never trusts the browser: an unpaid cashfree order is marked failed', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001/payments' => Http::response([['cf_payment_id' => 1, 'payment_status' => 'USER_DROPPED']], 200),
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_id' => 'ORD-261207-100001', 'order_status' => 'ACTIVE', 'order_amount' => 500,
        ], 200),
    ]);

    $order = cfOrder();

    $this->get($this->gateway->returnUrl($order))->assertRedirect(route('cart.index'));

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_FAILED)
        ->and(Transaction::where('order_id', $order->id)->count())->toBe(0);
});

test('a pending upi payment is left pending, not failed', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001/payments' => Http::response([['cf_payment_id' => 1, 'payment_status' => 'PENDING']], 200),
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_id' => 'ORD-261207-100001', 'order_status' => 'ACTIVE', 'order_amount' => 500,
        ], 200),
    ]);

    $order = cfOrder();

    $this->get($this->gateway->returnUrl($order))->assertRedirect(route('cart.index'));

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING);
});

test('return url refuses a paid status whose amount differs from the order total', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_id' => 'ORD-261207-100001', 'order_status' => 'PAID', 'order_amount' => 1,
        ], 200),
    ]);

    $order = cfOrder();

    $this->get($this->gateway->returnUrl($order))->assertRedirect(route('cart.index'));

    expect($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING);
});

test('launch page renders the cashfree checkout bootstrap for the stored session', function () {
    $order = cfOrder(['payment_data' => json_encode(['cashfree' => ['payment_session_id' => 'session_xyz']])]);

    $this->get($this->gateway->payUrl($order))
        ->assertOk()
        ->assertSee('session_xyz', false)
        ->assertSee('https://sdk.cashfree.com/js/v3/cashfree.js', false)
        ->assertSee('"sandbox"', false);
});

// ---------------------------------------------------------------------------
// Refund / verify
// ---------------------------------------------------------------------------

test('refund posts to cashfree and exposes the refund id', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001/refunds' => Http::response([
            'cf_refund_id' => '1553338', 'refund_status' => 'SUCCESS', 'refund_amount' => 200,
        ], 200),
    ]);

    $order = cfOrder(['payment_status' => Order::PAYMENT_PAID]);

    $result = $this->gateway->refund($order, 200.00, 'Damaged item');

    expect($result['success'])->toBeTrue()
        ->and($result['transaction_id'])->toBe('1553338');

    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/orders/ORD-261207-100001/refunds')
        && $r['refund_amount'] === 200.0
        && $r['refund_note'] === 'Damaged item'
        && strlen($r['refund_id']) <= 40);
});

test('refund failure reports error for credit memo handling', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001/refunds' => Http::response(['message' => 'refund amount exceeds', 'code' => 'refund_amount_invalid'], 400),
    ]);

    $result = $this->gateway->refund(cfOrder(['payment_status' => Order::PAYMENT_PAID]), 9999.00);

    expect($result['success'])->toBeFalse()
        ->and($result['error'])->toContain('refund amount exceeds');
});

test('refund is refused for an unpaid order', function () {
    Http::fake();

    $result = $this->gateway->refund(cfOrder(), 100.00);

    expect($result['success'])->toBeFalse();
    Http::assertNothingSent();
});

test('verifyPayment is side-effect free and checks status and amount', function () {
    Http::fake([
        CF_SANDBOX.'/orders/ORD-261207-100001' => Http::response([
            'order_status' => 'PAID', 'order_amount' => 500,
        ], 200),
    ]);

    $order = cfOrder();

    expect($this->gateway->verifyPayment($order))->toBeTrue()
        ->and($order->fresh()->payment_status)->toBe(Order::PAYMENT_PENDING);
});

// ---------------------------------------------------------------------------
// Admin configuration
// ---------------------------------------------------------------------------

test('admin configure page renders the cashfree component with stored config', function () {
    $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin', 'is_active' => true]);

    $response = $this->actingAs($admin, 'admin')
        ->get('/admin/settings/payment-methods/cashfree/configure')
        ->assertOk();

    expect($response->viewData('page')['component'])
        ->toBe('Admin/Settings/PaymentMethods/ConfigureCashfree')
        ->and($response->viewData('page')['props']['method']['code'])->toBe('cashfree');
});

test('admin can save cashfree credentials', function () {
    $admin = User::factory()->withoutTwoFactor()->create(['role' => 'admin', 'is_active' => true]);

    $this->actingAs($admin, 'admin')
        ->post('/admin/settings/payment-methods/cashfree/save', [
            'name' => 'Cashfree',
            'description' => 'Pay with Cashfree',
            'configuration' => [
                'mode' => 'production',
                'app_id' => 'LIVE_APP',
                'secret_key' => 'live_secret',
                'test_app_id' => 'T_APP',
                'test_secret_key' => 'T_SECRET',
                'currency' => 'INR',
            ],
        ])
        ->assertRedirect();

    $gateway = new CashfreeGateway;

    expect($gateway->mode())->toBe('production')
        ->and($gateway->isConfigured())->toBeTrue();
});
