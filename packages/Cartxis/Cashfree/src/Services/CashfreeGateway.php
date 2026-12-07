<?php

namespace Cartxis\Cashfree\Services;

use Cartxis\Cashfree\Exceptions\CashfreeException;
use Cartxis\Core\Contracts\PaymentGatewayInterface;
use Cartxis\Core\Models\EmailTemplate;
use Cartxis\Core\Models\PaymentMethod;
use Cartxis\Sales\Services\InvoiceService;
use Cartxis\Sales\Services\TransactionService;
use Cartxis\Shop\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cashfree Payments gateway.
 *
 * Flow (web): processPayment() creates a Cashfree order, stores the
 * `payment_session_id` on the Cartxis order and returns a `redirect` response
 * to the package-hosted launch page, which opens Cashfree Checkout (cashfree.js v3).
 * Cashfree sends the customer back to the signed return URL and, independently,
 * calls the webhook. Both paths funnel through completeOrder(), which is idempotent.
 */
class CashfreeGateway implements PaymentGatewayInterface
{
    public const CODE = 'cashfree';

    public const STATUS_PAID = 'paid';

    public const STATUS_PENDING = 'pending';

    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_MISMATCH = 'mismatch';

    // ------------------------------------------------------------------
    // Configuration
    // ------------------------------------------------------------------

    protected function paymentMethod(): ?PaymentMethod
    {
        return PaymentMethod::where('code', self::CODE)->first();
    }

    protected function getConfig(string $key, mixed $default = null): mixed
    {
        $method = $this->paymentMethod();

        return $method ? $method->getConfigValue($key, $default) : $default;
    }

    /**
     * Active environment: `test` (Cashfree sandbox) or `production`.
     */
    public function mode(): string
    {
        $mode = strtolower((string) $this->getConfig('mode', 'test'));

        return in_array($mode, ['production', 'live'], true) ? 'production' : 'test';
    }

    /**
     * @return array{0: string, 1: string} [appId, secretKey] for the active mode.
     */
    protected function credentials(): array
    {
        if ($this->mode() === 'production') {
            return [
                trim((string) $this->getConfig('app_id', '')),
                trim((string) $this->getConfig('secret_key', '')),
            ];
        }

        return [
            trim((string) $this->getConfig('test_app_id', '')),
            trim((string) $this->getConfig('test_secret_key', '')),
        ];
    }

    public function currency(): string
    {
        return strtoupper((string) ($this->getConfig('currency') ?: 'INR'));
    }

    /**
     * Value for Cashfree.js `mode` / Flutter SDK environment.
     */
    public function sdkMode(): string
    {
        return $this->mode() === 'production' ? 'production' : 'sandbox';
    }

    public function client(): CashfreeClient
    {
        [$appId, $secret] = $this->credentials();

        if ($appId === '' || $secret === '') {
            throw new \RuntimeException('Cashfree API credentials are not configured');
        }

        return new CashfreeClient($appId, $secret, $this->mode());
    }

    // ------------------------------------------------------------------
    // PaymentGatewayInterface
    // ------------------------------------------------------------------

    public function getCode(): string
    {
        return self::CODE;
    }

    public function getName(): string
    {
        return 'Cashfree';
    }

    public function supports(string $paymentMethod): bool
    {
        return $paymentMethod === self::CODE;
    }

    public function isConfigured(): bool
    {
        [$appId, $secret] = $this->credentials();

        return $appId !== '' && $secret !== '';
    }

