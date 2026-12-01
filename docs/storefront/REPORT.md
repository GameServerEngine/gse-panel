# Storefront website: phase s6 validation report (phases 7-8)

Status: validation and documentation pass. Not deployed. Deployment needs authorization.

Plan: `docs/plans/STOREFRONT_WEBSITE.md`. Phase s2 is still open, so some acceptance tests are not complete (see the table).

## 1. Files changed in this phase

- `docs/storefront/CUSTOMIZING_YOUR_HOSTING_WEBSITE.md` (new): provider guide, handoff section 39, with links to the admin screenshots.
- `docs/storefront/REPORT.md` (new): this report.
- `docs/storefront/screens/` (new): 120 public captures (3 browsers x 5 pages x 4 modes x before/after), 12 admin Website tab captures, `layout-check-{chromium,firefox,webkit}.json`, `admin-tabs.json`.
- `modules/billing/README.md`: Website section, test notes, storage and schema pointers.
- `CHANGELOG.md`: one line under Unreleased.
- `docs/TODO.md`, `docs/WORKLOG.md`, `docs/plans/STOREFRONT_WEBSITE.md`: status updates.

No application code was changed in this phase. A missing file in the demo copy was copied in (section 3), which is a demo setup fix, not a repo change.

## 2. Schema changes

None in this phase. The website tables came from earlier phases: billing module `db_version` 20 (`billing_website_documents`, `billing_website_revisions`) and 21 (`billing_website_media`). They are also in `install/gse_panel.sql`.

## 3. Tests performed

**PHP tests (`modules/billing/tests/`)**, each file run once with `timeout 120 php`, one at a time:
- Every non-MySQL test file ran. Each printed a pass or OK line. None failed.
- `PlacementConcurrencyTest.php` printed SKIP because no MySQL socket or host was set.
- Not run: `PlacementEstimateMysqlTest.php`, `WebsiteMediaMysqlTest.php`, `WebsiteStorageMysqlTest.php`, and `ConfigurationViewTest.js`. Running them needs the `GSE_PLACEMENT_TEST_*` variables, and the command was refused for approval in this non-interactive session. The MySQL tests are therefore unverified here, including the publish, revision and restore checks (tests 31, 33-35).

**Upgrade check (demo database `gse_resource_validation_demo`, MySQL 8.0.46):**
- Demo code refreshed from `working` (`modules/billing`, `sql/migrations`).
- Pending migrations applied: OK. The storefront tables are created by the module's `install_queries[20]` and `[21]` (db_version 21) and by `install/gse_panel.sql`, not by the numbered files in `sql/migrations`.
- Panel module update (`updateAllPanelModules()`): billing `18 -> 21`. The three website tables now exist.
- The demo copy lacked `includes/resource_model.php`, so the storefront pages `serverlist.php` and `order.php` returned HTTP 500. The file was copied in from `working`. This was a stale demo copy, not a branch defect.
- Customized content: the demo had no website content before the upgrade, so keeping customized content was not demonstrated on this database.

**Fresh-install check: not run.** The demo DB user has no CREATE DATABASE privilege (ERROR 1044), so an empty scratch database could not be created. The static check of `install/gse_panel.sql` found the website table blocks.

**Browser matrix (Playwright):**
- Engines: chromium, firefox, webkit. Pages: home, serverlist, order, cart, login. Modes: desktop 1440x900, mobile 390x844, reduced-motion, JavaScript disabled.
- Before side: `testing` branch served on a temporary copy at 127.0.0.1:8089. After side: `working` at 127.0.0.1:8088.
- Result: 120 captures, 0 flagged. A capture is flagged if it is non-200, errors, or overflows horizontally on the page.
- Admin: chromium desktop, all 12 Billing > Website tabs captured. The before side has no Website admin, so admin captures exist only for after.
- Limitation: the layout check is by script only (status code, overflow, page errors). Screenshots were not reviewed visually.

**Acceptance tests 1-66 status:**

Status key: PASS = automated test passed this session. PARTIAL = built, with only partial or static checks. NOT RUN = no test run this session. OPEN = not built (plan s2).

