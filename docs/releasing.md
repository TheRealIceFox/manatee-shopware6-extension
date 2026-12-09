# Releasing the Shopware extension

1. Update the version in `manatee-bitcoin-payments/composer.json` and confirm
   Shopware compatibility in the root README.
2. Run the tests, coding standards check, Composer audit, and Store compliance
   check in `.github/workflows/tests.yml`. Check the security job as well.
3. Package **only** `manatee-bitcoin-payments/` as the Shopware plugin. From that
   directory, run `shopware-cli extension zip .`. Review the archive contents;
   exclude `vendor/`, tests, caches, local credentials, and logs.
4. Tag the commit after all checks pass and attach the plugin archive to the
   GitHub release. The repository root is the source repository, not the plugin
   installation directory.

Report or resolve any Gitleaks finding before publishing. Removing a secret
from the latest commit does not remove it from Git history; rotate exposed
credentials and clean history before release.