    /**
     * Create (or reuse) a Cashfree order and send the customer to the launch page.
     *
     * Throws on failure so the checkout surfaces a real error message.
     */
    public function processPayment(Order $order, array $data = [])
    {
        $client = $this->client();
        $cfOrderId = $this->cashfreeOrderId($order);
        $amount = round((float) $order->total, 2);

        if ($amount < 1) {
            throw new \RuntimeException('Cashfree requires a minimum order amount of 1.00');
        }

        try {
            $cfOrder = $client->createOrder($this->buildOrderPayload($order, $cfOrderId, $amount));
        } catch (CashfreeException $e) {
            if ($e->getErrorCode() !== 'order_already_exists') {
                Log::error('CashfreeGateway: order creation failed', [
                    'order_id' => $order->id,
                    'status' => $e->getStatusCode(),
                    'code' => $e->getErrorCode(),
                    'error' => $e->getMessage(),
                ]);

                throw new \RuntimeException('Failed to create Cashfree payment: '.$e->getMessage(), 0, $e);
            }

            // Customer retrying the same Cartxis order: reuse the live Cashfree order.
            $cfOrder = $this->reuseExistingOrder($client, $order, $cfOrderId, $amount);
        }

        $sessionId = (string) ($cfOrder['payment_session_id'] ?? '');

        if ($sessionId === '') {
            throw new \RuntimeException('Cashfree did not return a payment session');
        }

        $this->storePaymentData($order, [
            'order_id' => $cfOrderId,
            'cf_order_id' => $cfOrder['cf_order_id'] ?? null,
            'payment_session_id' => $sessionId,
            'mode' => $this->mode(),
            'created_at' => now()->toISOString(),
        ]);

        $payUrl = $this->payUrl($order);

        return [
            'success' => true,
            'gateway_type' => 'redirect',
            'gateway_code' => self::CODE,
            'redirect_url' => $payUrl,
            'payment_data' => [
                'gateway_code' => self::CODE,
                'redirect_url' => $payUrl,
                'cashfree_order_id' => $cfOrderId,
                'cashfree_payment_session_id' => $sessionId,
                'cashfree_environment' => $this->sdkMode(),
                'sdk_url' => (string) config('cashfree.sdk_url'),
                'amount' => $amount,
                'currency' => $this->currency(),
                'callback_url' => $this->returnUrl($order),
            ],
        ];
    }

    /**
     * Interface hook: verify a customer return. Expects `order_id` (Cartxis id).
     */
    public function handleCallback(array $data): array
    {
        $order = isset($data['order_id']) ? Order::find($data['order_id']) : null;

        if (! $order) {
            return ['success' => false, 'order_id' => null, 'message' => 'Order not found'];
        }

        try {
            $result = $this->confirmPayment($order);
        } catch (\Throwable $e) {
            return ['success' => false, 'order_id' => $order->id, 'message' => $e->getMessage()];
        }

        return [
            'success' => $result['status'] === self::STATUS_PAID,
            'order_id' => $order->id,
            'message' => $result['message'],
            'payment_id' => $result['payment_id'] ?? null,
        ];
    }

