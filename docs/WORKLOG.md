# Engineering work log

## 2026-12-01 — Claude — storefront website phase s3 (media library)

Added includes/website_media.php (checks, re-save in three sizes, library queries, reference check), includes/website_media_admin.php (Images & Media tab, slot picker dialog, drag and drop), website_media.php (public route: only generated names or known slot ids), migration 21 and the billing_website_media table, an `images` map (slot to stored name) in the website settings, and 18 placeholder WebPs in images/website/defaults/. The update backup already copies the whole panel folder, so uploads/website/ is in it; WebsiteMediaTest checks this. Tests: WebsiteMediaTest passes, WebsiteSettingsTest passes. WebsiteMediaMysqlTest (test 29) was not run here (no test database allowed). install/gse_panel.sql was edited by hand for the new table.

## 2026-12-01 — Claude — storefront website phase s1 (Billing > Website)

Started the storefront website job on `working` (baseline 05542976). Designed the storage in docs/plans/STOREFRONT_WEBSITE.md: two JSON rows per website (draft and published) in billing_website_documents, revisions in billing_website_revisions, media to go under uploads/ (protected by the updater). Added migration step 20 (`db_version` 20) and the two tables to install/gse_panel.sql. The schema build script could not run here (the demo account cannot create a scratch database), so the table blocks were written by hand in dump format and checked on gse_resource_validation_demo.

New code: includes/website_settings.php (schema 1, validation, three approved themes, draft and publish with rollback and the newest 20 revisions, theme colour block), includes/website_placeholders.php (fixed allowlist, single-pass fill, warnings for unknown tokens), admin_website.php (Billing > Website tab: General & Branding, colour pickers, preview, placeholder list, publish). Precedence: content.php (billing_content_stack) and brand.php. The MySQL test found that PHP mysqli exceptions escaped the publish rollback; the database helpers now catch them, so a missing table falls back to the defaults on the storefront.

Tests: WebsitePlaceholdersTest and WebsiteSettingsTest (no database) pass; WebsiteStorageMysqlTest passes on gse_resource_validation_demo and drops its tables. Not done: browser check on the demo copy, uploads, the other Website subsections, import and export.

## 2026-11-30 — Codex — game catalog and configuration synchronization

Resumed the isolated feature worktree after the owner completed the allocation work and rebased this branch onto `4528c7e5`. The `working` checkout was not edited. No release, deployment, push to testing, production database write or remote installation was performed.

Corrected the split catalog/storefront image paths, retained existing filenames, removed 53 redundant bundled billing images, added 22 local canonical assets from existing repository artwork, and provided one decoding/coverage audit with source records. Generic documentation tiles and incorrect/ambiguous artwork were rejected. Current coverage: 147/236 configurations, 89 missing, zero undecodable files, three small-image quality flags. Legacy third-party rights remain unverified.

Corrected missing Windows mod profiles for DayZ Mod, Operation Harsh Doorstop and UT3 by importing all OS profiles and filtering runtime assignments by agent OS. Also corrected importer SQL escaping/error propagation, removed destructive reset from the configuration page, protected used mod records, added transactional successful-import manifests and original-ID repair, and integrated five-minute panel-level drift checks into the existing status poller. A single existing Yellow notification stays active until successful import/reconciliation and then remains in history. Reading does not resolve it. Retirement preserves customer/commercial records and requires separate explicit reactivation before old offers apply again.

The 09:36 UTC independently retrieved LinuxGSM website list has 148 identifiers, mapped to 152 XMLs with Linux blocks. All 236 XMLs pass schema and static startup-placeholder validation. The final local validation run passed 25 suites, including 71 synchronization checks, 28 image checks and four LinuxGSM audit tests. This uses an in-memory SQLite adapter for importer/manifest behavior; real MySQL migration/rollback and browser/HTTP verification remain unverified.

Production counts, live URL serving and Luanti's exact storefront omission could not be established: DNS requests to both public hosts fail, and database access is unavailable. Luanti validates and imports in the harness, but has no verified local artwork. No pricing or commercial offer was invented to make it appear.

