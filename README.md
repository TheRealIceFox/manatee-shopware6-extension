# Manatee Crypto Payments for Shopware 6

[![Tests](https://github.com/TheRealIceFox/manatee-shopware6-extension/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/TheRealIceFox/manatee-shopware6-extension/actions/workflows/tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue?style=flat-square)](LICENSE)
[![PHP 8.2–8.5](https://img.shields.io/badge/PHP-8.2%E2%80%938.5-777BB4?style=flat-square&logo=php&logoColor=white)](manatee-bitcoin-payments/composer.json)
[![Shopware 6.7](https://img.shields.io/badge/Shopware-6.7-189EFF?style=flat-square)](#requirements)

Accept Bitcoin (BTC), Bitcoin Cash (BCH), and Monero (XMR) in a self-hosted Shopware 6 shop through the Manatee Payment API. Customers see the payment address, exact amount, QR code, and expiry after checkout. Signed webhooks update the payment status in Shopware.

## Requirements

- Self-hosted Shopware 6.7 and PHP 8.2–8.5.
- A Manatee account with an API key and matching webhook secret for the network you want to use.
- A publicly reachable HTTPS shop URL for production webhooks. A local test setup is described in the [development guide](docs/development.md#local-development).

The plugin does not ask for wallet seed phrases or private keys. Manatee supplies receiving addresses, pricing, and payment status.

## Install

**From a GitHub Release (when available):** Download the plugin ZIP attached to the release. In Shopware Administration, open **Extensions → My extensions → Upload extension**, upload the ZIP, then install and activate **Manatee Bitcoin Payments**. Upload the release ZIP, not GitHub's automatically generated source archive. [Shopware's extension guide](https://docs.shopware.com/en/shopware-6/configuration/settings/system/myextensions/) describes the upload and activation flow.

**From source:** Copy the `manatee-bitcoin-payments/` directory from this repository into your Shopware installation and run these commands from the Shopware root:

```sh
cp -R /path/to/this-repository/manatee-bitcoin-payments custom/plugins/manatee-bitcoin-payments
bin/console plugin:refresh
bin/console plugin:install --activate ManateeBitcoinPayments
bin/console cache:clear
```

The plugin's production Composer dependencies are resolved during installation. Do not copy this repository root into `custom/plugins`.

## Configure payments

1. Open **Extensions → My extensions → Manatee Bitcoin Payments → Configuration**. Save the API URL, API key, and webhook secret. Keep **Test** mode selected for the first BTC or BCH order.
2. For Monero, enter the separate XMR API key and webhook secret. The default network is **Stagenet**; Mainnet requires its own production credentials and explicit selection.
3. Use **Test API connection** after saving the BTC/BCH settings. This verifies API access; a completed checkout is needed to verify webhook delivery.
4. Open **Settings → Shop → Payment Methods**. Enable Bitcoin, Bitcoin Cash, and/or Monero, assign each method to the relevant sales channel, and check its availability rules.

The default API URL is `https://api.manatee-api.io`. The plugin sends the shop's webhook URL when it creates a payment. For production, the Manatee API must be able to reach your shop over HTTPS.

## Try a payment

1. Place an order in a sales channel where a Manatee payment method is enabled and select that method at checkout.
2. Check that the payment page shows the expected asset, amount, address, QR code, and expiry. Bitcoin, Bitcoin Cash, and Monero are separate payment methods.
3. To test confirmation, pay on the matching **test network** using its test funds. Keep BTC/BCH in Test mode and XMR on Stagenet. Wait for the required confirmations and webhook delivery.
4. Check the Shopware order transaction: a detected payment remains **in progress**; a confirmed payment becomes **paid** by default. An expired or failed unpaid payment is cancelled or marked failed. A payment arriving after cancellation is flagged for manual review.

If the page remains pending, check the selected network and credentials, webhook reachability, and the Shopware logs. The API connection test alone does not test the webhook. For a local Shopware test shop, see the [development guide](docs/development.md#local-development).

## Support and further details

- [Technical and local development guide](docs/development.md)
- [Manatee documentation](https://manatee-api.io/docs/)
- [Security policy](SECURITY.md) — report vulnerabilities privately to **security@manatee-api.io**
- [Contributing](CONTRIBUTING.md)

Licensed under [MIT](LICENSE).
