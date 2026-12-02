# Task

Simplify GSE resource allocation (repo gse-panel, branch `working`).

## User Request

Only RAM and disk decide availability (CPU stored and shown as a grey note only). Allowances only global plus per-agent RAM % and disk %. One review table on Billing > Game Catalog (select all, Game, RAM GB, Disk GB, Servers, check mark, Accept selected) replaces the restriction list, filters and counters; no "approve measured requirements" (measured RAM is a hint). OS from the game XML (greyed servers on the game page, no matching-OS location on the order page, server-side refusal). Remove the machine size note and the Resource Planner. Drop unused schema through the update scripts. Rewrite the spec, update TODO and CHANGELOG, run php -l and the tests, commit on `working`, push, print a summary.

## Problem

The allocation system had CPU, RAM and disk checks, allowances at five levels, a requirement mode per game (default, manual, measured), a dashboard with counters and a filtered restriction list, a measured-requirements approval flow and a Resource Planner, and a game page that let any server be ticked.

## Root Cause

Features were added in layers (phases 1 to 7 of the 2026-11-30 spec) and each kept its own settings and screens.

## Repositories Inspected

gse-panel only. The agents were not changed: CPU reports are still collected.

## Files Read

AGENTS.md (both), CLAUDE.md, docs/TODO.md, docs/WORK_STATUS.md, docs/plans/RESOURCE_ALLOCATION_SPEC.md, RESOURCE_ALLOCATION_ACCOUNTING.md, docs/RESOURCE_ALLOCATION.md, CAPACITY_CALCULATION.md, CHANGELOG.md, migrations 0021 to 0027, modules/billing/admin_catalog.php and includes (allocation_*, placement_*, catalog_admin, catalog_os, catalog_storefront, storefront_locations, configuration_quote, price and bulk files), order.php, includes/resource_model.php, modules/status_history (poller, chart, status_view), modules/administration (module.php, planner files), the allocation tests.

## Files Changed

Engine: modules/billing/includes/placement_estimate.php, placement_store.php, storefront_locations.php, includes/resource_model.php.
Allocation screens and saving: allocation_admin.php, allocation_alerts.php, allocation_measured.php, allocation_view.php, allocation_review.php (new), admin_catalog.php, catalog_admin.php, catalog_games.php.
OS and order page: catalog_storefront.php, configuration_quote.php, order.php.
Callers: bulk_actions_store.php, bulk_view.php, price_assign_store.php, price_groups.php.
Status and charts: modules/status_history/chart.php, includes/chart_lib.php, includes/status_view.php.
Schema: sql/migrations/0028_simple_allocation.sql (new), install/gse_panel.sql (administration menu row and module version only), modules/administration/module.php (db_version 3), navigation.xml, lang/English/modules/administration.php.
Removed: modules/administration/resource_planner.php, resource_planner_capacity.php, resource_planner.css, resource_calc.php, tests/resource_calc_test.php, tests/capacity_planner_test.php, modules/billing/includes/placement_capacity.php and its test, two Obsidian icon rules.
Tools and docs: tools/audit_resource_coverage.php, audit_resource_lib.php, tests/run_diagnostics_tests.sh, docs (spec, RESOURCE_ALLOCATION, ACCOUNTING, CAPACITY_CALCULATION, TODO, WORK_STATUS, features record), CHANGELOG.md, modules/status_history/README.md, modules/assistant/product_facts.txt.
Tests: AllocationAdminTest, AllocationAlertTest, AllocationReviewTest (new), AllocationMeasuredTest, AllocationCommitmentsTest, PlacementEstimateTest, PlacementEstimateMysqlTest, StorefrontLocationTest, GameProfilesTest, CatalogGamesTest, tests/resource_model_test.php, modules/status_history/tests/chart_lib_test.php.

## Architecture Decisions

- One decision stays: `placement_allocation_decide()`. CPU is copied to `current.cpu_pct` for display and never checked.
- The strict approved-profile gate also ignores CPU (single thread, throughput, busy CPUs, steal).
- The review table is driven by pending restrictions (placement_alert), one row per game. Accepting saves requirement, servers, rechecks, then accepts what still does not fit. The old "reopen on material change" step is gone; a row comes back only after the game fitted and later stops fitting.
- The RAM box is the smallest order's RAM; saving keeps the per-player RAM and sets the base RAM (the per-player part shrinks if the box is smaller than it). Mode manual.
- The server tick boxes and the game page list share `catalog_admin_set_servers` / `catalog_admin_require_matching_os`. An existing offer keeps its price when re-ticked.
- OS filtering for the order page is in `catalog_load_offers_for_game` (one place); not_sold cities are not drawn.
- Schema: migration 0028 rebuilds `placement_limits` (one row per agent), turns approved measured numbers into manual requirements and drops `placement_measured`. Columns whose creators are numbered module queries (headroom_cpu_pct, billing_service_requirements) are left and listed in TODO.

## Validation Performed

`php -l` on every changed or new PHP file (35, no errors). Tests (php, each file run on its own): 70 of 71 test files in modules/billing/tests, tests/*_test.php, modules/status_history/tests and modules/assistant/tests pass. The one failure, modules/assistant/tests/assistant_live_check.php, needs an Anthropic key file. The new AllocationReviewTest runs the review flow (listing, OS, save, accept, return, allowances) on an SQLite stand-in. Not run: migration 0028 on MySQL, the MySQL placement tests, the browser.

## Git Commits

See the commits on `working` named in the final report.

## Remaining Work

See docs/TODO.md (rows added 2026-12-01): run migration 0028 and the review table on a MySQL copy, leftover columns, regenerate install/gse_panel.sql, the general fallback editor decision, the "game that fits has no screen" decision, check hosts that relied on the strict gate's CPU refusals.
