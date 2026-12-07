<?php

namespace Cartxis\Cashfree\Http\Controllers;

use App\Http\Controllers\Controller;
use Cartxis\Cashfree\Services\CashfreeGateway;
use Cartxis\Shop\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;

class CashfreeController extends Controller
{
    public function __construct(protected CashfreeGateway $gateway) {}

    /**
     * Launch page: opens Cashfree Checkout for the order's payment session.
     *
     * Protected by an unguessable per-order token (no login/session required, so it
     * also works when checkout continues in another browser or webview).
     */
    public function pay(Request $request, Order $order, string $token)
    {
        abort_unless(
            $order->payment_method === CashfreeGateway::CODE
                && CashfreeGateway::isValidToken($order, 'pay', $token),
            404
        );

        if ($order->payment_status === Order::PAYMENT_PAID) {
            Session::put('checkout.last_order_id', $order->id);

            return redirect()->route('shop.checkout.success', ['order' => $order->id]);
        }

        $sessionId = $this->gateway->paymentData($order)['cashfree']['payment_session_id'] ?? null;

        if (! $sessionId) {
            try {
                $sessionId = $this->gateway->client()
                    ->getOrder($this->gateway->cashfreeOrderId($order))['payment_session_id'] ?? null;
            } catch (\Throwable $e) {
                Log::error('CashfreeController: could not load payment session', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (! $sessionId) {
            return redirect()->route('cart.index')
                ->with('error', 'We could not start the Cashfree payment. Please try again.');
        }

        return view('cashfree::pay', [
            'orderNumber' => $order->order_number,
            'sessionId' => $sessionId,
            'mode' => $this->gateway->sdkMode(),
            'sdkUrl' => (string) config('cashfree.sdk_url'),
            'cancelUrl' => route('cart.index'),
        ]);
    }

    /**
     * Customer is sent back here by Cashfree (GET) after the payment attempt.
     * Never trusts the request: the outcome is fetched from Cashfree server-side.
     */
    public function paymentReturn(Request $request, Order $order, string $token)
    {
        abort_unless(
            $order->payment_method === CashfreeGateway::CODE
                && CashfreeGateway::isValidToken($order, 'return', $token),
            404
        );

        try {
            $result = $this->gateway->confirmPayment($order);
        } catch (\Throwable $e) {
            Log::error('CashfreeController: payment verification failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);

            return redirect()->route('cart.index')->with(
                'error',
                'We could not verify your payment right now. If you were charged, your order will be confirmed automatically.'
            );
        }

        // Lets guests open the success page for their own order.
        Session::put('checkout.last_order_id', $order->id);

        switch ($result['status']) {
            case CashfreeGateway::STATUS_PAID:
                Session::forget('cart');

                return redirect()->route('shop.checkout.success', ['order' => $order->id])
                    ->with('success', 'Payment successful! Your order has been confirmed.');

            case CashfreeGateway::STATUS_PENDING:
                return redirect()->route('cart.index')->with(
                    'info',
                    'Your payment is still being processed. We will confirm your order as soon as Cashfree reports it.'
                );

            case CashfreeGateway::STATUS_MISMATCH:
                return redirect()->route('cart.index')->with(
                    'error',
                    'Your payment could not be matched to this order. Please contact support with order #'.$order->order_number.'.'
                );

            default:
                if ($order->payment_status === Order::PAYMENT_PENDING) {
                    $order->update(['payment_status' => Order::PAYMENT_FAILED]);
                }

                return redirect()->route('cart.index')->with(
                    'error',
                    'Payment was not completed. Your order has been saved and you can try again.'
                );
        }
    }

    /**
     * Cashfree webhook (public, signature verified against the raw body).
     */
    public function webhook(Request $request)
    {
        $accepted = $this->gateway->handleWebhook(
            $request->getContent(),
            $request->header('x-webhook-signature'),
            $request->header('x-webhook-timestamp'),
        );

        if (! $accepted) {
            return response()->json(['error' => 'Invalid signature'], 401);
        }

        return response()->json(['status' => 'success']);
    }
}
