# Manatee Bitcoin Payments for Shopware 6

This repository contains the Shopware 6 extension for accepting Bitcoin payments through the Manatee Bitcoin Payment API.

The Shopware plugin itself lives in `manatee-bitcoin-payments/`. Repository-level files such as Docker, CI, and development documentation live in this root directory.

## Repository Layout

```text
.
├── .gitea/workflows/tests.yml
├── docker-compose.yaml
└── manatee-bitcoin-payments/
    ├── src/
    ├── tests/
    ├── composer.json
    └── phpunit.xml.dist
```

## Compatibility

The extension targets Shopware 6.5+ and 6.6+ with PHP 8.1 or newer. The current test environment runs on PHP 8.3.

The payment integration uses Shopware's async payment flow. Customers are redirected to a plugin-provided instruction page because the current Manatee API returns a Bitcoin address and amount rather than a hosted checkout URL.

## Plugin Overview

Checkout flow:

1. The customer selects Bitcoin.
2. `ManateeAsyncPaymentHandler::pay()` creates a Bitcoin payment through `POST /v1/btc/payments`.
3. Payment metadata is stored on `order_transaction.customFields`.
4. The transaction is moved to `in_progress` where Shopware allows the transition.
5. The customer is redirected to a Shopware payment instruction page with address, amount, and expiry.
6. `finalize()` remains defensive for Shopware async return handling.
7. Webhooks are the authoritative asynchronous update path.

Because the Manatee API expects `amount_sats`, configure `Sats per Currency Unit`. For example, if the store currency is EUR and the current quote is 1 EUR = 1700 sats, set this value to `1700`.

## Installation In Shopware

Copy the plugin directory into a Shopware installation:

```sh
cp -R manatee-bitcoin-payments custom/plugins/manatee-bitcoin-payments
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

`apiKey` and `webhookSecret` use password fields in `config.xml`. Access to plugin configuration should be limited to trusted administrators.

## Webhook Security

Webhook endpoint:

```text
POST /manatee/payment/webhook
```

Required headers:

* `X-Event-ID`
* `X-Event-Type`
* `X-Signature: sha256=<hex hmac>`

The HMAC SHA256 signature is verified over the exact raw request body with the configured webhook secret. Empty webhook secrets are never accepted.

Webhook behavior:

* Invalid signature: `401`
* Invalid payload: `400`
* Unknown but signed event: `200 ignored`
* Duplicate event ID: `200 duplicate`
* Transaction not found: `404`
* Payment intent mismatch: `409`
* Processed event: `200 processed`

## State Mapping

Default Manatee-to-Shopware mapping:

* `pending`: no terminal transition
* `detected`: transaction `in_progress`
* `confirmed`: transaction `paid`
* `expired`: transaction `cancelled`, unless already paid
* `failed`: transaction `failed`, unless already paid
* `cancelled`: transaction `cancelled`, unless already paid

Already paid transactions are never reset by `expired`, `failed`, or `cancelled`.

If a transaction is already `cancelled` or `failed` and a later `confirmed` event arrives, the plugin updates Manatee metadata and logs a manual-review warning. It intentionally does not mark the transaction paid, so no automatic fulfillment is triggered.

The MVP state service can directly trigger Shopware transitions for `in_progress`, `paid`, `cancelled`, and `failed`. Other valid configured Shopware state names are accepted by configuration validation but logged as debug-only no-ops until a dedicated transition strategy is added.

## Local Development

Start the local Shopware environment from the repository root:

```sh
docker compose up -d
```

If you run Composer directly on the host, install the PHP extensions required by Shopware first. For Ubuntu with PHP 8.3 CLI:

```sh
sudo apt update
sudo apt install php8.3-gd php8.3-mysql
php -m | grep -Ei '^(gd|pdo_mysql)$'
```

If your CLI uses a different PHP version, install the matching packages, for example `php8.2-gd php8.2-mysql`.

## Tests

Install development dependencies from the plugin directory:

```sh
cd manatee-bitcoin-payments
composer install
composer test
```

Additional syntax check:

```sh
find . -name '*.php' -not -path './vendor/*' -print0 | xargs -0 -n1 php -l
```

When the plugin is installed inside a Shopware project, you can use the Shopware root dependencies instead:

```sh
cd /path/to/shopware
vendor/bin/phpunit -c custom/plugins/manatee-bitcoin-payments/phpunit.xml.dist
```

The PHPUnit suite covers the current `/v1/btc/payments` API contract, sales-channel-aware config normalization, recursive log redaction, raw-body webhook signature validation, unknown event handling, and conservative transaction state transitions.

## CI

Gitea Actions are configured in `.gitea/workflows/tests.yml` and run on every push.

The workflow performs:

* PHP 8.3 setup with required Shopware extensions
* Composer validation
* Composer dependency installation
* PHP syntax linting
* PHPUnit

## Packaging

The Shopware plugin package should contain `manatee-bitcoin-payments/` as the plugin directory. Do not package this repository root as the extension itself.

Do not include development-only artifacts such as:

* `vendor/`
* `.phpunit.cache/`
* local logs
* Docker volumes

## TODO

* Add a Shopware App variant.
* Add refunds.
* Add partial and overpayment handling.
* Improve multi-Sales-Channel specific configuration discovery for webhooks.
* Add Admin UI for payment details.
* Add full Shopware kernel integration tests.
