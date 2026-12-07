# Task

## User Request

Continue `docs/features/rent-passed-games-2026-12-07.md`: review the additional game6 re-test batches, apply XML fixes, make qualifying games live and excluded games inactive, prepare the Linux catalog action, validate, update tracking/history, and commit locally on `working`. Do not push or deploy.

## Problem

The previous pass list covered only 12 qualifying Linux games and could not edit owner-read-only XMLs. The newer verdict file contains 22 qualifying games including game4 `urban_terror_4`, and several tester fixed copies were not reflected in shipped panel XML.

## Root Cause

The tester's `game.fixed.xml` files are temporary per-run copies. Their changes were not synchronized into the panel XML. Two reported log paths were also unsuitable for production: Battlefield Vietnam included the test hostname, and World at War selected a PunkBuster log rather than enabling the game console log.

## Repositories Inspected

- `/home/dev/projects/gse-panel`
- `/home/dev/projects/game-configs` (unrelated dirty work preserved)
- `/home/dev/projects/gse-agent-linux`
- `/home/dev/projects/gse-agent-windows`
- `/home/dev/projects/handoffs/gametest-reports-2026-12-07/game6-all`

## Files Read

Workspace/parent instructions; `docs/WORK_STATUS.md`; `docs/TODO.md`; feature record; `modules/billing/includes/catalog_admin.php`; all newest verdicts and relevant tester reports/XML copies; affected panel XMLs.

## Files Changed

- Added stable console paths to `bf1942.xml` and `bfvietnam.xml`.
- Added `+set logfile 2` and `main/console_mp.log` to `callofdutywaw.xml`.
- Added console paths to `etlegacy.xml`, `ut2004.xml`, and `ut4.xml`.
- Renamed `quake2.xml`, `quake3.xml`, `quakeworld.xml`, and `openttd.xml` to `.xml.inactive`.
- Updated the feature record, `docs/WORK_STATUS.md`, and `docs/TODO.md`.

## Architecture Decisions

The panel remains authoritative for shipped game XML and storefront state. Host-specific tester names are not customer paths. World at War must write its own console log. Linux catalog offers should be enabled through the existing admin publish path so OS matching, missing-offer creation, prices, and XML player caps are applied.

## Validation Performed

- `php modules/config_games/tests/validate_server_configs.php`: passed all server XMLs.
- `php modules/config_games/tests/ConfigurationSyncTest.php`: 90 checks passed.
- Broad `tests/*_test.php` and `modules/billing/tests/*_test.php` sweep: all executed suites passed except the pre-existing `tests/map_images_test.php` failure because `uploads/map_images` is owner-read-only and cannot be created in this checkout. No permission change was made.
- No game6 re-test, production catalog action, push, or deployment.

## Git Commits

Repository: `/home/dev/projects/gse-panel`

Commit: Prepare passed games for Linux storefront

Hash: bbf40f02 (amended after recording final bookkeeping)

## Remaining Work

Leroy re-tests `bfvietnam`, `callofdutywaw`, and `etlegacy` on game6, enables the Linux catalog offers using the feature record, pushes, and deploys.
