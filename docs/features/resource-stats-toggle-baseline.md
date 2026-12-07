# Resource stats toggle and baseline

## User request

Implement the Panel part of resource stats work on `working`: per-agent stats switches, daily baselines, expanded ranges, and the per-game resource page. Do not touch or stage the Leroy-edited Battlefield XML files. Commit locally; do not push or deploy.

## Scope and acceptance criteria

- Migration and fresh schema add `remote_servers.stats_enabled` and `server_baseline`, migrating the old global setting safely.
- Polling is controlled per agent; baseline replies are parsed, stored, and pruned.
- Charts support raw, hourly, and daily ranges with the requested defaults.
- Remote servers has CSRF-protected per-agent and bulk stats controls.
- A game page reports running-only resource usage by game and home.
- Tests, lint, README, CHANGELOG, TODO, WORK_STATUS, and engineering history are updated.

## Owner / branch / baseline

- Owner: Codex
- Branch: `working`
- Baseline: `ff2b4d7a10dffd875c3879113cbdcb2a820d8795`
- Deployment: none authorized

## Dependencies

Agents already emit the optional `baseline=` line and daily folder measurements. Agent repositories are not being changed in this Panel task.

## Ordered next steps

1. Inspect current status-history, server, schema, migration, and tests.
2. Implement schema/migration, parser/poller, ranges/charts, controls, and game page.
3. Update tests and documentation/tracking.
4. Run lint and requested test suites, then commit only task files.

## Checkpoints

### 2026-12-07 UTC — Codex — inspection

- Read parent and repository instructions, `docs/TODO.md`, `docs/WORK_STATUS.md`, status-history/server source, schema, migration patterns, and tests.
- Protected dirty files remain untouched: `modules/config_games/server_configs/bf1942.xml` and `bfvietnam.xml`.
- Next action: implement the database and pure-library changes first, then wire pages and tests.

### 2026-12-07 UTC — Codex — implementation and validation

- Implemented the migration/schema, parser/poller, ranges, server controls, baseline chart block, game page, tests, and documentation.
- Validation passed: PHP lint, status-history tests, snapshot test, update safety tests, billing suite, and `git diff --check`.
- Migration replay was skipped because no disposable MySQL connection was configured.
- Next action: stage task files only, commit locally, and hand off without push/deploy.
