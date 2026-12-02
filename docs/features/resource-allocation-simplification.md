# Resource allocation simplification

Status: code and no-database tests done on `working` (Claude, 2026-12-01). MySQL runs, browser check and live update not done.
Owner: Claude. Branch: `working`. Baseline commit: b5663160. Spec: docs/plans/RESOURCE_ALLOCATION_SPEC.md. How it works: docs/RESOURCE_ALLOCATION.md.

## Original request (summary)
Scale the allocation system back: only RAM and disk decide (CPU stored and shown as a grey note only); allowances only global plus per-agent RAM % and disk %; one review table on Billing > Game Catalog (select-all box, Game, RAM GB, Disk GB, Servers, check mark, Accept selected) replacing the restriction list, filters and counters; the "approve measured requirements" flow removed (measured RAM is a hint); OS from the game XML (greyed servers on the game page, no matching-OS server means the location is not listed, server-side refusal); remove the machine size note and the Resource Planner; drop columns and tables only the removed features used, through the normal update scripts; rewrite the spec, update TODO and CHANGELOG, run tests, commit and push `working`. Do not touch `testing`, do not deploy.

## Acceptance criteria
1. CPU never makes a game unavailable or restricted (decision, allowances, restriction reasons, strict gate).
2. Allowances: global default and per-agent RAM % / disk %. Disk is a hard limit. Unknown host data never passes.
3. Review table as described; accepting clears the row and the warning; the row returns only when new agent data makes the game not fit a ticked server again; the server status warning links to the table.
4. OS rule on the game page, the review table, the order page and on save.
5. Order page: matching-OS server without RAM or disk shows "Unavailable" in red (RAM and disk only).
6. Resource Planner, machine size note, their menu rows, strings and tests removed; unused schema dropped or listed in TODO.

## Checkpoints
- 2026-12-01T15:11Z (Claude): read AGENTS.md, WORK_STATUS, TODO, the old spec and all allocation code. Implemented the engine change (placement_estimate.php, resource_model.php strict gate), alerts (no signature or reopen step, game-wide accept), measured collection (hint only), new allocation_review.php and allocation_view.php, admin_catalog.php handlers, OS filtering in catalog_storefront.php and order.php, migration 0028, administration module db_version 3, removal of the planner. Tests rewritten or updated: AllocationAdminTest, AllocationAlertTest, AllocationMeasuredTest, AllocationCommitmentsTest, PlacementEstimateTest, StorefrontLocationTest, GameProfilesTest, CatalogGamesTest, tests/resource_model_test.php, status_history chart_lib_test; new AllocationReviewTest (SQLite stand-in). Result: 70 of 71 test files pass; the one failure is modules/assistant/tests/assistant_live_check.php (needs an API key file, unrelated). `php -l` clean on all changed PHP files.
- 2026-12-01 (Claude, round 2): owner answers applied. Removed every read of placement_requirements row 0 (`$generalRow` arguments gone, `placement_load_requirement_row` loads one game). Review table now also lists sold games with no saved numbers, marked "guess" (allocation_review.php, allocation_view.php). CPU audit: the strict gate in includes/resource_model.php still refused a profile or reservation without cpu_t; removed (cpu_t no longer in resource_metrics). CPU columns and collection stay on purpose (TODO). Tests passed: AllocationReviewTest, AllocationAdminTest, AllocationMeasuredTest, AllocationAlertTest, AllocationCommitmentsTest, PlacementEstimateTest, PlacementFlowTest, PriceGroupsTest, GameProfilesTest, CatalogGamesTest, tests/resource_model_test.php. Committed on `working`, not pushed.
- Not run: migration 0028 on MySQL, PlacementEstimateMysqlTest, PlacementConcurrencyTest, migration_replay_mysql_test (no MySQL server reachable here), the browser.

## Next safe action
On a MySQL copy of a live panel: run the update (migration 0028, administration module db_version 3), open Billing > Game Catalog, check the review table, accept one row, check the server status warning; then run the MySQL tests (see docs/TODO.md).

## Uncommitted changes
None after the commit on `working` (see git log).
