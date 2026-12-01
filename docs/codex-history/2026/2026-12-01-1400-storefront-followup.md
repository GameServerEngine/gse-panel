# Task

## User Request

Complete the remaining storefront work from commit ca20fef6 on `working`, preserving concurrent work and making no production writes, deployment, push, or merge.

## Problem

The catalog still used an `Available now` filter, and the development page repeated hosting sales copy. The requested configurable refund/performance promise system also needed stronger policy snapshots, request state, and safe gateway reconciliation than the current cancellation tables provide.

## Root Cause

The earlier storefront pass covered presentation and the slot slider, but did not connect catalog cards to configured location regions or consolidate the development page copy. Existing billing has manual cancellation/refund processing, but no safe end-to-end promise eligibility/request workflow.

## Repositories Inspected

`/home/dev/projects/gse-panel` only. Agent repositories were not changed because this work does not affect agent protocol or lifecycle behavior.

## Files Read

Workspace and repository `AGENTS.md`, `/home/dev/projects/AGENTS.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/storefront-website.md`, prior handoff/history, storefront server list/order/location/development pages, catalog filter, payment gateway/refund/cancellation files, website settings and policy sources.

## Files Changed

`modules/billing/serverlist.php`, `modules/billing/js/catalog_filter.js`, `modules/billing/order.php`, `modules/billing/development.php`, this history record, and tracking documentation.

## Architecture Decisions

Region labels come from configured billing location rows and cards retain all catalog games. Order links carry the selected region, while order validates the region against current configured locations and does not silently substitute another geography. Existing offer, OS, RAM/disk placement and minimum-slot checks remain authoritative. Development requests continue through the existing authenticated ticket/quote/service workflow and staged-payment configuration.

The refund/performance promise requirement is not implemented as automatic financial movement: the current schema and cancellation path do not snapshot policy at purchase or safely represent eligibility, locks, pending gateway reconciliation, partial refunds, and auditable customer/admin outcomes. Existing manual cancellation/refund processing remains the safe pathway; no real transaction was attempted.

## Validation Performed

PHP lint: `serverlist.php`, `order.php`, `development.php`. Node syntax check: `catalog_filter.js`. Existing `StorefrontLocationTest.php`. `git diff --check`. Browser, MySQL, screenshots, and gateway sandbox were not run in this pass.

## Git Commits

Repository

Commit

Hash

Pending until final validation and status review.

## Remaining Work

Implement the refund/performance configuration only after designing and testing the required policy snapshot/request lifecycle, or keep it manual if the architecture cannot prove safe automation. Run isolated MySQL fresh/upgrade/storage tests and Chromium/Playwright desktop, mobile, reduced-motion, HTTP asset, overflow and accessibility checks. No production deployment.
