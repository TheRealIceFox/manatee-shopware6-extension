# Security policy

Report vulnerabilities privately to **security@manatee-api.io**. Please do not
include credentials or customer information in reports or public issues.
Include reproduction steps, the Shopware and PHP versions, and the expected
impact. We ask that you coordinate disclosure while we investigate and fix the
issue.

Security fixes target the latest stable release. Development code on `main`
is not a published release. The hosted Manatee service is outside this
repository.

The plugin stores API keys and webhook secrets in Shopware configuration.
Restrict configuration access to trusted administrators. Payment instructions
use signed, time-limited URLs; webhooks require a timestamped HMAC signature.
