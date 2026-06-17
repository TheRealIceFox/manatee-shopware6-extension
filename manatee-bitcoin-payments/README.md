# Manatee Bitcoin Payments for Shopware 6

Shopware 6 payment plugin for Bitcoin payments through the Manatee Bitcoin Payment API.

## Compatibility Assumptions

This MVP targets Shopware 6.5+ and 6.6+ with PHP 8.1+. The payment handler uses `AsyncPaymentHandlerInterface` with `pay()` and `finalize()`. The customer is redirected to a plugin-provided instruction page because the current Manatee API returns a Bitcoin address instead of a hosted checkout URL.

## Installation

Copy the plugin folder to your Shopware installation:

```sh
cp -R ManateeBitcoinPayments custom/plugins/ManateeBitcoinPayments
bin/console plugin:refresh
bin/console plugin:install --activate ManateeBitcoinPayments
bin/console cache:clear
```

Then open Shopware Admin:

1. Go to Settings > Shop > Payment Methods.
2. Enable `Bitcoin`.
3. Assign it to the relevant Sales Channel.
4. Check availability rules.

## Configuration

Configure the plugin in Shopware Admin:

* API Base URL
* API Key
* Webhook Secret
* Sats per Currency Unit
* Confirmations Required
* Payment Expiry Minutes
* Debug Logging
* Test Mode
* Transaction states for detected, confirmed, expired, and failed payments

Webhook URL:

```text
{shop-url}/manatee/payment/webhook
```

`apiKey` and `webhookSecret` use password fields in `config.xml`. If a Shopware version renders them differently, keep access restricted to trusted administrators.

## Checkout Flow

1. Customer selects Bitcoin.
2. `ManateeAsyncPaymentHandler::pay()` creates a Bitcoin payment through the Manatee API.
3. Intent metadata is stored on `order_transaction.customFields`.
4. The transaction is moved to `in_progress` where possible.
5. Customer is redirected to a Shopware payment instruction page with address and amount.
6. `finalize()` remains defensive for Shopware async return handling.
7. Webhooks remain the authoritative asynchronous update path.

Because the Manatee API expects `amount_sats`, configure `Sats per Currency Unit`. For example, if the store currency is EUR and the current quote is 1 EUR = 1700 sats, set this value to `1700`.

## Webhook Security

The webhook endpoint is:

```text
POST /manatee/payment/webhook
```

Manatee must send:

* `X-Event-ID`
* `X-Event-Type`
* `X-Signature: sha256=<hex hmac>`

HMAC SHA256 is verified over the exact raw request body with the configured webhook secret. Empty webhook secrets are never accepted.

Webhook behavior:

* Invalid signature: `401`
* Invalid payload: `400`
* Unknown but signed event: `200 ignored`
* Duplicate event ID: `200 duplicate`
* Transaction not found: `404`
* Payment intent mismatch: `409`
* Processed event: `200 processed`

## State Mapping

* `pending`: no terminal transition
* `detected`: transaction `in_progress`
* `confirmed`: transaction `paid`
* `expired`: transaction `cancelled`, unless already paid
* `failed`: transaction `failed`, unless already paid
* `cancelled`: transaction `cancelled`, unless already paid

Already paid transactions are never reset by `expired`, `failed`, or `cancelled`.

If a transaction is already `cancelled` or `failed` and a later `confirmed` event arrives, the plugin updates Manatee metadata and logs a manual-review warning. It intentionally does not mark the transaction paid, so no automatic fulfillment is triggered.

The MVP state service can directly trigger Shopware transitions for `in_progress`, `paid`, `cancelled`, and `failed`. Other valid configured Shopware state names are accepted by configuration validation but logged as debug-only no-ops until a dedicated transition strategy is added.

## Privacy

The plugin sends the following data to the Manatee API when creating a payment:

* Calculated satoshi amount
* Webhook URL
* Required confirmation count
* Expiry window
* Underpayment tolerance
* Shopware order/transaction reference

Secrets are not sent to the storefront and are redacted from logs.

## Local Webhook Test

Example signature generation:

```sh
body='{"version":"1","type":"payment.detected","data":{"payment_id":"pay_test","txid":"tx_test","address":"tb1q...","amount_sats":10000,"received_sats":10000,"confirmations":0,"webhook_url":"https://shop.example.com/manatee/payment/webhook"}}'
secret='your-webhook-secret'
signature=$(printf '%s' "$body" | openssl dgst -sha256 -hmac "$secret" -hex | sed 's/^.* //')

curl -i \
  -X POST 'https://shop.example.com/manatee/payment/webhook' \
  -H "Content-Type: application/json" \
  -H "X-Event-ID: evt_test" \
  -H "X-Event-Type: payment.detected" \
  -H "X-Signature: sha256=$signature" \
  --data "$body"
```

## Troubleshooting

* Payment method does not appear: run `plugin:refresh`, ensure plugin is active, assign payment method to Sales Channel.
* API key missing: configure API Base URL and API Key in plugin settings.
* Webhook returns 401: check raw body, `X-Signature`, and webhook secret.
* Webhook returns 409: Manatee payment ID does not match the stored transaction custom field.
* State transition failed: Shopware may reject invalid transitions; these are logged as debug and are not fatal.

## Tests

Run syntax checks from the plugin directory:

```sh
find . -name '*.php' -print0 | xargs -0 -n1 php -l
```

For plugin-local execution, install dev dependencies first:

```sh
composer install
composer test
```

Shopware requires common PHP extensions such as GD and PDO MySQL. On Ubuntu with PHP 8.3 CLI, install them before running Composer:

```sh
sudo apt update
sudo apt install php8.3-gd php8.3-mysql
php -m | grep -Ei '^(gd|pdo_mysql)$'
composer install
composer test
```

If your CLI uses a different PHP version, install the matching packages, for example `php8.2-gd php8.2-mysql`.

When the plugin is installed inside a Shopware project, use the Shopware root dependencies instead:

```sh
cd /path/to/shopware
vendor/bin/phpunit -c custom/plugins/manatee-bitcoin-payments/phpunit.xml.dist
```

The PHPUnit suite covers the current `/v1/btc/payments` API contract, sales-channel-aware config normalization, recursive log redaction, raw-body webhook signature validation, unknown event handling, and conservative transaction state transitions.

## TODO

* Add a Shopware App variant.
* Add refunds.
* Add partial/overpayment handling.
* Improve multi-Sales-Channel specific configuration discovery for webhooks.
* Add Admin UI for payment details.
* Add full Shopware kernel integration tests.
