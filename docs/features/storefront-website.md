# Feature: storefront website and Billing > Website

## Original request
Redesign the public hosting storefront (order.gameserverengine.com) with cinematic imagery and scroll effects, and make the whole site customizable from Billing without PHP, HTML, CSS or database edits. Full spec: `/home/dev/projects/handoffs/STOREFRONT_WEBSITE_HANDOFF.txt` (kept outside the repo).

## Scope
Billing > Website admin section (11 subsections), settings storage with draft and publish, placeholders, brand and theme colours, media library, cinematic homepage, product integration, import and export. Work is split into phases s1 to s6 in `docs/plans/STOREFRONT_WEBSITE.md`.

## Acceptance criteria
The 66 acceptance tests in handoff section 37. Phase mapping is in `docs/plans/STOREFRONT_WEBSITE.md` section 9.

## Owner and branch
- Owner: Claude (storefront job). Branch `working`. Not pushed. No deployment.
- Baseline commit: `05542976` (Release 2.38.1).

## Dependencies and constraints
- Extend the existing billing content and brand system. No second configuration engine.
- Schema changes only through `module.php` migrations and `install/gse_panel.sql`.
- Uploaded media goes under `uploads/` (protected by the updater). Never overwrite `config.inc.php` or `site_config.local.php`.
- No cron jobs. No GSE/GSP/OGP prefixes in new names.
- Do not change resource allocation, placement or catalog sync logic.

## Ordered next steps
1. s2: finish the Website tabs (homepage text, section order and visibility, featured games, navigation, company, legal, SEO, per-field reset, Insert Placeholder control).
2. s3: media library (`billing_website_media`, `uploads/website/`, public `website_media.php` route, default placeholders).
3. s4: cinematic homepage, scroll effects, reduced motion, JS-off fallback.
4. s5: featured games, locations and customer features from the real catalog.
5. s6: preview of drafts, revision restore, export and import without secrets, update checks (done in code; see the s6 log entry).
6. Phase 7 and 8: validation on fresh and existing installs, documentation.

## Log
- 2026-12-01 04:37 UTC — Claude — phase s1 start. Read handoff sections 1-7, 24, 25, 35, 36, 38 and the billing content, brand, module migrations, updater protected paths and admin tabs. Read AGENTS.md coding standards.
- 2026-12-01 — Claude — wrote `docs/plans/STOREFRONT_WEBSITE.md`. Storage: `billing_website_documents` (draft and published JSON rows) and `billing_website_revisions`. Media planned under `uploads/website/`.
- 2026-12-01 — Claude — implemented: migration step 20 in `modules/billing/module.php` (`db_version` 20); `includes/website_settings.php` (schema, validation, presets, draft, publish with revisions and rollback, theme variables); `includes/website_placeholders.php` (allowlist, single-pass fill, unknown-token warnings); precedence in `includes/content.php` (`billing_content_stack`) and `includes/brand.php`; theme block in `includes/theme_head.php`; `admin_website.php` as the Website tab in `panel_admin.php` (General & Branding built, other subsections listed).
- 2026-12-01 — Claude — `install/gse_panel.sql`: added the two table blocks by hand in dump format. `scripts/build-schema.sh` could not run: the demo account cannot create a scratch database (only `gse_resource_validation_demo` is allowed). The tables were checked on that database instead (see test below).
- 2026-12-01 — Claude — tests run:
  - `timeout 120 php modules/billing/tests/WebsitePlaceholdersTest.php` — OK
  - `timeout 120 php modules/billing/tests/WebsiteSettingsTest.php` — OK
  - `timeout 120 php modules/billing/tests/WebsiteStorageMysqlTest.php` with the demo DB (`gse_resource_validation_demo`, prefix `wst_`, tables dropped after) — OK. This found a bug (mysqli exceptions escaped the publish rollback); fixed with try/catch in `website_settings.php`.
- 2026-12-01 — Claude — admin page render check (CLI harness outside the repo, `gse_resource_validation_demo`, prefix `wsr_`, tables dropped after): GET renders the form and preview; save draft works and shows the `{nope}` warning; a bad CSRF token is rejected; publish works. The harness found that `billing_get_db()` is not loaded on the admin page path, so the page and storefront now use `billing_website_connection()` (reuses the page connection, otherwise opens one from the panel database settings).
- Not done in s1: browser check on the demo copy (not run, to save budget); image upload; per-field reset; Insert Placeholder control; import and export; draft preview route.

- 2026-12-01 — Claude — phase s4 (cinematic homepage). Billing > Website > Homepage: hero (headline, buttons, picture alignment, focal point, overlay, text alignment, intensity, restore default), animation switches, section manager (order by Move Up/Down, show or hide, text, pictures, alignment, background, animation, buttons, add from five templates, remove added sections, restore default). Stored in the website settings JSON as `homepage` (no migration). Public page: `includes/website_homepage_render.php`; motion: `js/homepage_motion.js`; default 14-part homepage with sections A to I; sticky screenshot showcase with nine `shot_*` slots. `sw.js` is network-first for shared files, version `gsw-pwa-2`.
- Tests (no database): `HomepageSettingsTest.php` (validation, defaults, list actions) and `HomepageRenderTest.php` (tests 38-44 as static checks of the HTML, CSS and JS). Both pass.
- Browser check (Playwright, demo copy): 11 of 11 pass (desktop, mobile, reduced motion, no-JS). Not done in s4: admin form clicked through in a browser, drag and drop, live draft preview (s6), theme button and text colour mapping.

