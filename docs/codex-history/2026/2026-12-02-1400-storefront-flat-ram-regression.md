# Task

## User Request

Correct regressions from the storefront flat-RAM and location-capacity change, repair the JavaScript fixture, run full suites against HEAD, and do not deploy or commit.

## Problem

Flat ordering RAM replaced demand source labels and leaked into classification, review, and per-slot tests. Placement-flow and configuration-view tests also encoded the removed location-disable behavior or had incomplete fixtures.

## Root Cause

`placement_effective_demand()` rewrote RAM source fields when flat mode was active and had no per-call mode override. Several non-order callers consequently classified every game from flat 8192 MiB.

## Repositories Inspected

- `/home/dev/projects/gse-panel`

## Files Read

- `AGENTS.md`, `/home/dev/projects/AGENTS.md`
- `docs/TODO.md`, `docs/WORK_STATUS.md`, `docs/features/storefront-location-capacity-lock.md`
- Placement, allocation, pricing, order, and related test files

## Files Changed

- Placement demand, quote, classification/review callers, tests, changelog, feature record, TODO, and history.

## Architecture Decisions

Ordering remains flat by default. Per-slot consumers select `per_slot`; source provenance is never replaced by the display mode.

## Validation Performed

Targeted placement, allocation, pricing, review, flow, and Node tests were run. Full comparison remains pending; `GameProfilesTest.php` is read-only and owned by `leroy`, preventing its required test-only mode declaration.

## Git Commits

Repository | Commit | Hash
---|---|---
GSE-Panel | Not committed by request | —

## Remaining Work

Grant the working user write access to `modules/billing/tests/GameProfilesTest.php`, add its explicit per-slot mode, run both complete suites and the pristine HEAD comparison, then reconcile TODO/WORK_STATUS.
