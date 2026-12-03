# Task

## User Request

Make Game Catalog locations and grid columns represent individual remote agents, preserve city/region gates, and make enabled OS-mismatch warnings removable without deleting offers. Do not deploy, commit or push.

## Problem

Agents sharing a city were grouped into one location and one grid column. OS mismatch detection counted disabled offer rows.

## Root Cause

The catalog keyed locations by `billing_locations` city IDs, and mismatch detection tested row existence rather than `enabled = 1`.

## Repositories Inspected

Panel repository `/home/dev/projects/gse-panel`; no agent repository changes were needed.

## Files Read

`AGENTS.md`, `/home/dev/projects/AGENTS.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, catalog admin/grid, storefront location/catalog, placement, order/server list, module migration conventions and billing tests.

## Files Changed

`modules/billing/module.php`, `modules/billing/includes/catalog_admin.php`, `modules/billing/includes/catalog_storefront.php`, `modules/billing/includes/placement_store.php`, `modules/billing/includes/storefront_locations.php`, `modules/billing/admin_catalog.php`, `modules/billing/tests/CatalogAdminGridTest.php`, `modules/billing/tests/PlacementFlowTest.php`, `sql/migrations/0031_storefront_agent_switch.sql`, `CHANGELOG.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/storefront-agent-locations.md`.

## Architecture Decisions

Added `remote_servers.storefront_enabled` with default 1. `install_enabled`, host `enabled`, city `enabled` and region `enabled` retain their existing meanings and remain separate gates. Offers are disabled, never deleted, for OS mismatch cleanup.

## Validation Performed

PHP lint passed for all changed PHP files. Focused grid, placement-flow, storefront-location, bulk-action and OS tests pass. The billing sweep also passes these standalone suites; `AllocationReviewTest.php` retains an existing SQLite `information_schema.COLUMNS` failure in its allocation recheck fixture.

## Git Commits

Repository

Panel

Commit

Not committed per user request.

Hash

N/A

## Remaining Work

Review the uncommitted diff and run MySQL-backed placement tests on a safe copy. Do not deploy or commit without explicit authorization.
