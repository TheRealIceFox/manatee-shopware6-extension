# Development and technical reference

Technical details and local development instructions for contributors.

## Repository Layout

```text
.
├── .gitea/workflows/tests.yml
├── .github/workflows/tests.yml
├── docker-compose.yaml
├── LICENSE
├── SECURITY.md
└── manatee-bitcoin-payments/
    ├── src/
    ├── tests/
    ├── composer.json
    └── phpunit.xml.dist
```

## Compatibility

The extension targets Shopware 6.7 with PHP 8.2 through PHP 8.5. It uses Shopware's current `AbstractPaymentHandler` API.

The payment integration uses Shopware's async payment flow. Customers are redirected to an asset-specific instruction page because the Manatee API returns an on-chain address and amount rather than a hosted checkout URL.

## Plugin Overview

Checkout flow:

1. The customer selects Bitcoin, Bitcoin Cash, or Monero as a distinct Shopware payment method.
2. `ManateeAsyncPaymentHandler::pay()` creates an asset-scoped payment through `POST /v1/btc/payments`, `POST /v1/bch/payments`, or `POST /v1/xmr/payments`.
3. Payment metadata is stored on `order_transaction.customFields`.
4. The transaction is moved to `in_progress` using Shopware's `process` transition.
5. The customer is redirected through a signed, time-limited URL to a payment instruction page with address, amount, QR code, and expiry.
6. The page polls a signed status endpoint and redirects confirmed payments to Shopware's own signed finalize URL.
7. Signed webhooks remain the authoritative asynchronous update path.

The plugin sends the Shopware order total as `fiat_amount` and `fiat_currency`, matching the WooCommerce integration. Conversion happens server-side in the Manatee API: BTC/BCH use satoshis and XMR uses exact piconero strings, so merchants do not configure exchange rates inside Shopware.

## Webhook Security

Webhook endpoint:

```text
POST /manatee/payment/webhook
```

Required headers:

* `X-Manatee-Event-Id`
* `X-Manatee-Event-Type`
* `X-Manatee-Timestamp`
* `X-Manatee-Signature: sha256=<hex hmac>`

The HMAC SHA256 signature is verified over `X-Manatee-Timestamp + "." + raw request body` with the configured webhook secret. Requests outside a five-minute timestamp window are rejected. Empty webhook secrets are never accepted.

The signed event's asset and network must match the asset and network persisted for the Shopware transaction. XMR events are verified with the dedicated XMR webhook secret; BTC/BCH use the standard secret.

Legacy signatures without `X-Manatee-Timestamp` are rejected to prevent replay attacks. Legacy event ID and event type header names remain accepted, but the signature must use the current timestamped Manatee headers.

Webhook behavior:

* Invalid signature: `401`
* Invalid payload: `400`
* Unknown but signed event: `200 ignored`
* Duplicate event ID: `200 duplicate`
* Transaction not found: `404`
* Payment intent mismatch: `409`
* Sales channel mismatch: `409`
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

The state service directly triggers Shopware transitions for `in_progress`, `paid`, `cancelled`, and `failed`. Transition failures are logged as errors and propagated, so a webhook is retried instead of incorrectly receiving a successful response.

## Local Development

Start the local Shopware environment from the repository root:

```sh
docker compose up -d
```

The test shop is available at:

```text
http://localhost:8283
```

Default Dockware admin credentials are:

```text
admin / shopware
```

Install and activate the plugin inside the container:

```sh
docker compose exec shopware bash -lc "bin/console plugin:refresh && bin/console plugin:install --activate ManateeBitcoinPayments && bin/console cache:clear"
```

When the Manatee API runs on the host with port `8080` published, use this API base URL inside Shopware:

```text
http://host.docker.internal:8080
```

Webhook URL for a Manatee API running directly on the same host:

```text
http://127.0.0.1:8283/manatee/payment/webhook
```

The Compose file maps `host.docker.internal` to the Docker host through
`host-gateway`, so Shopware can reach a host-run Manatee API. Its published
ports bind only to `127.0.0.1`, so a host-run API can call back through the
loopback URL above. A remote API cannot reach this local webhook URL.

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

The PHPUnit suite covers BTC/BCH/XMR API routing, exact XMR piconero values and Monero QR links, asset-specific credentials, signed return tokens, Shopware 6.7 payment-handler compatibility, asset/network-isolated webhook handling, cancellation review warnings, and conservative transaction state transitions.

## CI

GitHub Actions are configured in `.github/workflows/tests.yml`. The existing
Gitea Actions workflow remains in `.gitea/workflows/tests.yml`.

The workflow performs:

* PHP 8.2, PHP 8.4, and PHP 8.5 with required Shopware extensions
* Composer validation
* Composer dependency installation
* Composer security audit
* PHP syntax linting
* PHPUnit
* Full Shopware CLI validation including Store compliance, PHPStan, ESLint, and Stylelint
* Gitleaks scans of Git history and publishable source on GitHub

## Packaging

The Shopware plugin package should contain `manatee-bitcoin-payments/` as the plugin directory. Do not package this repository root as the extension itself.

Store metadata and clean-package exclusions live in `.shopware-extension.yml`. Build a submission archive from the plugin directory with:

```sh
shopware-cli extension zip .
```

Shopware installs the plugin's production Composer dependencies into the root project during plugin installation and update. Do not include development-only artifacts such as:

* `vendor/`
* `.phpunit.cache/`
* local logs
* Docker volumes

## TODO

* Add a Shopware App variant.
* Add refunds.
* Add partial and overpayment handling.
* Add richer Admin UI for payment details.
* Add full Shopware kernel integration tests.
* Capture German and English Store screenshots in a representative Shopware installation.