Details: [implementation and workflow](GAME_CONFIGURATION_MANAGEMENT.md), [actual audit results and unresolved titles](audits/game-catalog-2026-11-30.md), [feature checkpoints](features/game-catalog-sync.md).

## 2026-12-01 — Claude — storefront phase s4: cinematic homepage

Billing > Website > Homepage now edits the hero, the scroll animation switches and the section list, saved as a draft in the existing website settings JSON (new `homepage` key, schema version 1 unchanged, no migration). The public page is drawn by `includes/website_homepage_render.php`: a full-width hero (priority-loaded picture, mobile picture, overlay and focal point settings), and sections A to I inside the 14-part default homepage, plus image gallery, feature cards, the sticky product screenshot showcase, call to action, featured games and locations. Scroll motion is in `js/homepage_motion.js` (IntersectionObserver and requestAnimationFrame, transform and opacity only, reversed by position on scroll up, off for reduced motion and small screens unless allowed). `sw.js` is network-first for shared files and version `gsw-pwa-2`.

Decisions: hero text left empty falls back to the content layers, so profile text still works; the default hero copy in `content/default.php` now follows the handoff. Sections A and G/H are story sections; the 14-part structure merges G and H into part 10. The showcase is placed as part 6 (Game Server Management) with nine new `shot_*` slots. Move Up/Down replaces drag and drop (the handoff allows that). The label in the task said s3; the cinematic homepage is plan phase s4.

Tests: `HomepageSettingsTest.php` and `HomepageRenderTest.php` (tests 38-44 as static checks), both pass.

Storefront s5 (product integration): featured games, customer features, navigation and footer, company and legal pages, and home page locations now come from the website settings and the live catalog or Billing Locations. `StorefrontProductTest.php` covers tests 45-55 and passes. Browser check not run. Browser check (Playwright, `/home/dev/projects/.devplus/shots/s4-homepage-check.js`, demo copy on 127.0.0.1:8088): 11 of 11 checks pass. The demo copy also needed `includes/game_images.php` copied from the panel. The admin Homepage form was rendered without a database (13 editors, no errors) but not clicked through in a browser.

## 2026-12-01 — Claude — storefront phase s6 (plan phase 6): publishing and portability

Billing > Website gained the SEO tab (`includes/website_seo.php`, `website_seo_admin.php`), Preview & Publish (`website_publish.php`, `website_publish_admin.php`: checks before publish, revision limit, restore, discard, restore defaults), Import & Export (`website_transfer.php`, `website_transfer_admin.php`, `website_export.php`), the First-time setup checklist (`website_setup_admin.php`), the admin-only preview (`website_preview.php`) and `sitemap.php`. Settings keys `seo` and `publishing` are added to the existing website JSON (schema 1, no migration, no install SQL change). Nothing is written to config.inc.php or site_config.local.php; uploaded images stay in uploads/website/.

Tests passed: `WebsitePublishingTest.php`, `WebsiteTransferTest.php`, `WebsiteAccessTest.php`, `WebsiteUpdateSafetyTest.php`, and the existing settings, placeholders, homepage, media and product tests. Not run: `WebsiteStorageMysqlTest.php` (extended for restore, discard, limit, refused publish); the run needs a placement_test database and was refused by the approval gate here. Browser checks not run.

## 2026-11-30 — Claude — storefront phases 7-8: validation and documentation

Ran every non-MySQL billing PHP test one at a time: all passed, except `PlacementConcurrencyTest.php` which skipped without a MySQL socket. The three MySQL tests and `ConfigurationViewTest.js` were not run (command refused for approval). Upgraded the demo database from billing db_version 18 to 21 with the panel's own module update; the website tables now exist. A demo copy was missing `includes/resource_model.php` (HTTP 500 on serverlist and order), copied in from `working`. Fresh install not run: the demo account cannot create a database.

Browser matrix: chromium, firefox and webkit, 5 pages x 4 modes x before (testing) and after (working): 120 captures, all HTTP 200, none flagged; 12 admin Website tabs captured. Screens are in `docs/storefront/screens/`. Wrote `docs/storefront/CUSTOMIZING_YOUR_HOSTING_WEBSITE.md`, `docs/storefront/REPORT.md` and the billing README update. Not deployed.