    /**
     * Side-effect-free check: has Cashfree received full payment for this order?
     */
    public function verifyPayment(Order $order, array $data = []): bool
    {
        try {
            $cfOrder = $this->client()->getOrder($this->cashfreeOrderId($order));
        } catch (\Throwable $e) {
            Log::error('CashfreeGateway: payment verification failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return strtoupper((string) ($cfOrder['order_status'] ?? '')) === 'PAID'
            && $this->amountMatches($order, $cfOrder);
    }

    /**
     * Refund via Cashfree. `$amount = null` refunds the remaining balance.
     */
    public function refund(Order $order, ?float $amount = null, ?string $reason = null): array
    {
        try {
            if ($order->payment_status !== Order::PAYMENT_PAID && $order->payment_status !== Order::PAYMENT_REFUNDED) {
                throw new \RuntimeException('Order has not been paid via Cashfree');
            }

            $refundAmount = round($amount ?? ((float) $order->total - (float) ($order->total_refunded ?? 0)), 2);

            if ($refundAmount <= 0) {
                throw new \RuntimeException('Refund amount must be greater than zero');
            }

            $refundId = substr('RF'.$order->id.'T'.now()->format('ymdHis').Str::lower(Str::random(4)), 0, 40);
            $note = Str::limit(trim((string) $reason) !== '' ? trim((string) $reason) : 'Customer refund request', 100, '');

            $refund = $this->client()->createRefund($this->cashfreeOrderId($order), [
                'refund_amount' => $refundAmount,
                'refund_id' => $refundId,
                'refund_note' => strlen($note) >= 3 ? $note : 'Refund',
                'refund_speed' => 'STANDARD',
            ]);

            $status = strtoupper((string) ($refund['refund_status'] ?? ''));

            if ($status === 'CANCELLED') {
                throw new \RuntimeException('Cashfree cancelled the refund');
            }

            Log::info('CashfreeGateway: refund created', [
                'order_id' => $order->id,
                'refund_id' => $refundId,
                'cf_refund_id' => $refund['cf_refund_id'] ?? null,
                'status' => $status,
                'amount' => $refundAmount,
            ]);

            return [
                'success' => true,
                'transaction_id' => (string) ($refund['cf_refund_id'] ?? $refundId),
                'refund_id' => $refundId,
                'status' => $status,
                'message' => $status === 'SUCCESS'
                    ? 'Refund processed successfully'
                    : 'Refund initiated (status: '.($status ?: 'PENDING').')',
            ];
        } catch (\Throwable $e) {
            Log::error('CashfreeGateway: refund failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'transaction_id' => '',
                'message' => 'Refund failed: '.$e->getMessage(),
                'error' => 'Refund failed: '.$e->getMessage(),
            ];
        }
    }

    public function getConfigFields(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => 'Environment',
                'type' => 'select',
                'required' => true,
                'default' => 'test',
                'options' => [
                    'test' => 'Test (Cashfree Sandbox)',
                    'production' => 'Production',
                ],
                'description' => 'Use Test while integrating; switch to Production for real payments',
            ],
            [
                'name' => 'test_app_id',
                'label' => 'Test App ID',
                'type' => 'text',
                'required' => true,
                'description' => 'Sandbox App ID from Cashfree Dashboard > Developers > API Keys (Test)',
            ],
            [
                'name' => 'test_secret_key',
                'label' => 'Test Secret Key',
                'type' => 'password',
                'required' => true,
                'description' => 'Sandbox Secret Key (also used to verify sandbox webhooks)',
            ],
            [
                'name' => 'app_id',
                'label' => 'Live App ID',
                'type' => 'text',
                'required' => true,
                'description' => 'Production App ID from Cashfree Dashboard > Developers > API Keys',
            ],
            [
                'name' => 'secret_key',
                'label' => 'Live Secret Key',
                'type' => 'password',
                'required' => true,
                'description' => 'Production Secret Key (also used to verify live webhooks)',
            ],
            [
                'name' => 'currency',
                'label' => 'Currency',
                'type' => 'select',
                'required' => true,
                'default' => 'INR',
                'options' => [
                    'INR' => 'Indian Rupee (INR)',
                ],
                'description' => 'Cashfree primarily settles in INR',
            ],
        ];
    }

    // ------------------------------------------------------------------
    // Payment confirmation (shared by customer return, webhook and mobile API)
    // ------------------------------------------------------------------

    /**
     * Ask Cashfree for the truth and, if paid, finalize the order (idempotent).
     *
     * @return array{status: string, message: string, payment_id?: string|null, completed?: bool}
     *
     * @throws CashfreeException|\RuntimeException when Cashfree cannot be queried
     */
    public function confirmPayment(Order $order, bool $sendEmail = true): array
    {
        if ($order->payment_status === Order::PAYMENT_PAID) {
            return [
                'status' => self::STATUS_PAID,
                'message' => 'Payment already confirmed',
                'payment_id' => $this->paymentData($order)['cashfree']['cf_payment_id'] ?? null,
                'completed' => false,
            ];
        }

        $client = $this->client();
        $cfOrderId = $this->cashfreeOrderId($order);
        $cfOrder = $client->getOrder($cfOrderId);
        $cfStatus = strtoupper((string) ($cfOrder['order_status'] ?? ''));

        if ($cfStatus === 'PAID') {
            if (! $this->amountMatches($order, $cfOrder)) {
                Log::error('CashfreeGateway: paid amount does not match order total', [
                    'order_id' => $order->id,
                    'cashfree_amount' => $cfOrder['order_amount'] ?? null,
                    'order_total' => $order->total,
                ]);

                return ['status' => self::STATUS_MISMATCH, 'message' => 'Paid amount does not match the order total'];
            }

            $success = collect($client->getOrderPayments($cfOrderId))
                ->first(fn ($p) => strtoupper((string) ($p['payment_status'] ?? '')) === 'SUCCESS');

            $paymentId = (string) ($success['cf_payment_id'] ?? '');
            $completed = $this->completeOrder($order, $paymentId, [
                'payment_group' => $success['payment_group'] ?? null,
                'payment_time' => $success['payment_completion_time'] ?? ($success['payment_time'] ?? null),
            ], $sendEmail);

            return [
                'status' => self::STATUS_PAID,
                'message' => 'Payment confirmed',
                'payment_id' => $paymentId ?: null,
                'completed' => $completed,
            ];
        }

        if ($cfStatus === 'ACTIVE') {
            $pending = collect($client->getOrderPayments($cfOrderId))
                ->contains(fn ($p) => strtoupper((string) ($p['payment_status'] ?? '')) === 'PENDING');

            return $pending
                ? ['status' => self::STATUS_PENDING, 'message' => 'Payment is still being processed']
                : ['status' => self::STATUS_UNPAID, 'message' => 'Payment was not completed'];
        }

        return ['status' => self::STATUS_EXPIRED, 'message' => 'Payment session has ended without payment'];
    }

