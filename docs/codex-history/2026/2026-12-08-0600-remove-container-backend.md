# Task

Remove the Docker/container execution backend from the Panel so all game servers run natively as `gameserver`.

## User Request

Remove the container backend, its RPC callers/helpers/tests, container tables from fresh schemas, add an existing-install migration, remove related docs, update the changelog, validate PHP files and tests, and do not commit.

## Problem

The Panel still selected a per-home Docker backend and could send `container_*` RPCs even though native agent execution is now the only supported mode.

## Root Cause

The backend dispatcher and its database tables remained in the Panel after native execution became the product model.

## Repositories Inspected

- `/home/dev/projects/gse-panel` (Panel repository)

## Files Read

- `AGENTS.md`, `/home/dev/projects/AGENTS.md`
- `docs/TODO.md`, `docs/WORK_STATUS.md`
- `modules/update/migration_runner.php`
- `includes/lib_remote.php`
- `includes/execution_backend.php`
- `sql/migrations/0012_execution_backend.sql`
- `install/gse_panel.sql`, `panel.sql`
- `docs/AGENT_PARITY.md`, `docs/plans/DOCKER_CONTAINERS_TODO.md`

## Files Changed

- Deleted `includes/execution_backend.php`
- Deleted `includes/tests/execution_backend_dispatch_test.php`
- Deleted `docs/plans/DOCKER_CONTAINERS_TODO.md`
- Changed `includes/lib_remote.php`, `install/gse_panel.sql`, `modules/user_games/edit_home.php`, `docs/AGENT_PARITY.md`, `docs/TODO.md`, `docs/WORK_STATUS.md`, `CHANGELOG.md`
- Added `sql/migrations/0036_remove_execution_backend.sql`, `docs/features/native-agent-execution.md`

## Architecture Decisions

- Native agent lifecycle and status requests remain unchanged; only Docker/container branches were removed.
- The applied `0012_execution_backend` migration was retained because migrations are append-only. Migration 0036 drops both legacy tables for existing installs.
- `includes/resource_model.php` virtualization host detection remains unchanged as requested.

## Validation Performed

PHP lint passed for both changed PHP files. All requested PHP tests passed, with the explicitly requested `tests/map_images_test.php` skipped and database-dependent tests reporting their normal skips. Final requested grep has no matches in PHP or JS; remaining historical migration references are intentional.

## Git Commits

Repository

`/home/dev/projects/gse-panel`

Commit

None; user requested an uncommitted working tree.

Hash

N/A

## Remaining Work

No remaining implementation work. The old applied migration is retained by the append-only migration mechanism; migration 0036 drops its legacy tables on existing installs. No commit or deployment was performed.
