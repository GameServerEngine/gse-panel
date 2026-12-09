# Task

## User Request

Panel part of the resource stats work: implement per-agent stats switches, daily baselines, requested chart ranges, and a per-game resource view in `modules/status_history` and `modules/server`; update schema, migration, tests, docs and tracking; work on `working`, commit locally, do not push/deploy, and leave Leroy's Battlefield XML edits unstaged.

## Problem

Status history was controlled by one panel-wide setting, did not retain the agents' daily baseline line, chart ranges used rollups for 24 hours, and there was no cross-server game resource page.

## Root Cause

The original status-history implementation predated the agent-level stats switch and baseline reply fields. Its chart range map and settings model also reflected the older six-hour raw/seven-day hourly defaults.

## Repositories Inspected

- `/home/dev/projects/gse-panel` (Panel repository)
- Agent repositories were not changed; the user supplied their protocol commits as the dependency context.

## Files Read

Parent/workspace instructions, `docs/TODO.md`, `docs/WORK_STATUS.md`, status-history README/library/poller/settings/chart/view, server list page, migration 0031, fresh schema, billing migration registration, migration replay test, chart and snapshot tests, and billing tests.

## Files Changed

Migration/schema, status-history parser/poller/settings/charts/game page/module navigation/README/tests, server list controls, billing compatibility registration, update migration assertions, CHANGELOG, TODO, WORK_STATUS, feature record, and this history record. Protected `bf1942.xml` and `bfvietnam.xml` were not staged.

## Architecture Decisions

- Stats polling is selected by `remote_servers.stats_enabled`; no new global switch was introduced.
- Baselines use the agent's measured timestamp as the primary-key day identity and `INSERT IGNORE`, allowing the repeated daily line to be harmless.
- Range source selection remains centralized in `ch_ranges()` and uses raw, hourly, or daily tables directly.
- Game usage keeps the existing RUNNING-only CPU/RAM rule and largest-disk rule from `game_usage_lib`.

## Validation Performed

- `php -l` on every changed PHP file: passed.
- Status-history parser and chart tests: passed.
- Snapshot test: passed.
- Update safety tests: passed.
- Billing PHP test suite: passed; existing warnings/skips were non-fatal.
- Migration replay test: skipped because no disposable MySQL connection was configured.
- `git diff --check`: passed.

## Git Commits

Repository

Commit

Hash

Panel (`/home/dev/projects/gse-panel`)

Add per-agent resource stats and baselines

`a16d03fe`

## Remaining Work

No deployment or push performed. A disposable MySQL replay and browser check remain for the owner/Leroy. The two pre-existing Leroy XML edits remain unstaged.

