# Storefront review (task sc, check only)

Scope: storefront commits on branch `working` (fa4eb019 to dae069d8), checked against `docs/storefront/REPORT.md` and handoff sections 13, 22, 26, 32 and 33.

Method: static reading of the code and grep checks. No tests were run and no servers were started for this review. Line numbers refer to the working tree at dae069d8.

## Findings

### 1. Import can switch on the legal-review flag (medium, security/accuracy)
- `modules/billing/includes/website_transfer.php:146` runs `billing_website_clean($document['settings'])` on the uploaded file. The `pages` block goes through `billing_product_clean_pages()`, which keeps `legal_reviewed` as sent (`modules/billing/includes/website_product.php:462`).
- Failure: an export edited by hand with `"pages": {"legal_reviewed": true}` imports with the flag set. The publish gate (`modules/billing/includes/website_publish_admin.php:49`) only checks that flag, so the admin can publish imported legal text without a review. The plan note at `website_transfer.php:178` says the opposite.
- Fix: in `billing_transfer_plan()`, force `$settings['pages']['legal_reviewed'] = false` after the clean step (as the export already does at `website_transfer.php:55`).

### 2. Timing claim in the default homepage (medium, handoff 33)
- `modules/billing/includes/website_homepage.php:109`: heading "Start in minutes". Handoff 33 forbids invented provisioning times. The body text ("created automatically when your payment clears") is fine.
- Fix: retitle to something without a time, e.g. "Start after payment".

### 3. Default homepage sections are not gated by platform capability (medium, handoff 33)
- The customer feature cards are hidden when their capability is off (`website_homepage_render.php:347-350`, `website_product.php:214-215`). The story sections are not. `website_homepage.php:149-152` always adds an "AI Assist" section ("Your game server. Your AI assistant."). `website_product.php:310` shows that `ai_assist` depends on the assistant folder being installed.
- `website_homepage.php:173` says "Scheduled operations and crash recovery keep your community playing when you are away." That overstates crash recovery (it restarts the server; it does not keep play going).
- Fix: skip the AI section when `ai_assist` is off, and reword line 173.

### 4. Invented claims in a bundled content profile (medium, handoff 33; pre-existing, not changed by these commits)
- `modules/billing/content/gameservers-world.php:31` "24/7 support ... Better support than most hosts give."
- `modules/billing/content/gameservers-world.php:32` "Money-back guarantee ... no questions asked."
- The profile is selectable with `content_profile` (`content/gameservers-world.php:5`, `includes/content.php:10`). If the owner picks it, these claims go live. There is no evidence in the repo that a money-back policy exists.
- Fix: remove the two cards or replace them with supported statements. Owner decision needed for the policy wording.

### 5. REPORT.md misstates the migration source (low, accuracy)
- `docs/storefront/REPORT.md:31` and `:101` say "Migrations 0019-0025 applied". Files `sql/migrations/0019-0025` are older, unrelated allocation and agent migrations.
- The storefront tables come from the module's `install_queries[20]` and `[21]` in `modules/billing/module.php` (db_version 21), plus `install/gse_panel.sql:430-466`. That path matches the rule "existing migrations AND install/gse_panel.sql", but the report should say so.
- Fix: correct the wording in REPORT.md.

### 6. Pending import kept in the session (low)
- `modules/billing/includes/website_transfer_admin.php:38` reads the whole uploaded JSON (up to 20 MB, `website_transfer.php:36-40`) from `$_SESSION['website_import_json']`. This makes every session large until the import is applied or cancelled.
- Fix: store a short-lived temp file outside the web root, or keep only the checked plan. Low priority.

### 7. Routing note (info)
- `modules/billing/admin_website.php:43-44`: a POST with `do=import_apply` sent from the media tab goes to the media handler, not the import handler. No security effect (CSRF and admin checks run first at `admin_website.php:163`), but it is confusing.

## Checked and OK

- **CSRF and admin checks.** Every Website POST goes through `admin_website.php:163` (`billing_website_csrf_ok`, `hash_equals`, `website_settings.php:237-239`). Admin role is checked in `includes/admin_auth.php:26`. The export (`modules/billing/website_export.php:8-17`) and the preview (`website_preview.php:12-17`) also check admin, and the export also checks CSRF. The preview sends `noindex` and only reads the draft.
- **Upload validation.** `website_media.php:120-145` checks size, `getimagesize`, the finfo MIME type and minimum/maximum sides. Only JPEG, PNG, WebP and AVIF are accepted; SVG is rejected. Files are decoded and re-encoded with GD (`website_media.php:204-230`), which removes embedded content. Stored names are random hex (`website_media.php:108`, `:222`). The original name is cleaned with `basename()` (`:321`).
- **Public media route.** `modules/billing/website_media.php` accepts only a validated stored name or a slot id. It takes no paths and lists nothing. Errors do not show paths.
- **Path exposure.** No `billing_media_dir()` or `__DIR__` value is echoed in the storefront or admin pages (grep of `website_*.php`).
- **Export contents.** `billing_transfer_export_json()` (`website_transfer.php:89-98`) reads only the draft settings and the images. It does not read the config, orders, invoices, users or credentials. Media rows give display name, category, alt text, caption and licence text, which the owner entered on purpose.
- **Import safety.** The file is parsed with `json_decode` only and never executed (`website_transfer.php:104-119`). Media is re-validated through `billing_media_upload` (`:185-200`). Images for unknown slots are dropped (`:174-176`). Featured games are reconciled against the enabled catalog (`:150-156`). Locations are matched to local ids (`:157-168`). The import writes only the draft (`:212-226`), and the admin must tick a confirm box first.
- **Output escaping.** Homepage text goes through `billing_homepage_e()` (`website_homepage_render.php:19-29`). Legal-page markdown escapes all text and only allows safe links (`website_pages.php:28-40`). Raw HTML is not kept in any content field.
- **Link safety.** `billing_product_safe_url()` (`website_product.php:31-50`) blocks `javascript:`, `data:` and `//host`. Homepage links use `billing_homepage_url_ok()` (`website_homepage.php:274-282`).
- **Prices and availability.** Prices and slots are read from the catalog at render time (`website_product.php:167-180`, `website_homepage_render.php:298-315`). Featured games come from `catalog_load_enabled_games()`. None are stored in the settings.
- **Marketing copy.** No uptime figures, customer counts, testimonials, unlimited claims, Windows Docker or custom JAR claims were found in the storefront defaults (grep). The customer-feature cards say "best effort" for support (`website_product.php:240`).
- **Unused CSS.** Each new `.gsw-*` class in the `header.css` additions has a use in PHP or JS. `gsw-align-center` and `gsw-align-right` are built from a variable (`website_homepage_render.php:152`). This is a class-level check only; property-level dead rules were not checked.
- **Schema.** Storefront tables are in `install/gse_panel.sql:430-466` and in `module.php` `install_queries` (`CREATE TABLE IF NOT EXISTS`). No table is dropped or altered.

## Not verified

- The updater's file replacement rules were not read in full. `uploads/website/` is outside what `includes/functions.php` names; `WebsiteUpdateSafetyTest` covers this but was not run here.
- The MySQL tests and fresh-install check (REPORT.md section 3 and 8) were not run in this review.
- No browser checks were run for this review.
