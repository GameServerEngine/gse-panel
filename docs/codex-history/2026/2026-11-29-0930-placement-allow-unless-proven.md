# Task
Resource placement: allow unless proven otherwise; find out why game3 (KC) has no calibration; game4 needs a benchmark.

## User Request
"Why does KC not have any calibration? Fix. And the new game4 needs benchmarked. If a game has no data we should assume that means 0 and is installed. But we should be able to GUESS on many games for initial resource. I NEVER said leave them off until we have data. Someone inferred that, my position would be the opposite: allow it unless proven otherwise."

## Problem
The order site showed 135 of 139 offers Unavailable (4 of 319 offers placeable): 99 offers on game3 "host has no calibration"; 216 on game5/game6 "configuration outside temporary pilot policy" (two games, Linux only, up to 16 slots, policy expiring 24 h after verified_at).

## Root Cause
The placement gate was built to fail closed: no placement_host row, or a game without an approved profile, refused the order. Nothing in the repo can produce a calibration (only a profile builder, tools/resource_profile.php), so game3 never had one. The fail-closed rule was an inference, not an owner decision (docs/GSE-RESOURCE-PLACEMENT-ROLLOUT.md and TODO said "by design"). The owner's rule is the opposite.

## Repositories Inspected
gse-panel (working). Live read-only checks on core (placement_evaluate for every enabled offer).

## Files Read
modules/billing/includes/placement_store.php, storefront_locations.php, tests/placement_mysql.inc, PlacementBootstrapTest.php, docs/GSE-RESOURCE-PLACEMENT-ROLLOUT.md, docs/TODO.md.

## Files Changed
modules/billing/includes/placement_estimate.php (new), placement_store.php, tests PlacementEstimateTest.php and PlacementEstimateMysqlTest.php (new), PlacementBootstrapTest.php (removed with the pilot rule), docs/GSE-RESOURCE-PLACEMENT-ROLLOUT.md, docs/TODO.md, CHANGELOG.md.

## Architecture Decisions
- placement_evaluate: no placement_host row or purpose bootstrap -> placement_estimate(); purpose public without an approved profile for the offer -> placement_estimate(); purpose public with a profile -> the strict gates as before; purpose profiling is still refused (being benchmarked).
- placement_estimate_decide() is plain logic: no reading, an old reading (over 10 minutes) or missing numbers are not proof and allow the order; refused only for a fresh "not answering" reading, or RAM, disk or CPU use plus guessed demand plus reserved orders over the Game Catalog limits.
- placement_guess_demand(): initial guesses by game family (RAM base and per slot, install size, CPU); a game with no family needs 0. CS2 uses its measured install size. All in placement_guess_families(), one place to edit.
- Reservations (placement_hold) store the estimate (mode estimate-v1) and count against later orders; holds in another format count as 0.
- The temporary bootstrap pilot rule and its 24 h expiry are removed.

## Validation Performed
php -l; PlacementEstimateTest (pure logic) passes; on a real MySQL 8 scratch database (placement_test_est on core, dropped): PlacementEstimateMysqlTest, PlacementFlowTest, PlacementConcurrencyTest (6 connections), PlacementCapacityTest, StorefrontLocationTest all pass. Not done: the live storefront after deployment, a real order.

## Git Commits
See git log on working.

## Remaining Work
Benchmark and calibration tooling (game4 first), measured usage replacing the guesses, the poller fix (2.34.5+) so game3's samples stop saying down.
