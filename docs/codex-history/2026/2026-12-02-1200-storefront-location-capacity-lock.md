# Task

## User Request

Make every order location show its own maximum players, lock the slider to the selected location, keep availability independent of slider position, add per-location quote metadata, and default placement RAM to flat 8192 MiB while preserving a tested per-slot switch.

## Problem

The order quote judged every location at the default/requested slot count, so a location that could accept a smaller order appeared unavailable and the browser could un-check locations as the slider moved.

## Root Cause

`storefront_quote()` passed the requested slots to `placement_decision()` and `configuration.js` treated each refresh as an availability authority.

## Repositories Inspected

Panel repository only; this is storefront/placement code and does not change agent repositories.

## Files Read

AGENTS.md, /home/dev/projects/AGENTS.md, docs/TODO.md, docs/WORK_STATUS.md, storefront location/quote/order/configuration files, placement estimate/store, pricing code, and focused billing tests.

## Files Changed

modules/billing/includes/configuration_quote.php; modules/billing/order.php; modules/billing/configuration.js; modules/billing/includes/placement_estimate.php; CHANGELOG.md; docs/TODO.md; docs/WORK_STATUS.md; docs/features/storefront-location-capacity-lock.md.

## Architecture Decisions

Non-tier offers use a binary search over the inclusive offer range. Tier offers test only configured tier counts and choose the largest passing tier. Quote prices clamp to the selected offer's orderable range. Flat RAM is the default; manual RAM rows still win.

## Validation Performed

PHP lint passed for changed PHP files. JavaScript syntax check passed. Focused behavioral tests remain to be completed; no live database or deployment was used.

## Git Commits

Repository: gse-panel

Commit: none (user explicitly requested uncommitted changes)

Hash: none

## Remaining Work

Add/adjust focused quote, max-search, order-path, and JavaScript tests; run the billing test suite; review region-filter behavior and any pre-existing failures.