| Tests | Status | Evidence / gap |
| --- | --- | --- |
| 1 | PARTIAL | Usable default site on upgraded demo; empty-DB install not run |
| 2 | PARTIAL | Placeholder tests pass; artwork not visually reviewed |
| 3 | NOT RUN | Needs a manual branding review |
| 4, 6 | PASS | `WebsiteSettingsTest` |
| 5, 8, 9 | PASS | `WebsiteMediaTest` (upload and slots) |
| 7, 10 | PARTIAL | Homepage editing built (s4); `HomepageSettingsTest` static |
| 11, 12, 13 | PARTIAL | Section order, disable and templates built (s4); `HomepageSettingsTest` static |
| 14 | PASS | `StorefrontProductTest` |
| 15 | PARTIAL | Navigation built (s5); no dedicated test |
| 16, 17 | PARTIAL | Company and legal pages built (s5); no dedicated test |
| 18 | PARTIAL | SEO built (s6); no dedicated test |
| 19, 20, 21, 22, 23 | PASS | `WebsitePlaceholdersTest`, `WebsiteSettingsTest` |
| 24 | OPEN | Per-field reset not built (plan s2) |
| 25, 26, 27, 28, 29 | PASS | `WebsiteMediaTest` |
| 30 | PASS | `WebsiteUpdateSafetyTest` |
| 31, 32 | PASS | `WebsitePublishingTest`, `WebsiteAccessTest` (preview protected); browser preview not checked |
| 33, 34, 35 | NOT RUN | `WebsiteStorageMysqlTest` not run (MySQL) |
| 36, 37, 66 | PASS | `WebsiteTransferTest` (import tested in-process, not on a second install) |
| 38, 39, 40, 41 | PARTIAL | Static checks only (`HomepageRenderTest`); scroll motion not checked in a browser |
| 42, 43, 44 | PARTIAL | Reduced motion, mobile and JS-off captured in the matrix; script layout check only |
| 45-55 | PASS | `StorefrontProductTest` (order, cart and login pages captured) |
| 56, 57, 59, 60 | PASS | `WebsiteUpdateSafetyTest` |
| 58 | PASS | `WebsiteUpdateSafetyTest`, `WebsiteMediaTest` |
| 61, 63 | PASS | `WebsiteAccessTest` |
| 62, 65 | PASS | `WebsiteMediaTest` |
| 64 | PASS | `WebsiteAccessTest` |

Only test 24 is OPEN (not built). Test 3 and tests 33-35 are NOT RUN. The rest are PASS or PARTIAL as listed. This is a mapping of the tests above, not a full re-audit.

## 4. Tests failed

None among the tests that ran. Not run: the three MySQL tests and the JS test (section 3).

## 5. Remaining limitations

- Plan s2 is open: the per-field reset and the Insert Placeholder button are not built. The guide says so.
- Not run here: fresh install, MySQL tests, the publish-storage tests, and the JS test.
- Customized-content upgrade was not demonstrated because the demo had no website content before the upgrade.
- Browser checks are script-based only. No visual review of screenshots.
- Admin captures exist for the chromium desktop only.
- Expiring preview token is not built (preview is admin-session only).

## 6. Image sources

- Storefront defaults are neutral labelled placeholders in `modules/billing/images/website/defaults/placeholder-<slot>.webp`, added in phase s3. No artwork was sourced, generated or inspected in this phase.
- Pre-existing brand files are still in `modules/billing/images/brand/` (`gse-hero-artwork.webp`, `gse-logo-*.png`, icons). They predate this work and were not changed. Confirm whether they are used before deployment.
- Slot list and suggested subjects: `docs/storefront/IMAGE_SLOTS.md`.

## 7. Upgrade compatibility

- Demo database upgraded from billing db_version 18 to 21 by the panel's own module update. The storefront tables came from the module update (`install_queries[20]` and `[21]`); the numbered migrations 0019-0025 are older allocation and agent migrations.
- No existing table was dropped or altered in this phase.
- The website storage tables use `CREATE TABLE IF NOT EXISTS`, so re-running the upgrade is safe.
- Not verified: fresh install, and upgrade of a database with customized website content.

## 8. Deployment readiness

Not ready for deployment yet. Reasons:

1. Plan s2 is open.
2. The MySQL and fresh-install checks were not run.
3. Browser checks are script-based only.

Nothing was deployed or pushed. Deployment requires authorization.