    /**
     * Mark an order paid, create invoice + transaction, send confirmation.
     *
     * Safe to call repeatedly / concurrently; only the first call does work.
     *
     * @return bool True when this call completed the order.
     */
    public function completeOrder(Order $order, ?string $cfPaymentId, array $meta = [], bool $sendEmail = true): bool
    {
        $completed = DB::transaction(function () use ($order, $cfPaymentId, $meta) {
            $locked = Order::whereKey($order->id)->lockForUpdate()->first();

            if (! $locked || $locked->payment_status === Order::PAYMENT_PAID) {
                return false;
            }

            if ($locked->status === Order::STATUS_CANCELLED) {
                Log::warning('CashfreeGateway: payment received for a cancelled order - refund may be required', [
                    'order_id' => $locked->id,
                    'cf_payment_id' => $cfPaymentId,
                ]);
            }

            $data = $this->paymentData($locked);
            $data['gateway'] = self::CODE;
            $data['cashfree'] = array_merge($data['cashfree'] ?? [], array_filter([
                'cf_payment_id' => $cfPaymentId,
                'paid_at' => now()->toISOString(),
            ] + $meta, fn ($v) => $v !== null));

            $locked->update([
                'payment_status' => Order::PAYMENT_PAID,
                'status' => $locked->status === Order::STATUS_CANCELLED ? $locked->status : Order::STATUS_PROCESSING,
                'payment_data' => json_encode($data),
            ]);

            $invoice = app(InvoiceService::class)->createFromOrderIfMissing($locked);
            app(TransactionService::class)->createPaymentIfMissing($locked, [
                'payment_method' => self::CODE,
                'gateway' => self::CODE,
                'gateway_transaction_id' => $cfPaymentId ?: null,
                'amount' => $locked->total,
                'status' => 'completed',
                'response_data' => $data['cashfree'],
                'notes' => 'Payment completed via Cashfree',
                'invoice_id' => $invoice?->id,
            ]);

            return true;
        });

        $order->refresh();

        if ($completed && $sendEmail) {
            $this->sendConfirmationEmail($order);
        }

        return $completed;
    }

    // ------------------------------------------------------------------
    // Webhooks
    // ------------------------------------------------------------------

    /**
     * Verify and process a Cashfree webhook.
     *
     * @return bool False when the signature is missing/invalid (caller should reject).
     */
    public function handleWebhook(string $rawBody, ?string $signature, ?string $timestamp): bool
    {
        [, $secret] = $this->credentials();

        if ($secret === '' || ! CashfreeClient::verifyWebhookSignature($rawBody, (string) $timestamp, (string) $signature, $secret)) {
            Log::warning('CashfreeGateway: webhook signature rejected');

            return false;
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return true; // Authentic but unusable; nothing to retry.
        }

        $type = (string) ($payload['type'] ?? '');
        $data = (array) ($payload['data'] ?? []);

        Log::info('CashfreeGateway: webhook received', [
            'type' => $type,
            'order_id' => $data['order']['order_id'] ?? null,
        ]);

        match ($type) {
            'PAYMENT_SUCCESS_WEBHOOK' => $this->onPaymentSuccess($data),
            'PAYMENT_FAILED_WEBHOOK', 'PAYMENT_USER_DROPPED_WEBHOOK' => $this->onPaymentAttemptEnded($type, $data),
            'REFUND_STATUS_WEBHOOK' => $this->onRefundStatus($data),
            default => Log::info('CashfreeGateway: unhandled webhook type', ['type' => $type]),
        };

        return true;
    }

