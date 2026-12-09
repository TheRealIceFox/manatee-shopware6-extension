# Contributing

The plugin source and PHPUnit tests are in `manatee-bitcoin-payments/`. See the
[README](README.md) for local Shopware setup, compatibility, and checkout flow.

Before opening a pull request, run from the plugin directory:

```sh
composer validate --no-check-publish
composer cs-check
composer test
composer audit --locked
```

Use test credentials and remove customer data from examples. Report security
issues privately as described in [SECURITY.md](SECURITY.md).
