# Task

Storefront remaining work, part B: MySQL validation, browser validation, release prep.

## User Request

Validate migrations 0028/0029 and website/policy behaviour on an isolated MySQL 8.0 database, test the storefront in headless Chromium (desktop and mobile), fix defects, run the regression, update CHANGELOG and TODO, commit on `working`.

## Problem

Nothing since the allocation and policy work had run on MySQL or in a browser.

## Root Cause

See CHANGELOG (Unreleased): runner recovery ignored DEFAULT columns, missing placement_host row blocked orders, wrong redirects and port, slider default, blank page after Accept, unreadable CSS, stale test guards and fixtures.

## Repositories Inspected

gse-panel only.

## Files Read

AGENTS.md, docs/TODO.md, docs/WORK_STATUS.md, migration runner, migrations 0025-0029, billing storefront, order, cart, add_to_cart, placement files, policy files, website settings.

## Files Changed

modules/update/migration_runner.php, sql/migrations/0028_simple_allocation.sql, modules/billing (add_to_cart, cart, order, admin_catalog, panel_admin, css/header.css, includes/catalog_storefront.php, includes/placement_store.php), tests (migration runner, replay, placement, website MySQL tests, SliderDefaultTest), CHANGELOG, docs/TODO.md.

## Architecture Decisions

Fixed the rules where written (runner parser, CSS rules, redirect function). The throwaway copy, harness scripts and screenshots stay outside the repo.

## Validation Performed

MySQL scenarios A, B, C, six MySQL tests, Playwright desktop and mobile run, php -l on 93 changed files, regression 80 passed (see results-b.md in the job folder).

## Git Commits

See `git log` on `working`.

## Remaining Work

check_schema_drift (dump regeneration), policy form and cancellations in a browser, PayPal sandbox refund, live backup and run.
