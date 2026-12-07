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

## Review and deployment (2026-12-07, Claude through Leroy)

Fixed after review: game.php read only raw samples (5 days to 6 months showed one day at most) and
called a missing `$db->real_escape_string` (rewritten, e4054413); the baseline parser dropped a whole
baseline on an unusual CPU name (now sanitized); billing `install_queries[30]` was shadowed by the
existing step 30 and db_version stayed 30 (now step 31, 74e04f0d).

Deployed to core (nix3): the 14 runtime files of a16d03fe..74e04f0d, each checked to equal its
pre-change version on core first, so nothing else came along; backup
/var/backups/gse-panel/pre-stats-20261207/panel-files.tgz. Migration 0034 was applied by hand (the
poller stopped for about 20 seconds on the missing column after its restart), recorded in
schema_migrations; post_update_cli.php took billing 30 to 31. Checked: poller active, all four
agents stats on, switching DC off stopped its samples while the others continued, game page renders
against core's data (7daystodie on DC: 2,453 MB RAM average, 2,700 MB peak, 0.09 cores).

Not done: agents. The panel works with current agents (no `baseline=` line until they update);
rolling the agent changes out restarts each agent and needs the owner's go-ahead.