    protected function onPaymentSuccess(array $data): void
    {
        $order = $this->resolveOrderFromWebhook($data);

        if (! $order) {
            return;
        }

        $cfAmount = $data['order']['order_amount'] ?? ($data['payment']['payment_amount'] ?? null);

        if ($cfAmount === null || abs((float) $cfAmount - (float) $order->total) > 0.01) {
            Log::error('CashfreeGateway: webhook amount does not match order total - ignored', [
                'order_id' => $order->id,
                'webhook_amount' => $cfAmount,
                'order_total' => $order->total,
            ]);

            return;
        }

        $payment = (array) ($data['payment'] ?? []);

        $this->completeOrder($order, isset($payment['cf_payment_id']) ? (string) $payment['cf_payment_id'] : null, [
            'payment_group' => $payment['payment_group'] ?? null,
            'payment_time' => $payment['payment_completion_time'] ?? ($payment['payment_time'] ?? null),
        ]);
    }

    /**
     * A single attempt failed / was abandoned. The customer may still retry within
     * the same Cashfree order, so the order itself is NOT marked failed here.
     */
    protected function onPaymentAttemptEnded(string $type, array $data): void
    {
        $order = $this->resolveOrderFromWebhook($data);

        if (! $order || $order->payment_status === Order::PAYMENT_PAID) {
            return;
        }

        $payment = (array) ($data['payment'] ?? []);

        $this->storePaymentData($order, [
            'last_attempt' => array_filter([
                'event' => $type,
                'cf_payment_id' => $payment['cf_payment_id'] ?? null,
                'status' => $payment['payment_status'] ?? null,
                'message' => $payment['payment_message'] ?? null,
                'at' => now()->toISOString(),
            ], fn ($v) => $v !== null),
        ]);
    }

    protected function onRefundStatus(array $data): void
    {
        $refund = (array) ($data['refund'] ?? []);

        Log::info('CashfreeGateway: refund status update', [
            'order_id' => $refund['order_id'] ?? null,
            'refund_id' => $refund['refund_id'] ?? null,
            'cf_refund_id' => $refund['cf_refund_id'] ?? null,
            'status' => $refund['refund_status'] ?? null,
            'amount' => $refund['refund_amount'] ?? null,
        ]);
    }

    protected function resolveOrderFromWebhook(array $data): ?Order
    {
        $cfOrderId = (string) ($data['order']['order_id'] ?? '');
        $order = $cfOrderId !== '' ? $this->findOrderByCashfreeOrderId($cfOrderId) : null;

        if (! $order && ! empty($data['order']['order_tags']['cartxis_order_id'])) {
            $order = Order::find($data['order']['order_tags']['cartxis_order_id']);
        }

        if (! $order) {
            Log::warning('CashfreeGateway: webhook order not found', ['cashfree_order_id' => $cfOrderId]);

            return null;
        }

        return $order->payment_method === self::CODE ? $order : null;
    }

    // ------------------------------------------------------------------
    // Order id / URL helpers
    // ------------------------------------------------------------------

