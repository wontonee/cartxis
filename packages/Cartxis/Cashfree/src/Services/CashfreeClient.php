<?php

namespace Cartxis\Cashfree\Services;

use Cartxis\Cashfree\Exceptions\CashfreeException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Thin REST client for the Cashfree Payment Gateway API (v3-style).
 *
 * Uses Laravel's HTTP client - no vendor SDK required.
 */
class CashfreeClient
{
    public function __construct(
        protected string $appId,
        protected string $secretKey,
        protected string $mode = 'test',
        protected ?string $apiVersion = null,
    ) {}

    public function isProduction(): bool
    {
        return $this->mode === 'production';
    }

    public function baseUrl(): string
    {
        $key = $this->isProduction() ? 'production' : 'test';

        return rtrim((string) config("cashfree.hosts.{$key}"), '/');
    }

    /**
     * Create an order. Returns the decoded order (incl. `payment_session_id`).
     */
    public function createOrder(array $payload): array
    {
        return $this->request('POST', '/orders', $payload);
    }

    public function getOrder(string $orderId): array
    {
        return $this->request('GET', '/orders/'.rawurlencode($orderId));
    }

    /**
     * List payment attempts of an order.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getOrderPayments(string $orderId): array
    {
        $payments = $this->request('GET', '/orders/'.rawurlencode($orderId).'/payments');

        return array_is_list($payments) ? $payments : [];
    }

    public function createRefund(string $orderId, array $payload): array
    {
        return $this->request('POST', '/orders/'.rawurlencode($orderId).'/refunds', $payload);
    }

    /**
     * Verify a Cashfree webhook signature.
     *
     * signature = base64( HMAC-SHA256( timestamp . rawBody, secretKey ) )
     * The raw (unparsed) request body must be used.
     */
    public static function verifyWebhookSignature(string $rawBody, string $timestamp, string $signature, string $secretKey): bool
    {
        if ($timestamp === '' || $signature === '' || $secretKey === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $timestamp.$rawBody, $secretKey, true));

        return hash_equals($expected, $signature);
    }

    protected function http(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->withHeaders([
                'x-client-id' => $this->appId,
                'x-client-secret' => $this->secretKey,
                'x-api-version' => $this->apiVersion ?: (string) config('cashfree.api_version', '2025-01-01'),
            ])
            ->acceptJson()
            ->asJson()
            ->timeout((int) config('cashfree.timeout', 30));
    }

    /**
     * @throws CashfreeException
     */
    protected function request(string $method, string $path, array $payload = []): array
    {
        try {
            $response = $method === 'GET'
                ? $this->http()->get($path)
                : $this->http()->post($path, $payload);
        } catch (ConnectionException $e) {
            throw new CashfreeException('Could not reach Cashfree: '.$e->getMessage(), 0, 'connection_error');
        }

        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->failed()) {
            throw new CashfreeException(
                (string) ($body['message'] ?? 'Cashfree request failed'),
                $response->status(),
                isset($body['code']) ? (string) $body['code'] : null,
                $body,
            );
        }

        return $body;
    }
}
