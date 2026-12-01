# Task

Allocation simplification, round 2 (Claude, branch `working`).

## User Request

Drop the saved fallback requirement for unknown-family games; list games with no saved numbers in the review table as "guess" rows (sold somewhere only); keep the unused CPU columns and CPU collection and note it in TODO; make sure no path refuses or warns on CPU; update tests, spec, TODO, CHANGELOG; commit, do not push.

## Problem

`placement_requirements` row 0 was still read as a hidden general fallback. Games with no saved numbers had no screen. The approved-profile gate still refused a profile or reservation that had no `cpu_t`.

## Root Cause

Round 1 left the row-0 argument path (`$generalRow`) in place, listed only games with a pending restriction, and kept `cpu_t` in `resource_metrics()`.

## Repositories Inspected

gse-panel (Panel). Agents not touched: CPU collection is unchanged.

## Files Read

AGENTS.md, /home/dev/projects/AGENTS.md, docs/WORK_STATUS.md, docs/TODO.md, docs/plans/RESOURCE_ALLOCATION_SPEC.md, docs/RESOURCE_ALLOCATION.md, includes/resource_model.php, modules/billing/includes (placement_estimate, placement_store, allocation_admin, allocation_review, allocation_view, price_groups, price_assign_store, bulk_*), tests listed below.

## Files Changed

includes/resource_model.php; modules/billing/includes/placement_estimate.php, allocation_admin.php, allocation_review.php, allocation_view.php, price_groups.php, price_assign_store.php, bulk_actions_store.php, bulk_view.php, data/game_resource_profiles.php; tests AllocationReviewTest, AllocationAdminTest, AllocationMeasuredTest, GameProfilesTest, PlacementEstimateTest, PriceGroupsTest; CHANGELOG.md, docs/TODO.md, docs/WORK_STATUS.md, docs/RESOURCE_ALLOCATION.md, docs/plans/RESOURCE_ALLOCATION_SPEC.md, docs/features/resource-allocation-simplification.md.

## Architecture Decisions

- Unknown games use only the bundled `general` numbers. The DB row 0 stays in place (no schema work) and is never read; a TODO row says to delete it in the next migration.
- "No saved numbers" means no placement_requirements row with mode manual. Guess rows are listed only for games with an enabled offer.
- `cpu_t` leaves `resource_metrics()`: CPU is never reserved, compared or required. CPU collection and the unused CPU columns stay on purpose.

## Validation Performed

php -l on every changed PHP file. Passed: AllocationReviewTest (new guess-row cases), AllocationAdminTest, AllocationMeasuredTest, AllocationAlertTest, AllocationCommitmentsTest, PlacementEstimateTest, PlacementFlowTest, PriceGroupsTest, PriceAssignTest, BulkActionsTest, GameProfilesTest, CatalogGamesTest, SlotsDisabledTest, StorefrontLocationTest, CostModelTest, CatalogAdminGridTest, tests/resource_model_test.php. Not run: MySQL tests (no MySQL), browser check.

## Git Commits

Repository: gse-panel. Commit: see `git log` on `working` ("Drop the hidden fallback row, list guess rows in the review table, remove last CPU refusals"). Hash: in git log. Not pushed.

## Remaining Work

MySQL run of migration 0028 and the MySQL tests; browser check of the guess label; delete placement_requirements row 0 in a later migration.
