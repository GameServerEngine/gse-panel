# Rent games that passed the tester

## Original request

Continue the incomplete 2026-12-07 pass review. Apply every missing XML fix from the additional game6 re-test batches, make qualifying games live, keep paid-license and failed games inactive, document the Linux storefront catalog action, validate, and commit locally on `working`. Leroy will push and deploy.

## Current status

Done and deployed to core (nix3) on 2026-12-07 UTC. 22 Linux games are live and listed on https://order.gameserverengine.com/serverlist.php; quake2, quake3, quake4, quakeworld and openttd are inactive there with their offers off.

## Re-test of the untested XML edits (game6, 2026-12-07, --no-autofix)

- `reports_b18`: bf1942 PASS_WITH_WARNINGS (`bflog_local.log` written), callofdutywaw PASS (`main/console_mp.log`), etlegacy PASS (`legacy/etconsole.log`), bfvietnam FAIL_LOG_DECLARED: Battlefield Vietnam names its log `bflog_<hostname>.log`, so no fixed path works on every host.
- Fix: bfvietnam `<pre_start>` links `mods/bfvietnam/logs/bflog_local.log` to `bflog_$(hostname).log` (only when no real file of that name exists). `reports_b19`: bfvietnam PASS_WITH_WARNINGS with the log found.

## Deployment (core, 2026-12-07 UTC, by Claude through Leroy)

- Backup: `/var/backups/gse-panel/pre-games-20261207/server_configs.tgz` (the whole server_configs folder before the change).
- Copied only the 19 changed game XMLs (bf1942, bfvietnam, callofduty, callofduty2, callofdutyuo, callofdutywaw, cs2d, etlegacy, factorio, mohaa, multitheftauto, sanandreasmp, sof2, teeworlds, ut2004, ut4, warsow, wolfet, xonotic), www-data:www-data 664, sha256 checked against the repo. No other panel files were deployed (earlier undeployed commits on `working` stay undeployed).
- Made inactive like `configuration_deactivate()`: catalog offers set to enabled = 0 for config 921, 926, 927, 928, 930, then `quake2/quake3/quake4/quakeworld/openttd.xml` renamed to `.xml.inactive`. No game servers used them.
- The 22 rentable games already had enabled offers in Dallas, NYC and DC (Linux); nothing to change there.
- Checked: serverlist.php returns 200, lists the new games and none of the inactive ones; no PHP fatal errors in the Apache log. No database schema change, so post_update_cli.php and an Apache reload were not needed.
- Found: on core `modules/config_games/server_configs` is root:root 775, so the panel's own Make inactive / Make live buttons cannot rename files there (www-data has no write permission). Recorded in TODO.

## Final game list

Rentable (22): `bf1942`, `bfvietnam`, `callofduty`, `callofduty2`, `callofdutyuo`, `callofdutywaw`, `cs2d`, `cswon`, `etlegacy`, `factorio`, `hlwon`, `mohaa`, `multitheftauto`, `sanandreasmp`, `sof2`, `teeworlds`, `urban_terror_4`, `ut2004`, `ut4`, `warsow`, `wolfet`, `xonotic`.

Excluded: `quake2`, `quake3`, `quake4`, and `quakeworld` are paid-license games and stay inactive regardless of verdict. `openttd` is excluded for `FAIL_LOG_DECLARED`. `shoutcast` is excluded for `FAIL_NO_PORTS`; no shipped XML exists.

## XML changes

- `bf1942`: added stable `mods/bf1942/logs/bflog_local.log`.
- `bfvietnam`: replaced host-specific `mods/bfvietnam/logs/bflog_game6.log` with stable `mods/bfvietnam/logs/bflog_local.log`. Not re-tested; Leroy must re-test on game6.
- `callofduty`, `callofduty2`, `callofdutyuo`: fixed console paths were already present.
- `callofdutywaw`: added `+set logfile 2` and `main/console_mp.log`; PunkBuster `pb/svlogs/00000001.log` is not the game console log. Not re-tested; Leroy must re-test on game6.
- `etlegacy`: added `legacy/etconsole.log`. Not re-tested after import; Leroy must re-test on game6.
- `teeworlds`: later `reports_b14` passed with the current XML; no older fixed-copy changes were applied over it.
- `ut2004`: added `ut2004.log`.
- `ut4`: added `LinuxServer/UnrealTournament/Saved/Logs/UnrealTournament.log`.
- All other qualifying XMLs matched their newest passed copies. No `game-configs` XML changed.
- `quake2`, `quake3`, `quakeworld`, and `openttd` are now `.xml.inactive`; `quake4.xml.inactive` already existed.

## Catalog action for Leroy

In Administration → Billing → Game Catalog, open each rentable game, tick every enabled Linux storefront agent/location that should sell it, and save. The existing `catalog_admin_publish_offer()` path creates or updates `enabled = 1`, preserves pricing, clamps slots to the XML cap, and enforces OS matching. Do not tick Windows agents.

For existing offers only, the equivalent SQL (replace `gse_` with the installation prefix) is:

```sql
UPDATE gse_catalog_offer co
JOIN gse_config_homes ch ON ch.home_cfg_id = co.home_cfg_id
JOIN gse_remote_servers rs ON rs.remote_server_id = co.remote_server_id
SET co.enabled = 1, co.updated_at = NOW()
WHERE rs.server_os = 'linux'
  AND ch.game_key IN ('bf1942','bfvietnam','callofduty','callofduty2','callofdutyuo','callofdutywaw','cs2d','cswon','etlegacy','factorio','hlwon','mohaa','multitheftauto','sanandreasmp','sof2','teeworlds','urban_terror_4','ut2004','ut4','warsow','wolfet','xonotic');
```

The admin action is preferred because SQL above does not create missing offers or apply pricing/slot-cap logic.

## Repositories inspected

- `/home/dev/projects/gse-panel` (`working`)
- `/home/dev/projects/game-configs` (`working`; unrelated dirty work preserved)
- `/home/dev/projects/gse-agent-linux`, `/home/dev/projects/gse-agent-windows`
- game6 reports under `/home/dev/projects/handoffs/gametest-reports-2026-12-07/game6-all/`

## Files read

Workspace/parent `AGENTS.md`; `docs/WORK_STATUS.md`; `docs/TODO.md`; `modules/billing/includes/catalog_admin.php`; newest verdicts and affected `game.xml`, `game.fixed.xml`, `report.json`, `report.md`; affected panel XMLs.

## Files changed

Affected XMLs listed above; four XML renames to `.inactive`; this feature record; `docs/WORK_STATUS.md`; `docs/TODO.md`; new history record.

## Architecture decisions

The panel owns shipped XML and storefront state. Host-specific tester paths are never shipped. World at War emits its own console log before the panel points at it. Catalog activation remains Linux-only and uses the existing publish path.

## Validation performed

- `php modules/config_games/tests/validate_server_configs.php` — passed all XMLs.
- Panel tests — run before commit and recorded in the history.
- No production SQL/action, push, or deployment.

## Git commits

Repository: `/home/dev/projects/gse-panel`

Commit: Prepare passed games for Linux storefront

Hash: bbf40f02

## Remaining work

Leroy should re-test `bfvietnam`, `callofdutywaw`, and `etlegacy` on game6, run the catalog action, then push and deploy.