    /**
     * Cashfree order id for a Cartxis order (alphanumeric, `_`, `-`; max 50).
     */
    public function cashfreeOrderId(Order $order): string
    {
        $id = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) ($order->order_number ?: 'ORD-'.$order->id));

        return substr($id, 0, 50);
    }

    public function findOrderByCashfreeOrderId(string $cfOrderId): ?Order
    {
        return Order::where('order_number', $cfOrderId)->first();
    }

    /**
     * Unguessable per-order token that authorizes the public launch/return URLs.
     */
    public static function urlToken(Order $order, string $purpose): string
    {
        return substr(
            hash_hmac('sha256', "cashfree:{$purpose}:{$order->id}:{$order->order_number}", (string) config('app.key')),
            0,
            40
        );
    }

    public static function isValidToken(Order $order, string $purpose, string $token): bool
    {
        return hash_equals(self::urlToken($order, $purpose), $token);
    }

    public function payUrl(Order $order): string
    {
        return route('cashfree.pay', ['order' => $order->id, 'token' => self::urlToken($order, 'pay')]);
    }

    public function returnUrl(Order $order): string
    {
        return route('cashfree.return', ['order' => $order->id, 'token' => self::urlToken($order, 'return')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function paymentData(Order $order): array
    {
        $raw = $order->payment_data;

        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    protected function buildOrderPayload(Order $order, string $cfOrderId, float $amount): array
    {
        $shipping = $order->shippingAddress;
        $billing = $order->billingAddress;

        $name = trim(
            ($shipping?->first_name ?? $billing?->first_name ?? '').' '.($shipping?->last_name ?? $billing?->last_name ?? '')
        );
        $name = strlen($name) >= 3 ? $name : 'Customer';

        $customer = [
            'customer_id' => 'CUST'.($order->customer_id ?: ($order->user_id ?: 'G'.$order->id)),
            'customer_name' => Str::limit($name, 100, ''),
            'customer_phone' => $this->normalizePhone($order->customer_phone ?: ($shipping?->phone ?? $billing?->phone)),
        ];

        if ($order->customer_email && filter_var($order->customer_email, FILTER_VALIDATE_EMAIL)) {
            $customer['customer_email'] = $order->customer_email;
        }

        $meta = ['return_url' => $this->returnUrl($order)];

        // Cashfree only accepts https notify URLs. The webhook can also be
        // registered once in the Cashfree dashboard (recommended).
        $notifyUrl = route('cashfree.webhook');
        if (str_starts_with($notifyUrl, 'https://')) {
            $meta['notify_url'] = $notifyUrl;
        }

        return [
            'order_id' => $cfOrderId,
            'order_amount' => $amount,
            'order_currency' => $this->currency(),
            'customer_details' => $customer,
            'order_meta' => $meta,
            'order_note' => Str::limit('Order '.$order->order_number, 200, ''),
            'order_tags' => ['cartxis_order_id' => (string) $order->id],
        ];
    }

    /**
     * Cashfree order exists already (retry): reuse it only if it is still payable
     * and matches the current order total.
     */
    protected function reuseExistingOrder(CashfreeClient $client, Order $order, string $cfOrderId, float $amount): array
    {
        $existing = $client->getOrder($cfOrderId);
        $status = strtoupper((string) ($existing['order_status'] ?? ''));

        if ($status === 'PAID') {
            throw new \RuntimeException('This order has already been paid.');
        }

        if ($status !== 'ACTIVE') {
            throw new \RuntimeException('This payment session has expired. Please place the order again.');
        }

        if (abs((float) ($existing['order_amount'] ?? 0) - $amount) > 0.01) {
            throw new \RuntimeException('The order total changed. Please place the order again.');
        }

        return $existing;
    }

    protected function amountMatches(Order $order, array $cfOrder): bool
    {
        return isset($cfOrder['order_amount'])
            && abs((float) $cfOrder['order_amount'] - (float) $order->total) <= 0.01;
    }

    /**
     * Cashfree requires exactly 10 digits.
     */
    protected function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        if (strlen($digits) >= 10) {
            return substr($digits, -10);
        }

        return (string) config('cashfree.fallback_phone', '9999999999');
    }

    protected function storePaymentData(Order $order, array $patch): void
    {
        $data = $this->paymentData($order);
        $data['gateway'] = self::CODE;
        $data['cashfree'] = array_merge($data['cashfree'] ?? [], $patch);

        $order->update(['payment_data' => json_encode($data)]);
    }

    protected function sendConfirmationEmail(Order $order): void
    {
        try {
            $template = EmailTemplate::findByCode('order_placed');

            if (! $template) {
                return;
            }

            $shipping = $order->shippingAddress;
            $customerName = $shipping
                ? trim($shipping->first_name.' '.$shipping->last_name)
                : ($order->customer_name ?? 'Customer');

            $currency = $this->currency();

            $template->send($order->customer_email, [
                'customer_name' => $customerName ?: 'Customer',
                'order_number' => $order->order_number,
                'order_date' => $order->created_at->format('F j, Y'),
                'order_total' => ($currency === 'INR' ? '₹' : $currency.' ').number_format((float) $order->total, 2),
                'store_name' => config('app.name', 'Cartxis'),
                'store_url' => url('/'),
            ]);
        } catch (\Throwable $e) {
            Log::error('Order confirmation email failed after Cashfree payment', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
