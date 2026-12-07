# Billing module (storefront)

The billing module is the customer storefront for game server hosting. It lives in `modules/billing` inside the GameServer Engine panel repo and can be served on its own virtual host.

The module is required: the panel does not let it be disabled. Install steps, with the DNS record and the Apache and nginx virtual hosts, are in `INSTALL.md` and at https://gameserverengine.com/storefront.html.

## Rebranding

Change the name and company in `site_config.local.php` (per install, not in git), or in `site_config.php` for a default that goes with the code:

```php
'brand' => [
    'name'    => 'Your Store Name',
    'company' => 'Your Company',
],
```

Anything not set falls back to the defaults in `includes/brand.php`. The logo comes from the panel (Settings > Panel logo), and its size from Settings > Panel logo size. `images/brand/` holds the fallback mark used when no panel logo is set.

## Configuration (`site_config.php`)

| Key | Purpose |
|---|---|
| `base_path` | Storefront base URL path |
| `panel_path` | Path to the panel installation |
| `paypal_key_file` (set in `site_config.local.php`) | Encryption key for the stored PayPal secret. Keep it outside the web root, readable by the web server only. |
| `panel_base` | Panel address for the Control Panel link and shared pictures |
| `brand` | Name, company, tagline, email and Discord link (see above) |

`site_config.php` is tracked in git and holds the defaults. `site_config.local.php` is gitignored and overrides it on each install. `site_config.example.php` lists the keys.

## Storefront text (content profiles)

All storefront wording is content. `content/default.php` is the neutral text every new install gets. To use your own wording, copy it to `content/<name>.php` (it only needs the keys you change), then set `'content_profile' => '<name>'` in `site_config.local.php`. Single texts can also be changed with `'content' => [...]` in `site_config.local.php`. Lists replace, keyed arrays merge, and `{name}`, `{company}` and `{email}` are filled from the brand settings. Address lines, phone and the Careers page are part of the content (`contact.address_lines`, `contact.phone`, `careers.enabled`).

## Website (Billing > Website)

The home page, navigation, company and legal pages, SEO and images are edited in **Billing > Website** (twelve tabs: Setup, General, Homepage, Media, Featured, Customer, Navigation, Company, Legal, SEO, Publish, Transfer). Edits are saved as a draft in `billing_website_documents`. Publishing copies the draft to the live state in one transaction and keeps the last 20 revisions in `billing_website_revisions`. Uploaded images are in `billing_website_media` and stored outside the program folder, so updates do not replace them. Bundled defaults are labelled placeholders in `images/website/defaults/` (`placeholder-<slot>.webp`) and are only used when no upload exists.

- Provider guide with the admin screenshots: `../../docs/storefront/CUSTOMIZING_YOUR_HOSTING_WEBSITE.md`
- Image slots (id, size, suggested subject): `../../docs/storefront/IMAGE_SLOTS.md`
- Plan, phase status and acceptance test mapping: `../../docs/plans/STOREFRONT_WEBSITE.md`; validation results: `../../docs/storefront/REPORT.md`

Schema: billing module `db_version` 20 (documents, revisions) and 21 (media). The same tables are in `install/gse_panel.sql`.

## Services

Administration > Billing > Services edits what customers can order besides game servers. A service is a paid service (order form, ticket and invoice) or a support type (ticket only), with a fixed price or a quote, payment steps like `Deposit | 50` and `Payment on delivery | 50`, and the questions asked. An order creates a row in `billing_service_requests`, a support ticket named `[Service] title`, and an invoice (`invoice_kind = 'service'`, with `request_id`, `stage_no`, `stage_label`) for the first step. Paying a service invoice moves the request on and writes to the ticket; it never creates a server order. For a quote, send the price on the Requests table; use Bill next step for later steps.

## Installable app (PWA)

The storefront is installable: `manifest.php` (not .json, which `.htaccess` blocks), `sw.js`, `offline.html` and the icons in `images/brand/` (`gse-icon-192.png`, `gse-icon-mark.png` at 512 px). `includes/theme_head.php` links them and registers the worker. Pages and POSTs are never cached. Needs HTTPS and `sw.js` served from the storefront root.

## PayPal

- Set up in the billing admin, PayPal section. Mode is `sandbox` or `live`.
- Enter the client ID and secret, then press **Test connection**. The secret is stored encrypted with the key in `paypal_key_file`.
- Webhook path defaults to `/paypal/webhook.php`. The full URL is the site base URL plus that path.
- Refunds go through PayPal.

## Orders and invoices

- Customers order from the catalog, which creates an invoice first (see `INVOICE_FIRST_FLOW.md`).
- Payment is captured through `api/capture_order.php`. The invoice is then marked paid and the service is activated by `classes/BillingLifecycleService.php`.
- Gateways live in `classes/`: PayPal, Stripe and manual. `GatewayFactory` chooses one.

## Lifecycle (cron)

`cron-shop.php` runs once a morning while Automatic billing (Billing > Payment gateways) is on; while it is off it changes nothing. It handles renewal invoices, expiry notices, suspension at expiry and deletion after the grace period. Expiry and deletion only apply to services that have an expiration date. Admin servers are not billed.

## Documentation in this folder

- `INSTALL.md`: domain, virtual hosts, payment and cron checklist
- `INVOICE_FIRST_FLOW.md`: how orders become invoices and services
- `INVOICE_SYSTEM.md`: invoice fields and statuses
- `PANEL_INTEGRATION.md`: how the storefront uses the panel
- `COUPON_SYSTEM.md`: coupons
- `PAYPAL_DEBUGGING_GUIDE.md`: PayPal troubleshooting
- `docs/`: per-game setup docs shown on the storefront

## Tests

`tests/BillingLifecycleServiceTest.php` covers the lifecycle service. Run each file in `tests/` with the PHP CLI, one at a time, for example `timeout 120 php modules/billing/tests/WebsitePublishingTest.php`.

The website tests are `WebsiteSettingsTest`, `WebsitePlaceholdersTest`, `WebsiteMediaTest`, `WebsitePublishingTest`, `WebsiteTransferTest`, `WebsiteAccessTest`, `WebsiteUpdateSafetyTest`, `HomepageSettingsTest`, `HomepageRenderTest` and `StorefrontProductTest`. The `*MysqlTest.php` files need a real MySQL database: set `GSE_PLACEMENT_TEST_HOST` (or `GSE_PLACEMENT_TEST_SOCKET`), `GSE_PLACEMENT_TEST_USER`, `GSE_PLACEMENT_TEST_PASSWORD` and `GSE_PLACEMENT_TEST_DB`. The database name must start with `placement_test` or `gse_resource_validation`; otherwise the test refuses to run. Without those variables they skip.
