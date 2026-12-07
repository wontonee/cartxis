# Cartxis Cashfree Payment Gateway

Accept payments in India with [Cashfree Payments](https://www.cashfree.com/) — UPI, cards, net banking, wallets and Pay Later.

- No vendor SDK (uses Laravel's HTTP client against the Cashfree PG REST API)
- Credentials are stored in the database (Admin → Settings → Payment Methods), never in `.env`
- Test (sandbox) and Production modes with separate keys
- Customer return **and** webhook both confirm the order; completion is idempotent
- Refunds via Cashfree (credit memos), mobile API support

## Install / enable

The package ships with Cartxis. After pulling it:

```bash
composer dump-autoload
php artisan cartxis:extensions:sync     # registers + activates bundled extensions
```

Then open **Admin → Settings → Payment Methods → Cashfree**.

## Configure (sandbox first)

1. In the Cashfree dashboard switch to **Test**, then **Developers → API Keys** and copy the Test **App ID** and **Secret Key**.
2. In Cartxis choose **Test Mode**, paste the test keys and save. Toggle the method **active**.
3. In Cashfree **Developers → Webhooks** add the URL shown on the config page
   (`https://your-store.com/webhooks/cashfree`) and enable *Payment Success*, *Payment Failed*, *User Dropped* and *Refund Status*.
   Webhooks are verified with your Secret Key (`HMAC-SHA256(timestamp + rawBody)`, base64).
4. Place a test order as a customer and pay with a Cashfree [test payment method](https://www.cashfree.com/docs/payments/online/resources/sandbox-environment).
5. Verify: order shows **Paid / Processing**, an invoice and a `cashfree` transaction exist.
6. For production: switch to **Production Mode**, enter live keys (the account must be activated by Cashfree) and register the webhook in the live dashboard. Live webhooks and return URLs need HTTPS.

Test and live keys are never mixed: Test mode uses only the test keys, Production only the live keys.

## How it works

```
Checkout → CashfreeGateway::processPayment()
        → POST /pg/orders  (order_id = Cartxis order number, amount in INR)
        → redirect to /cashfree/pay/{order}/{token}   (loads cashfree.js v3, opens Checkout)
Cashfree → customer back at /cashfree/return/{order}/{token}
        → server calls GET /pg/orders/{id} (+ /payments) and completes the order if PAID
Cashfree → POST /webhooks/cashfree  (signature verified; same idempotent completion)
```

- The pay/return URLs carry an unguessable per-order token (HMAC of the order + app key). The return page never trusts query data: it asks Cashfree for the status and checks the paid amount equals the order total.
- A failed/dropped *attempt* does not fail the order (customers can retry inside the same Cashfree order); the order is marked failed only when the customer returns without paying.
- Retrying the same Cartxis order reuses the live Cashfree order (`order_already_exists`) instead of creating a duplicate.

## Mobile API (`/api/v1/checkout`)

| Step | Behaviour |
|------|-----------|
| `GET payment-methods` / `POST payment-method` | `gateway_config`: `{ environment: sandbox|production, currency }` (no secrets) |
| `POST place-order` (cashfree) | adds `cashfree_order_id`, `cashfree_payment_session_id`, `cashfree_environment` for the Cashfree Flutter SDK |
| `POST verify-payment` | server-side check against Cashfree; finalizes order/invoice/transaction; `402` while not paid |

## Notes & limits

- Currency: INR. Minimum amount ₹1.00.
- Cashfree requires a 10-digit customer phone. If the order has none, `cashfree.fallback_phone` (`src/Config/cashfree.php`) is used.
- `notify_url` is sent per order only on HTTPS stores; otherwise rely on the dashboard-registered webhook.
- API version header defaults to `2025-01-01` (`cashfree.api_version`).

## Tests

```bash
php artisan test tests/Feature/Payments/CashfreeGatewayTest.php
```
