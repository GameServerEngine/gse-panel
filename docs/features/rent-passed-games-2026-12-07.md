# Rent games that passed the tester

## Original request

Make every game that passed the latest game tester available to rent, apply any `PASS_AFTER_FIX` XML fixes, document failures, then commit, push, merge, and deploy on `working`.

## Scope and acceptance criteria

- Read the newest `report.json` per game and OS from game4, game5, game6, or imported panel results.
- Enable only PASS, PASS_AFTER_FIX, and PASS_WITH_WARNINGS results whose dedicated server started and listened.
- Keep failed, skipped, and paid-license games inactive/off sale.
- Validate, commit, push, merge, deploy, apply required production database changes, and verify the storefront.

## Current status

Blocked after report evaluation on 2026-12-07 UTC. Imported reports identify 12 qualifying Linux games, but three required XML files are owner-read-only (`leroy:dev`, 0640), and production/catalog access is unavailable here.

Qualifying: `urban_terror_4`; `bfvietnam`, `callofdutywaw`, `cswon`, `etlegacy`, `hlwon`; and `callofduty`, `callofduty2`, `callofdutyuo`, `mohaa`, `sof2`, `teeworlds`, `warsow`.

Required edits not applied: `bfvietnam` `<console_log>mods/bfvietnam/logs/bflog_game6.log</console_log>`, `callofdutywaw` `<console_log>pb/svlogs/00000001.log</console_log>`, and `etlegacy` `<console_log>legacy/etconsole.log</console_log>`.

Excluded: the 12 FAIL_START/FAIL_NO_PORTS games; `quake2`, `quake3`, `quake4`, and `quakeworld` under the paid-license rule.

## Repositories inspected

- `/home/dev/projects/gse-panel` (`working`, clean before this record)
- `/home/dev/projects/game-configs` (unrelated facts/research/schema/tool work preserved and not touched)
- `/home/dev/projects/gse-agent-linux`
- `/home/dev/projects/gse-agent-windows`

## Files read

- `/home/dev/projects/AGENTS.md`
- `AGENTS.md` supplied for this workspace
- `docs/WORK_STATUS.md`, `docs/TODO.md`, `docs/UNIFIED_INSTALLATION_RELEASE.md`
- `docs/features/game-tester.md`
- `modules/billing/tools/game-tester/README.md`
- `docs/audits/game-test-evaluation-2026-12-04.md`
- `docs/features/unified-game-installation.md`
- `modules/config_games/configuration_import.php`, `configuration_admin.php`
- `modules/billing/admin_catalog.php`, `includes/catalog_admin.php`

## Files changed

- Tracking only: this feature record, `docs/WORK_STATUS.md`, `docs/TODO.md`, and the history record.

## Architecture decisions

Use the existing admin activation path and catalog offer controls on Linux agents only. Apply the three exact console-log paths above before enabling the corresponding offers.

## Validation performed

- Confirmed all repositories are on `working`.
- Confirmed `game-configs` contains unrelated uncommitted facts/research/schema/tool files; none were staged or modified.
- Read all 29 imported reports under `/home/dev/projects/handoffs/gametest-reports-2026-12-07/`.
- Checked commit `50bc0fda`; it fixed the log paths for the included FAIL_LOG_DECLARED games. The three paths above remain absent.
- The three XML files are `leroy:dev` 0640; passwordless sudo is unavailable, so no XML edits were possible.
- No production DB/host access was available; catalog actions, deploy, DB changes, and storefront verification were not run.

## Git commits

No runtime/catalog commit was possible while the required XML files are owner-read-only.

## Remaining work

Grant write access or apply the three XML edits, run `php modules/config_games/tests/validate_server_configs.php` and the panel tests, then enable the 12 Linux catalog offers, commit/push `working`, deploy through the existing core release path, apply normal catalog DB changes, and verify the storefront.