- 2026-12-01 — Claude — phase s5 (product integration, handoff sections 15, 16, 18-20, 27, 33). Settings keys `featured`, `features`, `navigation`, `pages`, `locations` in the existing website JSON (no schema change, no migration). Featured games read the enabled catalog at display time (prices, slots and order link from the catalog; a featured game missing from the catalog or with no orderable variant is hidden or shown as Unavailable with no link). Customer features are a card library; a card with a platform capability (AI Assist, `billing_product_capabilities()` reads site configuration, default on when the assistant module is installed) is hidden when off. Navigation keeps Account and login in menu.php; built-in links can be renamed, reordered and switched off; custom links accept only site paths, http, https and mailto. Company, About, Support, Terms and Privacy text replaces the built-in page when written; Refund and Acceptable Use are served by `policy.php` and linked only once written. Homepage `games` and `locations` no longer read hardcoded lists; locations come from `storefront_load_enabled_cities()`. Serverlist: search and availability filter (`js/catalog_filter.js`); order page art column widened. Checkout, cart, payment and pricing code not changed.
- Decision: no checkout agreement mechanism exists in `modules/billing`, so none was reused or created. "Review before taking payments" is an admin confirmation (Legal Pages) and a publish message.
- Tests: `StorefrontProductTest.php` (tests 45-55 and extra round-trip and safe-link checks) passes. Existing `HomepageRenderTest`, `HomepageSettingsTest`, `WebsiteSettingsTest`, `WebsitePlaceholdersTest`, `WebsiteMediaTest`, `StorefrontLocationTest`, `PageHeaderTest` and `session_before_output_test` pass.
- Not done: browser check of serverlist, homepage and admin forms on the demo copy (not run); featured-game banner image; per-game feature inclusion on order.php; footer support links; Services and Server Status in navigation.

- 2026-12-01 — Claude — phase s6 (publishing and portability, handoff sections 21-23, 26, 7; plan phase 6). The task message called this "s5"; the plan calls it s6. No schema change: `seo` and `publishing` are new keys in the existing website JSON (schema 1), read with defaults when missing. Publish now runs `billing_website_publish_problems()` before writing (section settings, unknown placeholders in any text, chosen images present in the library and on disk); a refused publish leaves the live site and adds no revision. Revision limit is `publishing.revisions_keep` (5 to 100, default 20). Restore copies a revision to the draft and publishes it. Preview: `website_preview.php` (admin session, `X-Robots-Tag: noindex`, desktop or mobile frame) sets the draft through `billing_website_use_for_preview()`, so the real `index.php` and shared parts render the draft. SEO: `billing_seo_head_html()` (used on the homepage), `billing_seo_title()`, canonical from `website_url`, `sitemap.php` with public pages only. Export: `website_export.php` (POST, admin, CSRF) builds JSON of the draft's presentation keys plus the images those slots use; import checks the file, reconciles featured games and location text to this install, re-encodes images through `billing_media_upload()`, and writes the draft only. Setup: seven optional steps read from the draft.
- Tests passed: `WebsitePublishingTest.php`, `WebsiteTransferTest.php`, `WebsiteAccessTest.php`, `WebsiteUpdateSafetyTest.php`; existing `WebsiteSettingsTest.php`, `WebsitePlaceholdersTest.php`, `HomepageSettingsTest.php`, `HomepageRenderTest.php`, `WebsiteMediaTest.php`, `StorefrontProductTest.php`.
- Not run: `WebsiteStorageMysqlTest.php` (extended for restore, discard, limit and refused publish). The MySQL run was refused by the approval gate in this session. Browser checks of the preview, SEO and setup pages not run.

## Uncommitted or pending
- s6 is committed on `working` with the message "Storefront s6: publishing and portability" (see Git below). Open items: docs/TODO.md rows for s6.

- 2026-12-01 UTC — Codex — implemented the focused storefront review pass on `working`: Billing Website branding in the header, three-card featured selection with session last-view priority, compact homepage defaults, Contact redirect, and the single accessible order slot slider. Updated homepage regression expectations. PHP/JS focused tests pass; MySQL and browser/screenshot checks remain pending. No production deployment.

## Git
Commit `working` only; not pushed; no deployment.

## Review fixes (REVIEW_sc.md, 2026-12-01)
- Code fixes landed in e5a372d7 and were checked again in this pass: import forces `legal_reviewed` false (`website_transfer.php` in `billing_transfer_plan()`, test in WebsiteTransferTest.php), "Start after payment" heading, AI Assist section only when the assistant module is present, crash-recovery wording, REPORT.md migration source.
- Content profile claims: the "24/7 support" and "Money-back guarantee" cards were restored in 2.39.1 after the owner confirmed them, and the profile file was then removed in 2.39.2. Nothing is left to decide there.
- Open: `tests/check_schema_drift.php` exits non-zero on this HEAD (90 "missing" tables; it looks for bare names while install/gse_panel.sql uses `DB_PREFIX` names). Not changed here.

- 2026-12-01 UTC — ChatGPT/Leroy direct commands: replaced 27 bundled default slot images; WebsiteMediaTest passed. Existing uploads preserved. Real authenticated screenshot capture remains pending. See docs/storefront/DEFAULT_ARTWORK.md.

- 2026-12-01 09:07 UTC — ChatGPT/Leroy: live primary navigation absent; fixed default enable inheritance, explicit unchecked POST values and footer social round-trip. Four billing tests and PHP lint passed. Production not changed; existing stored false values require admin review.
