# Task

## User Request
Implement storefront visual and featured-game changes in `/modules/billing`: original local tactical hero artwork, centered Configure Server buttons, globally persisted latest valid game view in the center card, distinct random side games, tests, documentation, and a scoped commit without deployment.

## Problem
The hero was not a tactical game scene, card actions were left aligned, and homepage recency was visitor-session-only and placed first.

## Root Cause
`website_product.php` read `$_SESSION['billing_last_viewed_game_key']`, written by `order.php`; CSS used `align-self: flex-start`.

## Repositories Inspected
- `/home/dev/projects/gse-panel`

## Files Read
Project instructions, work tracking, storefront feature documentation, homepage renderer, product settings/selection, order page, module migrations, catalog loader, CSS, homepage/settings tests, and the existing hero asset.

## Files Changed
`modules/billing/includes/featured_recency.php`, `modules/billing/includes/website_product.php`, `modules/billing/order.php`, `modules/billing/module.php`, `modules/billing/css/header.css`, `modules/billing/images/brand/gse-hero-tactical.svg`, work tracking, feature record, and this history record.

## Architecture Decisions
- Use one InnoDB singleton row and atomic upsert, not per-visitor or unbounded records.
- Record only after a valid public order/configuration page has validated the game and offers.
- Keep catalog pricing, availability, and order IDs authoritative; only reorder selected cards and shuffle eligible sides.
- Use an original local SVG with right-side silhouettes and a dark left gradient.

## Validation Performed
- PHP lint passed for all changed PHP files.
- `HomepageRenderTest.php` passed.
- `HomepageSettingsTest.php` passed.
- Browser/mobile rendering, live migration, and cross-session database checks were not run in this environment.

## Git Commits
Repository

Commit

Hash

## Remaining Work
Run browser desktop/mobile and live cross-session checks, then commit the scoped change. Do not deploy without approval.
