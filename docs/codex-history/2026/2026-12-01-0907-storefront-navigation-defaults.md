# Task: Restore default storefront navigation

## User request
Ordering site lacks its menu, before the artwork changes; investigate.

## Problem and root cause
Live HTML contained only Control Panel and Login. `billing_product_clean_navigation()` treated absent built-in `enabled` flags as false instead of inheriting `billing_nav_defaults()`. Existing form omitted unchecked values. Stored footer social links also lost their key during normalization.

## Repositories inspected
gse-panel, working.

## Files read and changed
`modules/billing/includes/website_product.php`, `website_product_admin.php`, `modules/billing/tests/StorefrontProductTest.php`; read menu.php, website_settings.php, brand.php. Missing flags now inherit defaults, explicit unchecked flags submit 0 and remain disabled, stored footer social links survive normalization.

## Validation
PHP lint, StorefrontProductTest, WebsiteSettingsTest, PageHeaderTest, WebsiteTransferTest passed. Live HTML confirmed prior symptom.

## Remaining work
Production not deployed. Persisted explicit disabled links must be reviewed/re-enabled under Billing > Website > Navigation & Footer, then published; do not override intentionally disabled links automatically. Keep independent of active commercial intelligence work. No Claude/Codex launched.
